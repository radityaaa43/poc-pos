<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSalesReturnRequest;
use App\Http\Requests\UpdateSalesReturnRequest;
use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\Customer;
use App\Models\CustomerCredit;
use App\Models\KitchenItem;
use App\Models\Receivable;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\CashierShiftService;
use App\Services\KitchenItemService;
use App\Services\LoyaltyService;
use App\Services\OutletAccessService;
use App\Services\ReturnBillShareService;
use App\Services\SalesReturnProfitService;
use App\Services\SalesReturnRestockService;
use App\Services\TransactionTenderService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SalesReturnController extends Controller
{
    public function __construct(
        protected readonly CashierShiftService $cashierShiftService,
        protected readonly AuditLogService $auditLogService,
        protected readonly OutletAccessService $outletAccessService,
        protected readonly ReturnBillShareService $returnBillShareService
    ) {}

    public function index(Request $request): Response
    {
        $this->ensureSalesReturnTablesExist();

        $filters = [
            'code' => $request->input('code'),
            'invoice' => $request->input('invoice'),
            'date_from' => $request->input('date_from'),
            'date_to' => $request->input('date_to'),
            'return_type' => $request->input('return_type'),
        ];

        $salesReturns = SalesReturn::query()
            ->with(['transaction:id,invoice,payment_method,payment_status', 'customer:id,name', 'cashier:id,name'])
            ->whereHas('transaction', fn (Builder $builder) => $this->whereWarehouseUsable($builder, $request))
            ->when($filters['code'], fn (Builder $query, $code) => $query->where('code', 'like', '%'.$code.'%'))
            ->when($filters['invoice'], function (Builder $query, $invoice) {
                $query->whereHas('transaction', fn (Builder $builder) => $builder->where('invoice', 'like', '%'.$invoice.'%'));
            })
            ->when($filters['date_from'], fn (Builder $query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['date_to'], fn (Builder $query, $date) => $query->whereDate('created_at', '<=', $date))
            ->when($filters['return_type'], fn (Builder $query, $returnType) => $query->where('return_type', $returnType))
            ->withCount('items')
            ->latest()
            ->paginate($this->perPage())->withQueryString()
            ->withQueryString();

        return Inertia::render('Dashboard/SalesReturns/Index', [
            'salesReturns' => $salesReturns,
            'filters' => $filters,
        ]);
    }

    public function create(Request $request, Transaction $transaction): Response|RedirectResponse
    {
        $this->ensureSalesReturnTablesExist();

        $transaction = $this->resolveAccessibleTransaction($request, $transaction->id);

        if (! $this->transactionHasReturnableItems($transaction)) {
            return to_route('transactions.history')->with('error', 'Seluruh item transaksi ini sudah habis diretur.');
        }

        return Inertia::render('Dashboard/SalesReturns/Create', [
            'transaction' => $this->transformTransactionForEditor($transaction),
        ]);
    }

    public function store(StoreSalesReturnRequest $request, Transaction $transaction): RedirectResponse
    {
        $this->ensureSalesReturnTablesExist();

        $transaction = $this->resolveAccessibleTransaction($request, $transaction->id);
        $payload = $this->prepareDraftPayload($transaction, $request->validated());

        $salesReturn = DB::transaction(function () use ($request, $transaction, $payload) {
            $salesReturn = SalesReturn::create([
                'code' => $this->generateCode(),
                'transaction_id' => $transaction->id,
                'customer_id' => $transaction->customer_id,
                'cashier_id' => $request->user()?->id,
                'status' => 'draft',
                'return_type' => $payload['return_type'],
                'refund_amount' => $payload['refund_amount'],
                'credited_amount' => $payload['credited_amount'],
                'service_refunded' => $payload['service_refunded'],
                'tax_refunded' => $payload['tax_refunded'],
                'discount_deducted' => $payload['discount_deducted'],
                'points_restored' => $payload['points_restored'],
                'points_reversed' => $payload['points_reversed'],
                'total_return_amount' => $payload['total_return_amount'],
                'notes' => $payload['notes'],
            ]);

            $salesReturn->items()->createMany($payload['items']);

            return $salesReturn;
        });

        $salesReturn->load('items.product');
        $this->auditLogService->log(
            event: 'sales_return.created',
            module: 'sales_returns',
            auditable: $salesReturn,
            description: 'Draft retur penjualan dibuat.',
            after: $this->salesReturnAuditPayload($salesReturn),
        );

        return to_route('sales-returns.show', $salesReturn)->with('success', 'Draft retur penjualan berhasil dibuat.');
    }

    public function show(Request $request, SalesReturn $salesReturn): Response
    {
        $this->ensureSalesReturnTablesExist();

        $salesReturn = $this->resolveAccessibleSalesReturn($request, $salesReturn->id);

        return Inertia::render('Dashboard/SalesReturns/Show', [
            'salesReturn' => $this->transformSalesReturn($salesReturn),
            'transaction' => $this->transformTransactionForEditor($salesReturn->transaction, $salesReturn),
        ]);
    }

    public function update(UpdateSalesReturnRequest $request, SalesReturn $salesReturn): RedirectResponse
    {
        $this->ensureSalesReturnTablesExist();

        $salesReturn = $this->resolveAccessibleSalesReturn($request, $salesReturn->id);
        $this->ensureDraft($salesReturn);
        $before = $this->salesReturnAuditPayload($salesReturn);

        $payload = $this->prepareDraftPayload($salesReturn->transaction, $request->validated(), $salesReturn->id);

        DB::transaction(function () use ($salesReturn, $payload) {
            // A completion may have committed since the draft was read: lock it and check again before rewriting it.
            $this->ensureDraft(SalesReturn::whereKey($salesReturn->id)->lockForUpdate()->firstOrFail());

            $salesReturn->update([
                'return_type' => $payload['return_type'],
                'refund_amount' => $payload['refund_amount'],
                'credited_amount' => $payload['credited_amount'],
                'service_refunded' => $payload['service_refunded'],
                'tax_refunded' => $payload['tax_refunded'],
                'discount_deducted' => $payload['discount_deducted'],
                'points_restored' => $payload['points_restored'],
                'points_reversed' => $payload['points_reversed'],
                'total_return_amount' => $payload['total_return_amount'],
                'notes' => $payload['notes'],
            ]);

            $salesReturn->items()->delete();
            $salesReturn->items()->createMany($payload['items']);
        });

        $salesReturn->refresh();
        $salesReturn->load('items.product');
        $this->auditLogService->log(
            event: 'sales_return.updated',
            module: 'sales_returns',
            auditable: $salesReturn,
            description: 'Draft retur penjualan diperbarui.',
            before: $before,
            after: $this->salesReturnAuditPayload($salesReturn),
        );

        return back()->with('success', 'Draft retur penjualan berhasil diperbarui.');
    }

    public function complete(Request $request, SalesReturn $salesReturn): RedirectResponse
    {
        $this->ensureSalesReturnTablesExist();

        $salesReturn = $this->resolveAccessibleSalesReturn($request, $salesReturn->id);
        $before = [];
        $pointsShortfall = 0;

        DB::transaction(function () use ($request, $salesReturn, &$before, &$pointsShortfall) {
            $activeShift = $this->cashierShiftService->requireActiveShiftForUser(
                $request->user()->id,
                lockForUpdate: true
            );

            // Re-read under a row lock, and work on that row from here on: two completions of one draft could both
            // pass an unlocked check and restock, refund and cancel kitchen items twice (#355), and the copy loaded
            // before the lock may hold lines or totals an edit has since changed. The second one is refused here.
            $salesReturn = SalesReturn::whereKey($salesReturn->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($salesReturn);

            $salesReturn->load([
                'transaction.receivable',
                'items.product',
                'items.transactionDetail',
            ]);

            // The state that is actually completed, for the audit: the locked row, before anything changes.
            $before = $this->salesReturnAuditPayload($salesReturn);

            // Lock the customer before any kitchen, sale or stock row (team order: shift → return → customer → ...).
            // The id comes from the locked return row, never from the request; a walk-in has no customer to lock.
            $customer = $salesReturn->customer_id
                ? Customer::whereKey($salesReturn->customer_id)->lockForUpdate()->first()
                : null;

            // Lock order, as in a shift close and a webhook: kitchen items, the dine order, then the sale; all before any
            // stock row (#241, #242). A refusal below rolls the cancellation back.
            app(KitchenItemService::class)->cancelForReturn($salesReturn);
            $sale = $this->lockSaleForReturn($salesReturn);

            // A cancelled sale already returned its stock (expiry or shift close): completing would return it twice. The
            // sale lock orders this against a close that is cancelling the sale right now.
            if ($sale->wasRestocked(locking: true)) {
                throw ValidationException::withMessages([
                    'sales_return' => 'Penjualan ini sudah dibatalkan dan stoknya sudah dikembalikan.',
                ]);
            }

            if ($salesReturn->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'sales_return' => 'Draft retur belum memiliki item.',
                ]);
            }

            $returnedQtyMap = $this->getCompletedReturnedQtyMap(
                $salesReturn->transaction_id,
                excludeSalesReturnId: $salesReturn->id,
                locking: true,
            );

            // Summed per sale line: a draft saved with a line twice may not return more than was sold.
            $requested = collect($salesReturn->getRelationValue('items'))->groupBy('transaction_detail_id')->map->sum('qty_return');

            foreach ($salesReturn->items as $item) {
                $detail = $item->transactionDetail;

                if (! $detail || $item->qty_return < 1) {
                    throw ValidationException::withMessages([
                        'sales_return' => 'Seluruh item retur harus memiliki kuantitas minimal 1.',
                    ]);
                }

                $returnedBefore = (int) ($returnedQtyMap[$detail->id] ?? 0);
                $remainingQty = (int) $detail->qty - $returnedBefore;

                if ($requested[$detail->id] > $remainingQty) {
                    throw ValidationException::withMessages([
                        'sales_return' => 'Ada item retur yang melebihi sisa qty yang bisa diretur.',
                    ]);
                }
            }

            // The draft's stored figures are display only: recompute what this return gives back from the locked sale
            // and the returns already completed, before any stock row (TC-5).
            $itemValue = (int) $salesReturn->items->sum('subtotal');
            $exclusiveValue = (int) $salesReturn->items->sum(
                fn ($item) => $this->returnBillShareService->isExclusiveLine($sale, $item->transactionDetail) ? (int) $item->subtotal : 0
            );
            $share = $this->returnBillShareService->forReturn($sale, $itemValue, $salesReturn->id, lock: true, exclusiveValue: $exclusiveValue);
            // The PPN inside a tax-inclusive line's price comes back with it, recorded apart from the refund (#611).
            $included = $this->returnBillShareService->includedTax($sale, $salesReturn, $returnedQtyMap, $salesReturn->id, lock: true);
            // The items refund net of their discount share; service and tax follow. A full return equals what was paid.
            $totalReturnAmount = $itemValue - $share['discount_deducted'] + $share['service_refunded'] + $share['tax_refunded'];

            // Move the points the sale moved: redeemed back, earned taken back (clamped at 0). The shortfall a
            // customer no longer holds goes into the audit entry below (BR-7).
            $loyalty = $customer
                ? app(LoyaltyService::class)->applyReturn(
                    $customer,
                    $salesReturn,
                    $sale,
                    $share['points_restored'],
                    $share['points_reversed'],
                    $totalReturnAmount
                )
                : ['restored' => 0, 'reversed' => 0];
            $pointsShortfall = max(0, (int) $share['points_reversed'] - $loyalty['reversed']);

            // One ledger row: the items' net refund less their included PPN and the cost of what went back to stock.
            app(SalesReturnProfitService::class)->reverse($salesReturn, $itemValue - $share['discount_deducted'] - $included);

            app(SalesReturnRestockService::class)->restock($salesReturn, $salesReturn->transaction->warehouse_id, $request->user()?->id);

            $salesReturn->loadMissing('transaction.receivable');
            $settlement = $this->calculateSettlement(
                $salesReturn->transaction,
                $totalReturnAmount,
                $salesReturn->return_type
            );

            $salesReturn->update([
                'cashier_shift_id' => $activeShift->id,
                'warehouse_id' => $salesReturn->transaction->warehouse_id,
                'return_type' => $settlement['return_type'],
                'refund_amount' => $settlement['refund_amount'],
                'credited_amount' => $settlement['credited_amount'],
                'service_refunded' => $share['service_refunded'],
                'tax_refunded' => $share['tax_refunded'],
                'tax_included_refunded' => $included,
                'discount_deducted' => $share['discount_deducted'],
                'points_restored' => $loyalty['restored'],
                'points_reversed' => $loyalty['reversed'],
                'total_return_amount' => $totalReturnAmount,
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            // #647: the money already received may now cover what the sale owes.
            app(TransactionTenderService::class)->settleIfCovered($sale);

            if ($salesReturn->transaction->payment_method === 'pay_later' && $salesReturn->transaction->receivable) {
                $receivable = $salesReturn->transaction->receivable()->lockForUpdate()->first();

                if ($receivable) {
                    $receivable->update([
                        'total' => $settlement['receivable_total_after'],
                        'status' => $this->determineReceivableStatus(
                            total: $settlement['receivable_total_after'],
                            paid: (int) $receivable->paid,
                            dueDate: $receivable->due_date,
                        ),
                    ]);
                }
            }

            if (
                $salesReturn->return_type === 'store_credit'
                && $salesReturn->customer_id
                && $salesReturn->credited_amount > 0
            ) {
                CustomerCredit::create([
                    'customer_id' => $salesReturn->customer_id,
                    'sales_return_id' => $salesReturn->id,
                    'amount' => $salesReturn->credited_amount,
                    'balance' => $salesReturn->credited_amount,
                    'notes' => 'Saldo toko dari retur penjualan '.$salesReturn->code,
                ]);
            }
        }, 3); // retried on a deadlock: the restock locks stock by product id, a checkout in cart order

        $salesReturn->refresh();
        $salesReturn->load('items.product');
        $this->auditLogService->log(
            event: 'sales_return.completed',
            module: 'sales_returns',
            auditable: $salesReturn,
            description: 'Retur penjualan diselesaikan.',
            before: $before,
            after: $this->salesReturnAuditPayload($salesReturn, $pointsShortfall),
        );

        return back()->with('success', 'Retur penjualan berhasil diselesaikan.');
    }

    protected function salesReturnAuditPayload(SalesReturn $salesReturn, int $pointsShortfall = 0): array
    {
        return [
            'code' => $salesReturn->code,
            'status' => $salesReturn->status,
            'return_type' => $salesReturn->return_type,
            'refund_amount' => (int) $salesReturn->refund_amount,
            'credited_amount' => (int) $salesReturn->credited_amount,
            'service_refunded' => (int) $salesReturn->service_refunded,
            'tax_refunded' => (int) $salesReturn->tax_refunded,
            // Null on a return completed before #611: no included PPN was recorded then.
            'tax_included_refunded' => $salesReturn->tax_included_refunded === null ? null : (int) $salesReturn->tax_included_refunded,
            'discount_deducted' => (int) $salesReturn->discount_deducted,
            'points_restored' => (int) $salesReturn->points_restored,
            'points_reversed' => (int) $salesReturn->points_reversed,
            // Points this return could not take back because the balance no longer held them (BR-7).
            'points_shortfall' => $pointsShortfall,
            'total_return_amount' => (int) $salesReturn->total_return_amount,
            'transaction_id' => (int) $salesReturn->transaction_id,
            'items_summary' => $salesReturn->items->map(fn (SalesReturnItem $item) => [
                'product_id' => $item->product_id,
                'product_title' => $item->product?->title,
                'qty_return' => (int) $item->qty_return,
                'subtotal_return' => (int) $item->subtotal_return,
                'restock_to_inventory' => (bool) $item->restock_to_inventory,
            ])->values()->all(),
        ];
    }

    // The list's version of the canUseWarehouse() check that resolveAccessible*() make: a list and its detail share one rule.
    protected function whereWarehouseUsable(Builder $transactions, Request $request): void
    {
        $user = $request->user();

        if ($user->isSuperAdmin()) {
            return;
        }

        $warehouseIds = Warehouse::active()->get()
            ->filter(fn (Warehouse $warehouse) => $this->outletAccessService->canUseWarehouse($user, $warehouse))
            ->modelKeys();
        $withoutWarehouse = $this->outletAccessService->canUseWarehouse($user, null);

        $transactions->where(fn (Builder $builder) => $builder
            ->whereIn('warehouse_id', $warehouseIds)
            ->when($withoutWarehouse, fn (Builder $query) => $query->orWhereNull('warehouse_id')));
    }

    protected function resolveAccessibleTransaction(Request $request, int $transactionId): Transaction
    {
        $transaction = Transaction::query()
            ->with([
                'cashier:id,name',
                'customer:id,name',
                'receivable',
                'details.product:id,title,barcode,sku,buy_price,tax_type,tax_rate',
                'details.modifiers',
                'details.salesReturnItems.salesReturn:id,status',
            ])
            ->findOrFail($transactionId);

        $warehouse = $transaction->warehouse_id
            ? Warehouse::find($transaction->warehouse_id)
            : null;
        abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 404);

        return $transaction;
    }

    protected function resolveAccessibleSalesReturn(Request $request, int $salesReturnId): SalesReturn
    {
        $salesReturn = SalesReturn::query()
            ->with([
                'customer:id,name',
                'cashier:id,name',
                'transaction.cashier:id,name',
                'transaction.customer:id,name',
                'transaction.receivable',
                'transaction.details.product:id,title,barcode,sku,buy_price,tax_type,tax_rate',
                'transaction.details.modifiers',
                'transaction.details.salesReturnItems.salesReturn:id,status',
                'items.product:id,title,barcode,sku,buy_price',
                'items.transactionDetail:id,transaction_id,product_id,qty,price',
            ])
            ->findOrFail($salesReturnId);

        $warehouse = $salesReturn->transaction?->warehouse_id
            ? Warehouse::find($salesReturn->transaction->warehouse_id)
            : null;
        abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 404);

        return $salesReturn;
    }

    protected function transformTransactionForEditor(Transaction $transaction, ?SalesReturn $salesReturn = null): array
    {
        $draftItems = collect($salesReturn?->items ?? [])
            ->keyBy('transaction_detail_id');
        $kitchenItems = KitchenItem::where('transaction_id', $transaction->id)
            ->get(['transaction_detail_id', 'status', 'preparing_at'])
            ->keyBy('transaction_detail_id');

        return [
            'id' => $transaction->id,
            'invoice' => $transaction->invoice,
            'created_at' => $transaction->getRawOriginal('created_at')
                ? Carbon::parse($transaction->getRawOriginal('created_at'))->toISOString()
                : null,
            'cashier' => $transaction->cashier ? [
                'id' => $transaction->cashier->id,
                'name' => $transaction->cashier->name,
            ] : null,
            'customer' => $transaction->customer ? [
                'id' => $transaction->customer->id,
                'name' => $transaction->customer->name,
            ] : null,
            'grand_total' => (int) $transaction->grand_total,
            // What a return shares out, for the form's live preview; the server recomputes at draft and complete.
            'bill_share' => $this->returnBillShareService->billShare($transaction),
            'payment_method' => $transaction->payment_method,
            'payment_status' => $transaction->payment_status,
            'receivable' => $transaction->receivable ? [
                'id' => $transaction->receivable->id,
                'total' => (int) $transaction->receivable->total,
                'paid' => (int) $transaction->receivable->paid,
                'status' => $transaction->receivable->status,
                'remaining' => (int) $transaction->receivable->remaining,
            ] : null,
            'details' => $transaction->details->map(function (TransactionDetail $detail) use ($transaction, $draftItems, $kitchenItems) {
                $completedReturnedQty = (int) $detail->salesReturnItems
                    ->filter(fn (SalesReturnItem $item) => $item->salesReturn?->status === 'completed')
                    ->sum('qty_return');

                $draftItem = $draftItems->get($detail->id);
                $qtySold = (int) $detail->qty;
                $kitchenItem = $kitchenItems->get($detail->id);
                $kitchenStatus = $kitchenItem?->status;
                // Being made or made: preparing, ready, or Tidak diambil after the kitchen had started it.
                $cooked = in_array($kitchenStatus, [KitchenItem::STATUS_PREPARING, KitchenItem::STATUS_READY], true)
                    || ($kitchenStatus === KitchenItem::STATUS_NOT_COLLECTED && $kitchenItem->preparing_at !== null);

                return [
                    'id' => $detail->id,
                    // Whether this line's price carried PPN on top: the form's preview weights the tax share by these.
                    'exclusive' => $this->returnBillShareService->isExclusiveLine($transaction, $detail),
                    'product_id' => $detail->product_id,
                    'product' => $detail->product ? [
                        'id' => $detail->product->id,
                        'title' => $detail->product->title,
                        'barcode' => $detail->product->barcode,
                        'sku' => $detail->product->sku,
                    ] : null,
                    'qty' => $qtySold,
                    'price' => (int) $detail->price,
                    // Tells apart two lines of one menu; the model hides the recipe.
                    'modifiers' => $detail->modifiers,
                    'note' => $detail->note,
                    'returned_completed_qty' => $completedReturnedQty,
                    'remaining_returnable_qty' => max(0, $qtySold - $completedReturnedQty),
                    'kitchen_status' => $kitchenStatus,
                    // Already cooked: not put back on the shelf by default (BR-4); the person can change it.
                    'restock_default' => ! $cooked,
                    'draft_item' => $draftItem ? [
                        'qty_return' => (int) $draftItem->qty_return,
                        'return_reason' => $draftItem->return_reason,
                        'restock_to_inventory' => (bool) $draftItem->restock_to_inventory,
                        'subtotal' => (int) $draftItem->subtotal,
                    ] : null,
                ];
            })->values(),
        ];
    }

    protected function transformSalesReturn(SalesReturn $salesReturn): array
    {
        // The sale's copy of each line: option names, prices and note as sold.
        $lines = TransactionDetail::with('modifiers')->where('transaction_id', $salesReturn->transaction_id)->get()->keyBy('id');

        return [
            'id' => $salesReturn->id,
            'code' => $salesReturn->code,
            'status' => $salesReturn->status,
            'return_type' => $salesReturn->return_type,
            'refund_amount' => (int) $salesReturn->refund_amount,
            'credited_amount' => (int) $salesReturn->credited_amount,
            'service_refunded' => (int) $salesReturn->service_refunded,
            'tax_refunded' => (int) $salesReturn->tax_refunded,
            'tax_included_refunded' => $salesReturn->tax_included_refunded === null ? null : (int) $salesReturn->tax_included_refunded,
            'discount_deducted' => (int) $salesReturn->discount_deducted,
            'points_restored' => (int) $salesReturn->points_restored,
            'points_reversed' => (int) $salesReturn->points_reversed,
            'total_return_amount' => (int) $salesReturn->total_return_amount,
            'notes' => $salesReturn->notes,
            'created_at' => optional($salesReturn->created_at)?->toISOString(),
            'completed_at' => optional($salesReturn->completed_at)?->toISOString(),
            'cashier' => $salesReturn->cashier ? [
                'id' => $salesReturn->cashier->id,
                'name' => $salesReturn->cashier->name,
            ] : null,
            'customer' => $salesReturn->customer ? [
                'id' => $salesReturn->customer->id,
                'name' => $salesReturn->customer->name,
            ] : null,
            'transaction' => [
                'id' => $salesReturn->transaction?->id,
                'invoice' => $salesReturn->transaction?->invoice,
            ],
            'items' => $salesReturn->items->map(function (SalesReturnItem $item) use ($lines) {
                return [
                    'id' => $item->id,
                    'transaction_detail_id' => $item->transaction_detail_id,
                    'product' => $item->product ? [
                        'id' => $item->product->id,
                        'title' => $item->product->title,
                        'barcode' => $item->product->barcode,
                        'sku' => $item->product->sku,
                    ] : null,
                    'modifiers' => $lines->get($item->transaction_detail_id)->modifiers ?? [],
                    'note' => $lines->get($item->transaction_detail_id)?->note,
                    'qty_sold' => (int) $item->qty_sold,
                    'qty_returned_before' => (int) $item->qty_returned_before,
                    'qty_return' => (int) $item->qty_return,
                    'unit_price' => (int) $item->unit_price,
                    'subtotal' => (int) $item->subtotal,
                    'return_reason' => $item->return_reason,
                    'restock_to_inventory' => (bool) $item->restock_to_inventory,
                ];
            })->values(),
        ];
    }

    protected function transactionHasReturnableItems(Transaction $transaction): bool
    {
        return $transaction->details->contains(function (TransactionDetail $detail) {
            $completedReturnedQty = (int) $detail->salesReturnItems
                ->filter(fn (SalesReturnItem $item) => $item->salesReturn?->status === 'completed')
                ->sum('qty_return');

            return $completedReturnedQty < (int) $detail->qty;
        });
    }

    protected function prepareDraftPayload(Transaction $transaction, array $validated, ?int $excludeSalesReturnId = null): array
    {
        $details = $transaction->details->keyBy('id');
        $returnedQtyMap = $this->getCompletedReturnedQtyMap($transaction->id, $excludeSalesReturnId);

        $returnType = $validated['return_type'];

        if (! $transaction->customer_id) {
            $returnType = 'refund_cash';
        }

        $items = collect($validated['items'])
            ->map(function (array $item) use ($details, $returnedQtyMap) {
                $detail = $details->get((int) $item['transaction_detail_id']);

                if (! $detail) {
                    throw ValidationException::withMessages([
                        'items' => 'Ada item retur yang tidak cocok dengan transaksi asal.',
                    ]);
                }

                $qtyReturn = (int) ($item['qty_return'] ?? 0);

                if ($qtyReturn < 1) {
                    return null;
                }

                $qtyReturnedBefore = (int) ($returnedQtyMap[$detail->id] ?? 0);
                $remainingQty = (int) $detail->qty - $qtyReturnedBefore;

                if ($qtyReturn > $remainingQty) {
                    throw ValidationException::withMessages([
                        'items' => 'Qty retur melebihi sisa qty yang bisa diretur.',
                    ]);
                }

                if (blank($item['return_reason'] ?? null)) {
                    throw ValidationException::withMessages([
                        'items' => 'Alasan retur wajib diisi untuk setiap item yang diretur.',
                    ]);
                }

                return [
                    'transaction_detail_id' => $detail->id,
                    'product_id' => $detail->product_id,
                    'qty_sold' => (int) $detail->qty,
                    'qty_returned_before' => $qtyReturnedBefore,
                    'qty_return' => $qtyReturn,
                    'unit_price' => (int) round((int) $detail->price / max(1, (int) $detail->qty)),
                    'subtotal' => $detail->returnAmount($qtyReturnedBefore, $qtyReturn),
                    'return_reason' => trim($item['return_reason']),
                    'restock_to_inventory' => (bool) ($item['restock_to_inventory'] ?? true),
                ];
            })
            ->filter()
            ->values();
        $exclusiveItemValue = (int) $items->sum(function (array $item) use ($transaction, $details) {
            $detail = $details->get($item['transaction_detail_id']);

            return $detail && $this->returnBillShareService->isExclusiveLine($transaction, $detail) ? (int) $item['subtotal'] : 0;
        });

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Pilih minimal satu item retur dengan qty lebih dari 0.',
            ]);
        }

        $itemValue = (int) $items->sum('subtotal');
        $share = $this->returnBillShareService->forReturn($transaction, $itemValue, $excludeSalesReturnId, exclusiveValue: $exclusiveItemValue);
        $totalReturnAmount = $itemValue - $share['discount_deducted'] + $share['service_refunded'] + $share['tax_refunded'];
        $settlement = $this->calculateSettlement($transaction, $totalReturnAmount, $returnType);

        return [
            'return_type' => $settlement['return_type'],
            'notes' => $validated['notes'] ?? null,
            'refund_amount' => $settlement['refund_amount'],
            'credited_amount' => $settlement['credited_amount'],
            'service_refunded' => $share['service_refunded'],
            'tax_refunded' => $share['tax_refunded'],
            'discount_deducted' => $share['discount_deducted'],
            'points_restored' => $share['points_restored'],
            'points_reversed' => $share['points_reversed'],
            'total_return_amount' => $totalReturnAmount,
            'items' => $items->all(),
        ];
    }

    protected function calculateSettlement(Transaction $transaction, int $totalReturnAmount, string $returnType): array
    {
        $resolvedReturnType = ! $transaction->customer_id && $returnType === 'store_credit'
            ? 'refund_cash'
            : $returnType;

        $refundAmount = 0;
        $creditedAmount = 0;
        $receivableTotalAfter = null;

        if ($transaction->payment_method === 'pay_later' && $transaction->receivable) {
            $currentTotal = (int) $transaction->receivable->total;
            $paid = (int) $transaction->receivable->paid;
            $receivableTotalAfter = max(0, $currentTotal - $totalReturnAmount);
            // Only the overpayment this return adds: earlier returns already settled paid - currentTotal.
            $settlementAmount = max(0, $paid - $receivableTotalAfter) - max(0, $paid - $currentTotal);

            if ($resolvedReturnType === 'store_credit') {
                $creditedAmount = $settlementAmount;
            } else {
                $refundAmount = $settlementAmount;
            }
        } elseif ($transaction->payment_status === 'paid') {
            if ($resolvedReturnType === 'store_credit') {
                $creditedAmount = $totalReturnAmount;
            } else {
                $refundAmount = $totalReturnAmount;
            }
        }

        return [
            'return_type' => $resolvedReturnType,
            'refund_amount' => $refundAmount,
            'credited_amount' => $creditedAmount,
            'receivable_total_after' => $receivableTotalAfter,
        ];
    }

    protected function determineReceivableStatus(int $total, int $paid, $dueDate): string
    {
        if ($paid >= $total) {
            return 'paid';
        }

        if ($paid > 0) {
            return 'partial';
        }

        if ($dueDate && now()->startOfDay()->gt($dueDate->copy()->startOfDay())) {
            return 'overdue';
        }

        return 'unpaid';
    }

    /**
     * Returned quantity per sale line over the sale's completed returns. A completion passes `$locking`, after the sale
     * lock: a plain read can be older than the completion it waited for (REPEATABLE READ), and FOR UPDATE does not
     * reach into a subquery, hence two queries (#486).
     */
    protected function getCompletedReturnedQtyMap(int $transactionId, ?int $excludeSalesReturnId = null, bool $locking = false): Collection
    {
        $returnIds = SalesReturn::query()
            ->where('transaction_id', $transactionId)
            ->where('status', 'completed')
            ->when($locking, fn (Builder $query) => $query->lockForUpdate())
            ->pluck('id');

        return SalesReturnItem::query()
            ->selectRaw('transaction_detail_id, COALESCE(SUM(qty_return), 0) as total_qty')
            ->whereIn('sales_return_id', $returnIds)
            // Excluded here: `id != ?` above made MySQL scan by primary key and lock a waiting completion's draft (deadlock).
            ->when($excludeSalesReturnId, fn (Builder $query, int $id) => $query->where('sales_return_id', '!=', $id))
            ->when($locking, fn (Builder $query) => $query->lockForUpdate())
            ->groupBy('transaction_detail_id')
            ->pluck('total_qty', 'transaction_detail_id');
    }

    /**
     * Locks the sale a return is completed against, so the return and a payment (or another return) of that sale are
     * serialised: the second one waits, and the settlement is worked out on the locked sale and receivable. Call it after
     * cancelForReturn (kitchen and dine-order locks) and before the returned-quantity check and any stock row. pay()
     * takes the dine order, then the sale (a dine bill has no receivable); the payment webhook and the receivable payments
     * take a receivable before its sale; a shift close takes kitchen items, dine orders, then sales; transactions:expire
     * takes the sale before stock.
     */
    protected function lockSaleForReturn(SalesReturn $salesReturn): Transaction
    {
        // A sale gets its receivable at checkout, never later: locking only a known one, by key, takes no gap lock.
        $receivableId = Receivable::where('transaction_id', $salesReturn->transaction_id)->value('id');
        $receivable = $receivableId ? Receivable::whereKey($receivableId)->lockForUpdate()->first() : null;
        $sale = Transaction::whereKey($salesReturn->transaction_id)->lockForUpdate()->firstOrFail();

        // BR-3 (decision 21): a return on a sale in an open split is refused until its unpaid parts are cancelled. Here,
        // after the sale lock, so both the web and the API complete pass it (the API used to skip it). Both reads lock:
        // a plain read would fix the REPEATABLE READ view before the sale lock and could miss a split opened meanwhile.
        $openSplit = BillSplit::openFor($sale->id, locking: true);
        if ($openSplit !== null && $openSplit->parts()->lockForUpdate()->where('status', BillSplitPart::STATUS_UNPAID)->exists()) {
            throw ValidationException::withMessages([
                'sales_return' => 'Batalkan bagian split yang belum dibayar dulu',
            ]);
        }

        // #663: nor on a sale that waits for a pay-together transfer, or its confirm would charge the returned goods.
        if (BillPayment::heldBillIds([$sale->id], locking: true) !== []) {
            throw ValidationException::withMessages(['sales_return' => __('messages.bill_together.waiting')]);
        }

        // The copy loaded before the lock may predate a payment: the settlement is worked out on the locked rows.
        $salesReturn->setRelation('transaction', $sale->setRelation('receivable', $receivable));

        return $sale;
    }

    protected function ensureDraft(SalesReturn $salesReturn): void
    {
        if (! $salesReturn->isDraft()) {
            throw ValidationException::withMessages([
                'sales_return' => 'Retur penjualan yang sudah selesai tidak dapat diubah lagi.',
            ]);
        }
    }

    protected function ensureSalesReturnTablesExist(): void
    {
        if (! Schema::hasTable('sales_returns') || ! Schema::hasTable('sales_return_items')) {
            abort(503, 'Fitur retur penjualan belum siap. Jalankan migrasi database terlebih dahulu.');
        }
    }

    protected function generateCode(): string
    {
        do {
            $code = 'SR-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
        } while (SalesReturn::where('code', $code)->exists());

        return $code;
    }
}
