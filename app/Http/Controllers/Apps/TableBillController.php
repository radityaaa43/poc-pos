<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Transaction;
use App\Services\BillPaymentService;
use App\Services\BillSplitService;
use App\Services\OutletAccessService;
use App\Services\ThermalPrintService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** A table's unpaid bills and its equal split (#427). Part payment and receipts are later slices. */
class TableBillController extends Controller
{
    public function __construct(
        private readonly BillSplitService $service,
        private readonly BillPaymentService $paymentService,
        private readonly OutletAccessService $outletAccessService,
        private readonly ThermalPrintService $thermalPrintService,
    ) {}

    public function show(Request $request, DiningTable $table)
    {
        $this->ensureTableAccess($request, $table);

        $bills = $this->service->openBillsFor(collect([$table->id]))
            ->with('dineOrder:id,transaction_id,dine_table_id,source')
            ->orderBy('transactions.id')
            ->get()
            ->map(fn (Transaction $bill) => [
                'id' => $bill->id,
                'order_id' => $bill->dineOrder?->id,
                'invoice' => $bill->invoice,
                'source' => $bill->dineOrder?->source,
                'owed' => $bill->owedTotal(),
            ])
            ->filter(fn (array $bill) => $bill['owed'] > 0)
            ->values();

        $split = BillSplit::query()
            ->where('dine_table_id', $table->id)
            ->where('status', BillSplit::STATUS_OPEN)
            ->with(['parts' => fn ($parts) => $parts->orderBy('position')])
            ->latest('id')
            ->first();

        return Inertia::render('Dashboard/DineIn/TableBill', [
            'table' => ['id' => $table->id, 'name' => $table->name],
            'bills' => $bills,
            'split' => $split ? [
                'id' => $split->id,
                'parts_count' => $split->parts_count,
                'parts' => $split->parts->map(fn ($part) => [
                    'id' => $part->id,
                    'position' => $part->position,
                    'amount' => $part->amount,
                    'status' => $part->status,
                ])->values(),
            ] : null,
            'total' => (int) $bills->sum('owed'),
            // #428: the lines the per-item assignment panel lists, each with its bill's source.
            'lines' => collect($this->service->owedLines($table))->map(fn (array $line) => $line + [
                'source' => $bills->firstWhere('id', $line['transaction_id'])['source'] ?? null,
            ])->values(),
        ]);
    }

    public function split(Request $request, DiningTable $table)
    {
        $this->ensureTableAccess($request, $table);

        if ($request->input('type') === BillSplit::TYPE_ITEM) {
            $validated = $request->validate([
                'type' => ['required', Rule::in([BillSplit::TYPE_ITEM])],
                'parts' => ['required', 'array', 'between:2,20'],
                'parts.*.items' => ['array'],
                'parts.*.items.*.transaction_detail_id' => ['required', 'integer'],
                'parts.*.items.*.qty' => ['required', 'integer', 'min:1'],
            ]);

            $this->service->createByItems($table, $this->assignment($validated['parts']), $request->user());
        } else {
            $validated = $request->validate([
                'type' => ['required', Rule::in([BillSplit::TYPE_EQUAL])],
                'parts' => ['required', 'integer', 'between:2,20'],
            ]);

            $this->service->create($table, (int) $validated['parts'], $request->user());
        }

        return to_route('dine.table-bill.show', $table)->with('success', 'Split tagihan berhasil dibuat.');
    }

    /** The per-item math for the assignment panel (#428): no locks and no writes; unassigned units are reported. */
    public function previewItems(Request $request, DiningTable $table)
    {
        $this->ensureTableAccess($request, $table);

        $validated = $request->validate([
            'type' => ['required', Rule::in([BillSplit::TYPE_ITEM])],
            'parts' => ['required', 'array', 'between:2,20'],
            'parts.*.items' => ['array'],
            'parts.*.items.*.transaction_detail_id' => ['required', 'integer'],
            'parts.*.items.*.qty' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json($this->service->previewItems($table, $this->assignment($validated['parts'])));
    }

    /**
     * The request's parts as [transaction_detail_id => qty], summing a line sent twice in one part.
     *
     * @param  array<int, array<string, mixed>>  $parts
     * @return array<int, array<int, int>>
     */
    private function assignment(array $parts): array
    {
        return array_map(function (array $part): array {
            $items = [];

            foreach ($part['items'] ?? [] as $item) {
                $detailId = (int) $item['transaction_detail_id'];
                $items[$detailId] = ($items[$detailId] ?? 0) + (int) $item['qty'];
            }

            return $items;
        }, $parts);
    }

    public function cancel(Request $request, BillSplit $split)
    {
        $this->ensureTableAccess($request, $split->dineTable);

        $this->service->cancel($split, $request->user());

        return to_route('dine.table-bill.show', $split->dine_table_id)->with('success', 'Split tagihan dibatalkan.');
    }

    /** The equal-split amounts for N parts, computed on the server and writing nothing (AC-08). */
    public function preview(Request $request, DiningTable $table)
    {
        $this->ensureTableAccess($request, $table);

        $validated = $request->validate([
            'parts' => ['required', 'integer', 'between:2,20'],
        ]);

        $total = (int) $this->service->openBillsFor(collect([$table->id]))
            ->get()
            ->sum(fn (Transaction $bill) => $bill->owedTotal());

        return response()->json([
            'total' => $total,
            'parts' => $this->service->equalPartAmounts($total, (int) $validated['parts']),
        ]);
    }

    /** Pay one part in cash; the redirect carries the part receipt for the page to show and print. */
    public function payPart(Request $request, BillSplit $split, BillSplitPart $part)
    {
        $this->ensureTableAccess($request, $split->dineTable);
        abort_unless((int) $part->bill_split_id === (int) $split->id, 404);

        $validated = $request->validate([
            'tenders' => ['required', 'array'],
            'tenders.*' => ['array'],
        ]);

        $payment = $this->paymentService->payPart($part, $validated['tenders'], $request->user());

        $part->refresh()->loadMissing('billSplit.dineTable');
        $payment->loadMissing(['cashier', 'outlet']);

        return back()
            ->with('success', 'Pembayaran bagian berhasil.')
            ->with('partReceipt', $this->thermalPrintService->generatePartReceiptText($part, $payment));
    }

    /** The table must be in one of the cashier's outlets; a legacy table without an area falls back to single-outlet installs. */
    private function ensureTableAccess(Request $request, DiningTable $table): void
    {
        $user = $request->user();

        if ($user->isSuperAdmin()) {
            return;
        }

        $accessibleOutletIds = $this->outletAccessService->accessibleOutlets($user)->pluck('id');

        if ($accessibleOutletIds->isEmpty()) {
            return;
        }

        $outletId = $table->area?->outlet_id;

        if ($outletId === null) {
            abort_unless(Outlet::active()->count() <= 1, 404);

            return;
        }

        abort_unless($accessibleOutletIds->contains((int) $outletId), 404);
    }
}
