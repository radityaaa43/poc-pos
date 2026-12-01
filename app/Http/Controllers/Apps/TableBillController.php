<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Services\BillPaymentGatewayService;
use App\Services\BillPaymentService;
use App\Services\BillSplitService;
use App\Services\OutletAccessService;
use App\Services\TableStatusService;
use App\Services\ThermalPrintService;
use App\Services\TransactionTenderService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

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
            ->where(fn ($splits) => $splits->where('status', BillSplit::STATUS_OPEN)
                // #429 AC-09: when a webhook or a confirm paid the last part, the split stays readable (Cetak struk) for
                // an hour while the table owes nothing. Only splits with gateway or transfer rows: cash behaves as before.
                ->when($bills->isEmpty(), fn ($or) => $or->orWhere(fn ($done) => $done
                    ->where('status', BillSplit::STATUS_COMPLETED)
                    // No completed_at column: updated_at moves when the status becomes completed.
                    ->where('updated_at', '>=', now()->subHour())
                    ->whereHas('parts.payments', fn ($payments) => $payments->where('method', '!=', TransactionTender::METHOD_CASH)))))
            ->where(fn ($query) => $query
                ->whereIn('dine_table_id', $tables->pluck('id'))
                ->orWhereHas('billSplitTransactions', fn ($pivot) => $pivot->whereIn('transaction_id', $billIds)))
            ->with(['parts' => fn ($parts) => $parts->orderBy('position')->with('payments')])
            ->latest('id')
            ->first();

        // #429: what the part row can offer — the ready gateways and the outlet's bank accounts.
        $outlet = $table->area?->outlet;
        $setting = PaymentSetting::forOutlet($outlet);
        $ready = fn (string $gateway) => (bool) $setting?->isGatewayReady($gateway);
        $gateways = [
            'qris' => $ready(PaymentSetting::GATEWAY_MIDTRANS) || $ready(PaymentSetting::GATEWAY_XENDIT),
            'midtrans' => $ready(PaymentSetting::GATEWAY_MIDTRANS),
            'xendit' => $ready(PaymentSetting::GATEWAY_XENDIT),
        ];
        $bankAccounts = BankAccount::active()->forOutlet($outlet)->orderBy('sort_order')
            ->get(['id', 'bank_name', 'account_number', 'account_name'])->values();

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
                'status' => $split->status,
                'parts_count' => $split->parts_count,
                'parts' => $split->parts->map(fn (BillSplitPart $part) => [
                    'id' => $part->id,
                    'position' => $part->position,
                    'amount' => $part->amount,
                    'status' => $part->status,
                    'charge' => $this->partCharge($part),
                    'refund_flagged_at' => $part->payments->max('refund_flagged_at')?->toIso8601String(),
                    'receipt' => $this->partReceipt($part, $split),
                ])->values(),
            ] : null,
            'togetherTransfers' => $this->waitingTogetherTransfers($billIds),
            'gateways' => $gateways,
            'bankAccounts' => $bankAccounts,
            'total' => (int) $bills->sum('owed'),
            // #428: the lines the per-item assignment panel lists, each with its bill's source.
            'lines' => collect($this->service->owedLines($table))->map(fn (array $line) => $line + [
                'source' => $bills->firstWhere('id', $line['transaction_id'])['source'] ?? null,
            ])->values(),
        ]);
    }

    /** A paid part's receipt text, so the page offers Cetak struk for an asynchronous (webhook) or transfer payment. */
    private function partReceipt(BillSplitPart $part, BillSplit $split): ?string
    {
        if ($part->status !== BillSplitPart::STATUS_PAID) {
            return null;
        }

        $payment = $part->billPayment()->with(['cashier', 'outlet', 'cashierShift.warehouse.outlet'])->first();
        if (! $payment) {
            return null;
        }

        $split->loadMissing('dineTable');
        $part->setRelation('billSplit', $split);

        return $this->thermalPrintService->generatePartReceiptText($part, $payment);
    }

    /** The latest attempt an unpaid part shows (#429): pending (gateway QR/URL or a waiting transfer), expired or failed. */
    private function partCharge(BillSplitPart $part): ?array
    {
        $row = $part->payments->sortByDesc('id')->first();

        // A paid part needs no charge panel, whatever its older attempts ended as.
        if ($part->status === BillSplitPart::STATUS_PAID || ! $row || $row->status === BillPayment::STATUS_PAID) {
            return null;
        }

        $live = $row->status === BillPayment::STATUS_PENDING
            && in_array($row->method, TransactionTenderService::GATEWAY_METHODS, true)
            && $row->created_at->gt(now()->subMinutes(BillPayment::GATEWAY_STALE_MINUTES));
        $pendingTransfer = $row->status === BillPayment::STATUS_PENDING && $row->method === TransactionTender::METHOD_BANK_TRANSFER;

        return [
            'state' => ($live || $pendingTransfer) ? 'pending' : ($row->failure_reason === BillPayment::FAILURE_EXPIRED ? 'expired' : 'failed'),
            'method' => $row->method,
            'attempt' => $row->attempt,
            // The QR string, or the hosted page's address for the guest to open on their phone (plan 4).
            'qr' => $live && filled($code = $row->qr_string ?: $row->payment_url)
                ? 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::format('svg')->size(300)->margin(2)->generate($code))
                : null,
            'payment_url' => $live ? $row->payment_url : null,
            'transfer' => $pendingTransfer,
            'expires_at' => $live
                ? $row->created_at->copy()->addMinutes(BillPaymentGatewayService::EXPIRES_IN_MINUTES)->toIso8601String()
                : null,
        ];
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
        // A bank transfer counts nothing yet: its receipt comes with the confirm (#663).
        if ($payment->status === BillPayment::STATUS_PENDING) {
            return back()->with('success', __('messages.bill_together.transfer_recorded'));
        }

        $payment->loadMissing(['cashier', 'outlet']);

        return back()
            ->with('success', 'Pembayaran beberapa meja berhasil.')
            ->with('togetherReceipt', $this->thermalPrintService->generateTogetherReceiptText($payment));
    }

    /** Confirm a waiting pay-together transfer (#663): every bill it was recorded for is paid. */
    public function confirmTogetherTransfer(Request $request, BillPayment $payment)
    {
        $this->ensurePaymentAccess($request, $payment);

        $received = $request->validate(['received_amount' => ['nullable', 'integer']])['received_amount'] ?? null;
        $payment = $this->paymentService->confirmTogetherTransfer($payment, $request->user(), $received === null ? null : (int) $received);
        $payment->loadMissing(['cashier', 'outlet']);

        return back()
            ->with('success', __('messages.bill_together.transfer_confirmed'))
            ->with('togetherReceipt', $this->thermalPrintService->generateTogetherReceiptText($payment));
    }

    /** Cancel a waiting pay-together transfer (#663): the bills are payable again by any method. */
    public function cancelTogetherTransfer(Request $request, BillPayment $payment)
    {
        $this->ensurePaymentAccess($request, $payment);

        $this->paymentService->cancelTogetherTransfer($payment, $request->user());

        return back()->with('success', __('messages.bill_together.transfer_cancelled'));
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

        // A gateway charge or a bank transfer is pending: the page polls the live charge; the paid part shows Cetak struk.
        if ($payment->status === BillPayment::STATUS_PENDING) {
            return back()->with('success', $payment->method === TransactionTender::METHOD_BANK_TRANSFER
                ? 'Bagian menunggu konfirmasi transfer.'
                : 'Pembayaran gateway dimulai. Minta tamu memindai QR atau membuka tautan pembayaran.');
        }

        $part->refresh()->loadMissing('billSplit.dineTable');
        $payment->loadMissing(['cashier', 'outlet']);

        return back()
            ->with('success', 'Pembayaran bagian berhasil.')
            ->with('partReceipt', $this->thermalPrintService->generatePartReceiptText($part, $payment));
    }

    /** Confirm a pending bank-transfer part (#429 TC-12): book it; a second confirm is refused (the row is no longer pending). */
    public function confirmTransferPart(Request $request, BillSplit $split, BillSplitPart $part)
    {
        $this->ensureTableAccess($request, $split->dineTable);
        abort_unless((int) $part->bill_split_id === (int) $split->id, 404);

        $received = $request->validate(['received_amount' => ['nullable', 'integer']])['received_amount'] ?? null;
        $payment = app(BillPaymentGatewayService::class)->confirmTransfer($part, $request->user(), $received === null ? null : (int) $received);

        $part->refresh()->loadMissing('billSplit.dineTable');
        $payment->loadMissing(['cashier', 'outlet']);

        return back()
            ->with('success', 'Transfer dikonfirmasi. Bagian lunas.')
            ->with('partReceipt', $this->thermalPrintService->generatePartReceiptText($part, $payment));
    }

    /** A cashier cancels an unconfirmed transfer (BR-4): the part becomes payable again by any method. */
    public function cancelTransferPart(Request $request, BillSplit $split, BillSplitPart $part)
    {
        $this->ensureTableAccess($request, $split->dineTable);
        abort_unless((int) $part->bill_split_id === (int) $split->id, 404);

        app(BillPaymentGatewayService::class)->cancelTransfer($part, $request->user());

        return back()->with('success', 'Transfer dibatalkan. Bagian bisa dibayar dengan metode lain.');
    }

    /** A together payment (no split part) whose tables are all in the user's outlets. */
    private function ensurePaymentAccess(Request $request, BillPayment $payment): void
    {
        $orders = DineOrder::whereIn('transaction_id', $payment->allocations()->pluck('transaction_id'))->with('table.area')->get();

        abort_if($payment->bill_split_part_id !== null || $orders->isEmpty(), 404);

        $orders->each(fn (DineOrder $order) => $this->ensureTableAccess($request, $order->table));
    }

    /**
     * The waiting pay-together transfers on these bills (#663), each with the tables it pays.
     *
     * @param  array<int, int>  $billIds
     */
    private function waitingTogetherTransfers(array $billIds): Collection
    {
        return BillPayment::query()
            ->whereNull('bill_split_part_id')
            ->where('method', TransactionTender::METHOD_BANK_TRANSFER)
            ->where('status', BillPayment::STATUS_PENDING)
            ->whereHas('allocations', fn ($allocations) => $allocations->whereIn('transaction_id', $billIds))
            ->with('allocations.transaction.dineOrder.table:id,name')
            ->orderBy('id')
            ->get()
            ->map(fn (BillPayment $payment) => [
                'id' => $payment->id,
                'amount' => (int) $payment->amount,
                'bill_ids' => $payment->allocations->pluck('transaction_id')->values(),
                'tables' => $payment->allocations->sortBy('transaction_id')
                    ->map(fn ($allocation) => $allocation->transaction->dineOrder?->table?->name)
                    ->filter()->unique()->values(),
            ]);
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
