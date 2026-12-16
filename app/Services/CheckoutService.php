<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\DiscountApprovalLog;
use App\Models\ModifierOption;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Services\Modifiers\ModifierSelection;
use App\Support\CashRounding;
use App\Support\Checkout\CheckoutContext;
use App\Support\Checkout\CheckoutResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly PricingService $pricingService,
        private readonly LoyaltyService $loyaltyService,
        private readonly PriceListService $priceListService,
        private readonly BatchService $batchService,
        private readonly TransactionTenderService $tenderService,
        private readonly StockMutationService $stockMutationService,
        private readonly InventoryCostService $inventoryCostService,
        private readonly KitchenIntakeService $kitchenIntake,
        private readonly ComponentStockService $componentStock,
        private readonly CustomerCreditService $customerCredit,
        private readonly AddOnOrderService $addOnOrderService,
        private readonly ProfitLedgerService $profitLedger,
        private readonly AuditLogService $auditLog,
        private readonly MenuSoldOutService $menuSoldOut,
        private readonly QueueNumberService $queueNumber,
    ) {}

    public function execute(CheckoutContext $ctx): CheckoutResult
    {
        // attempts: a backstop for the deadlocks still left (a store-credit return of the same customer takes stock before
        // the customer; #494 gives every checkout and approval one order, but not that return). The closure only writes
        // to the database, so the victim runs again.
        return DB::transaction(function () use ($ctx) {
            $activeShift = $this->cashierShiftService->requireActiveShiftForUser(
                $ctx->userId,
                lockForUpdate: true,
            );

            // The customer row is locked before the first plain read, so a loyalty write or a credit read sees it current,
            // and every checkout and credit approval for the same customer takes the same order (shift, customer, stock).
            $lockedCustomer = $ctx->customer ? $this->customerCredit->lock($ctx->customer->id) : null;

            // The add-on parent is locked, after the customer lock (#494: no plain read before it), so a cancellation of
            // that sale cannot land between this check and the new sale.
            $original = $ctx->addOnTo ? Transaction::where('invoice', $ctx->addOnTo)->lockForUpdate()->first() : null;
            $parentId = $ctx->addOnTo ? $this->addOnOrderService->resolveForPos($original, $activeShift) : null;
            $carts = Cart::with('product')
                ->where('cashier_id', $ctx->userId)
                ->active()
                ->when($ctx->onlyCartIds, fn ($q, $ids) => $q->whereIn('id', $ids))
                ->get();

            if ($carts->isEmpty()) {
                abort(422, 'Keranjang kosong.');
            }

            // REQ-014: before any write, so every payment method is refused alike and the cart stays.
            if (! $ctx->offlineSync) {
                $this->menuSoldOut->refuseMarked($carts->pluck('product'), $activeShift->warehouse?->outlet);
            }

            $selections = ModifierSelection::forCheckout($carts, $ctx->outlet, $activeShift->warehouse_id);

            // A cap (API, offline sync) asks the preview for at most the balance the lock holds, so the whole bill
            // (tax, manual discount, earned points) is computed from the capped redemption. A refusal is decided below.
            $askedRedeem = $ctx->requestedRedeemPoints;
            $redeemRequest = $lockedCustomer && $ctx->pointsShortfall !== 'refuse'
                ? max(0, min($askedRedeem, (int) $lockedCustomer->loyalty_points))
                : $askedRedeem;

            $pricingPreview = $this->pricingService->previewCart($carts, $ctx->customer, null, $ctx->outlet);
            $checkoutPreview = $this->loyaltyService->previewCheckout(
                $pricingPreview,
                $ctx->customer,
                [
                    'manual_discount' => $ctx->manualDiscount,
                    'shipping_cost' => $ctx->shippingCost,
                    'redeem_points' => $redeemRequest,
                    'voucher' => $ctx->voucher,
                    'order_type' => $ctx->orderType,
                ],
                null,
                $ctx->outlet,
            );

            // #612: compares what the sale would redeem with the balance read under the customer lock.
            $this->assertPointsHeld($lockedCustomer, (int) data_get($checkoutPreview, 'summary.applied_redeem_points', 0), $askedRedeem, $ctx->pointsShortfall);

            $grandTotal = (int) data_get($checkoutPreview, 'summary.grand_total', 0);
            $appliedManualDiscount = (int) data_get($checkoutPreview, 'summary.manual_discount_total', 0);
            $loyaltyDiscount = (int) data_get($checkoutPreview, 'summary.loyalty_discount_total', 0);
            $subtotalAfterPromo = (int) data_get($pricingPreview, 'summary.subtotal_after_promo', 0);
            $voucherDiscount = (int) data_get($checkoutPreview, 'summary.voucher_discount_total', 0);

            // REQ-010: only cash is rounded, and the difference is kept apart from the sale value.
            $cashRounding = $ctx->isCashPayment && ! $ctx->useTenders
                ? CashRounding::adjustment($grandTotal, CashRounding::unitFor($ctx->outlet))
                : 0;

            if ($ctx->isCashPayment && $ctx->cashAmount < $grandTotal + $cashRounding) {
                throw ValidationException::withMessages([
                    'cash' => 'Uang tunai kurang dari total belanja.',
                ]);
            }

            $tenders = $ctx->useTenders
                ? $this->tenderService->normalize($ctx->tenderInput, $grandTotal, allowEmpty: false, outlet: $ctx->outlet)
                : [];

            if ($ctx->useTenders) {
                $cashRounding = (int) collect($tenders)->sum('rounding');
            }

            $tenderCash = (int) collect($tenders)->where('method', TransactionTender::METHOD_CASH)->sum('cash_received');
            $tenderChange = (int) collect($tenders)->sum('change');
            $paymentMethod = $ctx->useTenders
                ? (count($tenders) > 1 ? 'split' : $tenders[0]['method'])
                : ($ctx->isPayLater ? 'pay_later' : ($ctx->paymentGateway ?: 'cash'));
            $paymentStatus = $ctx->useTenders
                ? $this->tenderService->aggregateStatus($tenders)
                : ($ctx->isCashPayment ? 'paid' : ($ctx->isPayLater ? 'unpaid' : 'pending'));
            $tenderBankAccountId = $ctx->useTenders
                ? (collect($tenders)->firstWhere('bank_account_id', '!==', null)['bank_account_id'] ?? null)
                : ($ctx->paymentGateway === 'bank_transfer' ? $ctx->bankAccountId : null);

            $transaction = Transaction::create([
                'cashier_id' => $ctx->userId,
                'cashier_shift_id' => $activeShift->id,
                'parent_transaction_id' => $parentId,
                // An add-on carries the number of the order it joins, from the sale locked above (REQ-012 AC-09).
                'queue_number' => $parentId ? $original->queue_number : null,
                'warehouse_id' => $activeShift->warehouse_id,
                'customer_id' => $ctx->customer?->id,
                'invoice' => 'TRX-'.strtoupper(Str::random(10)),
                'cash' => $ctx->useTenders ? $tenderCash : $ctx->cashAmount,
                'change' => $ctx->useTenders ? $tenderChange : max(0, $ctx->cashAmount - $grandTotal - $cashRounding),
                'cash_rounding' => $cashRounding,
                'discount' => $appliedManualDiscount,
                'loyalty_points_redeemed' => (int) data_get($checkoutPreview, 'summary.applied_redeem_points', 0),
                'loyalty_discount_total' => $loyaltyDiscount,
                'customer_voucher_discount' => $voucherDiscount,
                'customer_voucher_code' => data_get($checkoutPreview, 'voucher.code'),
                'customer_voucher_name' => data_get($checkoutPreview, 'voucher.name'),
                'shipping_cost' => $ctx->shippingCost,
                'grand_total' => $grandTotal,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'is_pay_later' => $ctx->isPayLater,
                'bank_account_id' => $tenderBankAccountId,
                'order_type' => $ctx->orderType,
                'order_name' => $ctx->orderName,
                'note' => $ctx->note,
                'tax_rate' => data_get($checkoutPreview, 'summary.tax_rate'),
                'tax_total' => data_get($checkoutPreview, 'summary.tax_total', 0),
                'tax_included' => data_get($checkoutPreview, 'summary.tax_included', 0),
                'tax_included_rate' => data_get($checkoutPreview, 'summary.tax_included_rate'),
                'service_charge' => data_get($checkoutPreview, 'summary.service_charge'),
                'service_charge_rate' => data_get($checkoutPreview, 'summary.service_charge_rate'),
                'tax_kind' => data_get($checkoutPreview, 'summary.tax_kind'),
                'tax_base' => data_get($checkoutPreview, 'summary.tax_base'),
                'customer_npwp' => $ctx->customerNpwp,
                'price_list_id' => $this->priceListService->getApplicablePriceList($ctx->customer, $ctx->outlet)?->id,
                'client_uuid' => $ctx->clientUuid,
                'sync_fingerprint' => $ctx->syncFingerprint,
            ]);

            if ($ctx->useTenders) {
                $transaction->tenders()->createMany($tenders);
            }

            if ($parentId) {
                $this->addOnOrderService->record($transaction);
            }

            $this->processCartItems($transaction, $carts, $selections, $pricingPreview, $ctx->outlet, $subtotalAfterPromo, $appliedManualDiscount, $activeShift->warehouse_id, $ctx->userId);

            $needsDiscountApproval = $appliedManualDiscount > 0 && $transaction->needsDiscountApproval();

            // The sale is created already paid, before its lines exist, so the Transaction `updated` hook never sees it.
            // Money first: a kitchen-intake failure is reported, never allowed to undo a payment.
            // A pay-later sale is unpaid but goes to the kitchen at once (its settle later never intakes: see Transaction's hook).
            // A Pay-now sale waiting for its discount approval is not paid yet (REQ-003 AC-02): it is stored paid until the caller
            // marks it pending_approval, so skip it here; the approval, or the rest collected after a denial, pays it and the hook takes it in.
            if ($ctx->isPayLater || ! $needsDiscountApproval) {
                DB::afterCommit(fn () => rescue(fn () => $ctx->isPayLater
                    ? $this->kitchenIntake->intakeUnpaid($transaction)
                    : $this->kitchenIntake->intake($transaction)));
            }

            Cart::where('cashier_id', $ctx->userId)
                ->active()
                ->when($ctx->onlyCartIds, fn ($q, $ids) => $q->whereIn('id', $ids))
                ->delete();

            $this->loyaltyService->finalizeTransaction($transaction, $ctx->customer, $checkoutPreview);

            // Only a customer with "Boleh piutang" owes a receivable; a guest or other customer leaves an unpaid sale without one.
            if ($ctx->isPayLater && $ctx->customer?->may_buy_on_credit) {
                // The customer is locked since the start, so two cashiers cannot both fit under one limit (REQ-007 BR-3).
                // A refusal rolls the whole sale back. An approved exception waives the rules for this one sale.
                if (! $ctx->creditApproved) {
                    $this->customerCredit->guard($ctx->customer->id, $grandTotal);
                }

                Receivable::create([
                    'customer_id' => $ctx->customer->id,
                    'transaction_id' => $transaction->id,
                    'invoice' => $transaction->invoice,
                    'total' => $grandTotal,
                    'paid' => 0,
                    'due_date' => $ctx->dueDate,
                    'status' => 'unpaid',
                ]);
            }

            // Last: its counter lock is the final lock of the sale, and a refusal above has taken no number.
            $queueWarning = $parentId ? null : $this->queueNumber->assign($transaction, $ctx);

            return new CheckoutResult(
                transaction: $transaction->fresh(['customer']),
                pricingPreview: $pricingPreview,
                checkoutPreview: $checkoutPreview,
                needsDiscountApproval: $needsDiscountApproval,
                appliedManualDiscount: $appliedManualDiscount,
                tenders: $tenders,
                paymentMethod: $paymentMethod,
                paymentStatus: $paymentStatus,
                tenderBankAccountId: $tenderBankAccountId,
                queueWarning: $queueWarning,
            );
        }, attempts: 3); // retried on a deadlock: an add-on holds sales of a shift that another cashier may be closing
    }

    /** A sale whose manual discount is over the threshold waits for a discount approver before it counts as owed or paid. */
    public function requestDiscountApproval(CheckoutResult $result, int $cashierId): void
    {
        $result->transaction->update([
            'discount_approval_status' => 'pending',
            'payment_status' => 'pending_approval',
        ]);

        DiscountApprovalLog::create([
            'transaction_id' => $result->transaction->id,
            'cashier_id' => $cashierId,
            'requested_discount' => $result->appliedManualDiscount,
            'status' => 'pending',
        ]);
    }

    private function processCartItems(
        Transaction $transaction,
        $carts,
        array $selections,
        array $pricingPreview,
        $outlet,
        int $subtotalAfterPromo,
        int $appliedManualDiscount,
        ?int $warehouseId,
        int $userId,
    ): void {
        $pricingItems = collect($pricingPreview['items']);
        // withTrashed: an option deleted since the check above still has the recipe this sale was priced with.
        $recipes = ModifierOption::withTrashed()->with('components')
            ->findMany(collect($selections)->pluck('options.*.id')->flatten()->all())->keyBy('id');
        $this->componentStock->lock($carts->pluck('product')
            ->flatMap(fn (Product $product) => $product->is_composite ? $product->components->modelKeys() : [$product->id])
            ->merge($recipes->flatMap->components->pluck('id')), $warehouseId);
        $profitLines = [];

        foreach ($carts as $cart) {
            $pricingItem = $pricingItems->firstWhere('cart_id', $cart->id);
            $lineTotal = (int) data_get($pricingItem, 'line_total', $cart->price);
            $linePromoDiscount = (int) data_get($pricingItem, 'line_discount_total', 0);
            $baseUnitPrice = (int) data_get($pricingItem, 'base_unit_price', $cart->product->sell_price);
            $unitPrice = (int) data_get($pricingItem, 'effective_unit_price', $cart->product->sell_price);

            $product = Product::find($cart->product_id);

            if ($product->is_raw_material) {
                throw ValidationException::withMessages([
                    'stock' => "{$product->title} adalah bahan baku dan tidak dapat dijual.",
                ]);
            }

            $selection = $selections[$cart->id] ?? null;
            $options = $selection['options'] ?? [];

            // Frozen HPP: read the warehouse average before the stock decrement below (REQ-002 §6.6).
            $costTotal = $this->inventoryCostService->lineCost($product, $warehouseId, $cart->qty, (float) ($cart->conversion_factor ?? 1));
            $costTotal += $this->inventoryCostService->recipeCost(
                collect($options)->flatMap(fn (array $option) => $recipes[$option['id']]->components), $warehouseId, $cart->qty
            );

            $detail = $transaction->details()->create([
                'transaction_id' => $transaction->id,
                'product_id' => $cart->product_id,
                'unit_id' => $cart->unit_id,
                'conversion_factor' => $cart->conversion_factor,
                'qty' => $cart->qty,
                'base_unit_price' => $baseUnitPrice,
                'unit_price' => $unitPrice,
                'price' => $lineTotal,
                'discount_total' => $linePromoDiscount,
                'cost_total' => $costTotal,
                'needs_preparation' => $product->needs_preparation, // frozen: intake and self-heal read the sale-time flag
                // Frozen like the flag: a product edited later never changes what this line was charged (#582).
                'tax_type' => $product->tax_type,
                'tax_rate' => $product->tax_rate,
                'pricing_rule_id' => data_get($pricingItem, 'pricing_rule.id'),
                'pricing_rule_name' => data_get($pricingItem, 'pricing_rule.name'),
                'pricing_rule_kind' => data_get($pricingItem, 'pricing_rule.kind'),
                'pricing_group_key' => data_get($pricingItem, 'pricing_group_key'),
                'pricing_group_label' => data_get($pricingItem, 'pricing_group_label'),
                'note' => $cart->note,
                'modifier_total' => $selection['unit_total'] ?? 0,
            ]);
            $detail->modifiers()->createMany(ModifierSelection::snapshot($options, $recipes));

            foreach ($options as $option) {
                $refusal = __('messages.modifiers.option_sold_out', ['menu' => $product->title, 'option' => $option['name']]);
                $this->componentStock->deduct($transaction, $recipes[$option['id']]->components, 1, (int) $cart->qty, $warehouseId, "opsi {$option['name']} {$product->title}", $userId, $refusal);
            }

            $profitLines[] = [
                'price' => $lineTotal,
                'cost_total' => $costTotal,
                'included_ppn' => $this->profitLedger->includedPpn($product, $lineTotal, $outlet, $transaction->tax_kind, $detail),
            ];

            if ($product->is_composite) {
                $product->load('components');
                $this->componentStock->deduct($transaction, $product->components->whereInstanceOf(Product::class), 1, (int) $cart->qty, $warehouseId, "komponen komposit {$product->title}", $userId);
            } else {
                $baseQty = (int) round($cart->qty * (float) ($cart->conversion_factor ?? 1));

                $pw = $warehouseId
                    ? ProductWarehouse::where([
                        'product_id' => $product->id,
                        'warehouse_id' => $warehouseId,
                    ])->lockForUpdate()->first()
                    : null;
                // Read fresh: this line's options may have taken from the menu since $product was loaded.
                $available = (int) ($pw ? $pw->stock : Product::lockForUpdate()->findOrFail($product->id)->stock);
                if ($available < $baseQty) {
                    throw ValidationException::withMessages([
                        'stock' => "Stok {$product->title} tidak mencukupi. Tersedia: {$available}.",
                    ]);
                }
                $stockBefore = $available;
                if ($pw) {
                    $pw->decrement('stock', $baseQty);
                }
                $product->decrement('stock', $baseQty);

                $this->stockMutationService->recordMutation(
                    product: $product,
                    warehouseId: $warehouseId,
                    referenceType: 'transaction',
                    referenceId: $transaction->id,
                    mutationType: 'out',
                    qty: $baseQty,
                    stockBefore: $stockBefore,
                    stockAfter: $stockBefore - $baseQty,
                    notes: "Penjualan {$transaction->invoice}",
                    userId: $userId,
                );

                if ($warehouseId) {
                    $batches = ProductBatch::where('product_id', $product->id)
                        ->where('warehouse_id', $warehouseId)
                        ->where('stock', '>', 0)
                        ->where(function (Builder $q) {
                            $q->whereNull('expired_at')->orWhere('expired_at', '>', now());
                        })
                        ->orderBy('expired_at')
                        ->orderBy('received_at')
                        ->lockForUpdate()
                        ->get();

                    if ($batches->isNotEmpty()) {
                        $covered = (int) $batches->sum('stock');
                        if ($covered < $baseQty) {
                            throw ValidationException::withMessages([
                                'stock' => "Stok batch {$product->title} tidak mencukupi. Tersedia: {$covered}.",
                            ]);
                        }
                        $remaining = $baseQty;
                        $firstBatchId = null;
                        foreach ($batches as $batch) {
                            if ($remaining <= 0) {
                                break;
                            }
                            $take = min((int) $batch->stock, $remaining);
                            $batch->decrement('stock', $take);
                            $remaining -= $take;
                            $firstBatchId ??= $batch->id;
                            $detail->batchAllocations()->create([
                                'product_batch_id' => $batch->id,
                                'qty' => $take,
                            ]);
                        }
                        $detail->update(['product_batch_id' => $firstBatchId]);
                    }
                }
            }
        }

        // One builder for checkout and a denied discount (BR-6); cumulative shares keep the rows exact to the rupiah.
        $this->profitLedger->writeRows($transaction, $profitLines);
    }

    /**
     * #612 BR-1..BR-5: what the sale redeems against the balance the customer lock holds. `refuse` (POS web) throws
     * BR-2's wording before any write; `cap_audit` (offline sync) leaves one audit row; `cap` (the token API) was
     * already clamped before the preview. Called under the lock, before Transaction::create.
     */
    private function assertPointsHeld(?Customer $locked, int $appliedRedeem, int $askedRedeem, string $pointsShortfall): void
    {
        if (! $locked) {
            return;
        }

        $pointsLeft = (int) $locked->loyalty_points;

        if ($pointsShortfall === 'refuse' && $askedRedeem > $pointsLeft) {
            // Ids and counts only: no customer name in the log.
            Log::info('loyalty.points_refused', ['customer_id' => $locked->id, 'wanted' => $askedRedeem, 'left' => $pointsLeft]);

            // Before any write: the throw rolls the transaction back, so the cart stays and nothing is booked.
            throw ValidationException::withMessages([
                'redeem_points' => __('messages.loyalty.points_short', ['n' => $pointsLeft], request()->is('api/*') ? 'id' : null),
            ]);
        }

        if ($pointsShortfall === 'cap_audit' && $askedRedeem > $pointsLeft) {
            $this->auditLog->log(
                event: 'loyalty.redeem_short_on_sync',
                module: 'loyalty',
                auditable: $locked,
                description: 'Poin pelanggan kurang saat sinkronisasi; penukaran dibatasi ke saldo tersisa.',
                meta: ['asked' => $askedRedeem, 'applied' => $appliedRedeem, 'balance' => $pointsLeft],
            );
        }
    }
}
