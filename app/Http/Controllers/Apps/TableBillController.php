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
use App\Services\TableStatusService;
use App\Services\ThermalPrintService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** A table's unpaid bills and its equal split (#427), over one table or several together (#430). */
class TableBillController extends Controller
{
    public function __construct(
        private readonly BillSplitService $service,
        private readonly BillPaymentService $paymentService,
        private readonly OutletAccessService $outletAccessService,
        private readonly TableStatusService $tableStatusService,
        private readonly ThermalPrintService $thermalPrintService,
    ) {}

    public function show(Request $request, DiningTable $table)
    {
        $this->ensureTableAccess($request, $table);

        $tables = collect([$table])->concat($this->withTables($request, $table));
        $tableNames = $tables->keyBy('id')->map(fn (DiningTable $diningTable) => $diningTable->name);

        $bills = $this->service->openBillsFor($tables->pluck('id'))
            ->with('dineOrder:id,transaction_id,dine_table_id,source')
            ->orderBy('transactions.id')
            ->get()
            ->map(fn (Transaction $bill) => [
                'id' => $bill->id,
                'order_id' => $bill->dineOrder?->id,
                'invoice' => $bill->invoice,
                'source' => $bill->dineOrder?->source,
                'table_id' => (int) $bill->dineOrder?->dine_table_id,
                'table_name' => $tableNames[$bill->dineOrder?->dine_table_id] ?? null,
                'owed' => $bill->owedTotal(),
            ])
            ->filter(fn (array $bill) => $bill['owed'] > 0)
            ->values();

        // Found through the bills, so a split opened at any table of the union shows on every page of it.
        $billIds = $bills->pluck('id')->all();
        $split = BillSplit::query()
            ->where('status', BillSplit::STATUS_OPEN)
            ->where(fn ($query) => $query
                ->whereIn('dine_table_id', $tables->pluck('id'))
                ->orWhereHas('billSplitTransactions', fn ($pivot) => $pivot->whereIn('transaction_id', $billIds)))
            ->with(['parts' => fn ($parts) => $parts->orderBy('position')])
            ->latest('id')
            ->first();

        return Inertia::render('Dashboard/DineIn/TableBill', [
            'table' => ['id' => $table->id, 'name' => $table->name],
            'tables' => $tables->map(fn (DiningTable $diningTable) => [
                'id' => $diningTable->id,
                'name' => $diningTable->name,
                'subtotal' => (int) $bills->where('table_id', $diningTable->id)->sum('owed'),
            ])->values(),
            'otherTables' => $this->otherTables($table),
            'selected' => $tables->where('id', '!=', $table->id)->pluck('id')->values(),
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

            return to_route('dine.table-bill.show', $table)->with('success', 'Split tagihan berhasil dibuat.');
        }

        $validated = $request->validate([
            'type' => ['required', Rule::in([BillSplit::TYPE_EQUAL])],
            'parts' => ['required', 'integer', 'between:2,20'],
            'with' => ['array', 'max:9'],
            'with.*' => ['integer'],
        ]);

        $tables = collect([$table])->concat($this->withTables($request, $table));
        $this->service->createForTables($tables, (int) $validated['parts'], $request->user());

        $route = ['table' => $table];
        if ($with = $this->requestedWith($request, $table)->all()) {
            $route['with'] = $with;
        }

        return redirect()->route('dine.table-bill.show', $route)->with('success', 'Split tagihan berhasil dibuat.');
    }

    /** Pay the selected tables' open bills in one payment (#430, AC-14). */
    public function payTogether(Request $request, DiningTable $table)
    {
        $this->ensureTableAccess($request, $table);

        $validated = $request->validate([
            'with' => ['array', 'max:9'],
            'with.*' => ['integer'],
            'expected_total' => ['required', 'integer', 'min:1'],
            'tenders' => ['required', 'array'],
            'tenders.*' => ['array'],
        ]);

        $tables = collect([$table])->concat($this->withTables($request, $table));
        $payment = $this->paymentService->payBills($tables, (int) $validated['expected_total'], $validated['tenders'], $request->user());
        $payment->loadMissing(['cashier', 'outlet']);

        return back()
            ->with('success', 'Pembayaran beberapa meja berhasil.')
            ->with('togetherReceipt', $this->thermalPrintService->generateTogetherReceiptText($payment));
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

    /** The equal-split amounts for N parts over the chosen tables, computed on the server and writing nothing (AC-08). */
    public function preview(Request $request, DiningTable $table)
    {
        $this->ensureTableAccess($request, $table);

        $validated = $request->validate([
            'parts' => ['required', 'integer', 'between:2,20'],
            'with' => ['array', 'max:9'],
            'with.*' => ['integer'],
        ]);

        $tables = collect([$table])->concat($this->withTables($request, $table));

        $total = (int) $this->service->openBillsFor($tables->pluck('id'))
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

    /** The extra tables the cashier picked with `with[]`, kept to the anchor's outlet and nine at most. */
    private function withTables(Request $request, DiningTable $table): Collection
    {
        $ids = $this->requestedWith($request, $table);

        if ($ids->isEmpty()) {
            return collect();
        }

        return DiningTable::active()
            ->with('area')
            ->forOutlet($table->area?->outlet)
            ->whereIn('id', $ids)
            ->get();
    }

    /** @return Collection<int, int> */
    private function requestedWith(Request $request, DiningTable $table): Collection
    {
        return collect($request->input('with', []))
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->reject(fn (int $id) => $id === (int) $table->id)
            ->take(9)
            ->values();
    }

    /** The outlet's other active tables that still have a Belum Lunas bill, for the together picker. */
    private function otherTables(DiningTable $table): Collection
    {
        $candidates = DiningTable::active()
            ->with('area')
            ->forOutlet($table->area?->outlet)
            ->whereKeyNot($table->id)
            ->get();

        $states = $this->tableStatusService->forTables($candidates);

        return $candidates
            ->filter(fn (DiningTable $candidate) => $states[$candidate->id]['open_bills'] > 0)
            ->map(fn (DiningTable $candidate) => [
                'id' => $candidate->id,
                'name' => $candidate->name,
                'area_name' => $candidate->area?->name,
                'open_bills' => $states[$candidate->id]['open_bills'],
            ])
            ->values();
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
