<?php

namespace App\Models;

use App\Services\KitchenIntakeService;
use Closure;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Transaction extends Model
{
    use HasFactory;

    // Neutral payment_method of an accepted dine-in bill until the cashier settles it.
    public const METHOD_OPEN_BILL = 'open_bill';

    // A bill settled through the split ledger: its money is counted from bill_payments, not its grand_total.
    public const METHOD_BILL_SPLIT = 'bill_split';

    protected static function booted(): void
    {
        // The day the money arrived, which the payment-fee line counts by (#690): set the first time a sale becomes paid,
        // never moved. A sale created paid takes its own creation time.
        static::saving(function (Transaction $transaction) {
            if ($transaction->payment_status === 'paid' && $transaction->paid_at === null
                && (! $transaction->exists || $transaction->isDirty('payment_status'))) {
                $transaction->paid_at = $transaction->exists ? now() : ($transaction->created_at ?? now());
            }
        });

        // Whichever way a bill becomes paid (cash, a confirmed transfer, ...) may be what completes a served dine-in order.
        static::updated(function (Transaction $transaction) {
            if ($transaction->wasChanged('payment_status') && $transaction->payment_status === 'paid') {
                $transaction->dineOrder?->completeIfSettled();
                // Every paid-by-update path (confirmed transfer, webhooks, split, dine-in pay) reaches the kitchen here.
                // Not a pay-later sale (marked by the flag, since a later settle can change payment_method): its items are
                // recorded at checkout, so paying the receivable later (including a pre-release one) adds nothing. Money first: a kitchen-intake failure is reported, never allowed to undo a payment.
                if (! $transaction->is_pay_later) {
                    DB::afterCommit(fn () => rescue(fn () => app(KitchenIntakeService::class)->intake($transaction)));
                }
            }
        });

        static::creating(function ($transaction) {
            $transaction->access_token = (string) Str::uuid();
        });
    }

    protected $fillable = [
        'cashier_id',
        'cashier_shift_id',
        'parent_transaction_id',
        'queue_number', // the other queue_* columns are the server's own (QueueNumberService)
        'warehouse_id',
        'customer_id',
        'invoice',
        'client_uuid',
        'sync_fingerprint',
        'cash',
        'change',
        'cash_rounding',
        'discount',
        'loyalty_points_earned',
        'loyalty_points_redeemed',
        'loyalty_discount_total',
        'customer_voucher_discount',
        'customer_voucher_code',
        'customer_voucher_name',
        'shipping_cost',
        'grand_total',
        'payment_method',
        'payment_status',
        'payment_attempt',
        'payment_failure_reason',
        'late_superseded_payment_at',
        'paid_after_close_at',
        'paid_after_close_amount',
        'overpaid_amount',
        'transfer_received_amount',
        'is_pay_later',
        'payment_reference',
        'payment_url',
        'qr_string',
        'order_type',
        'order_name',
        'note',
        'bank_account_id',
        'tax_rate',
        'tax_total',
        'tax_included',
        'tax_included_rate',
        'service_charge',
        'service_charge_rate',
        'tax_kind',
        'tax_base',
        'customer_npwp',
        'price_list_id',
        'discount_approved_by',
        'discount_approved_at',
        'discount_approval_status',
        'access_token',
    ];

    protected $casts = [
        'queue_outlet_id' => 'integer',
        'queue_seq' => 'integer',
        'is_pay_later' => 'boolean',
        'cashier_id' => 'integer',
        'cashier_shift_id' => 'integer',
        'customer_id' => 'integer',
        'parent_transaction_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'cash' => 'integer',
        'change' => 'integer',
        'cash_rounding' => 'integer',
        'discount' => 'integer',
        'loyalty_points_earned' => 'integer',
        'loyalty_points_redeemed' => 'integer',
        'loyalty_discount_total' => 'integer',
        'customer_voucher_discount' => 'integer',
        'shipping_cost' => 'integer',
        'grand_total' => 'integer',
        'bank_account_id' => 'integer',
        'tax_rate' => 'decimal:2',
        'tax_total' => 'integer',
        'tax_included' => 'integer',
        'tax_included_rate' => 'decimal:2',
        'service_charge' => 'integer',
        'service_charge_rate' => 'decimal:2',
        'tax_base' => 'integer',
        'discount_approved_at' => 'datetime',
        'paid_at' => 'datetime',
        'payment_attempt' => 'integer',
        'late_superseded_payment_at' => 'datetime',
        'paid_after_close_at' => 'datetime',
        'paid_after_close_amount' => 'integer',
        'overpaid_amount' => 'integer',
        'transfer_received_amount' => 'integer',
    ];

    /** @return HasMany<TransactionDetail, $this> */
    public function details(): HasMany
    {
        return $this->hasMany(TransactionDetail::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * cashier
     *
     * @return void
     */
    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function cashierShift()
    {
        return $this->belongsTo(CashierShift::class);
    }

    /** @return BelongsTo<Transaction, $this> the root order of an add-on sale (#251); null for a normal sale */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_transaction_id');
    }

    /** The order a sale belongs to: the link always points at the root, so no recursion. */
    public function orderRootId(): int
    {
        return $this->parent_transaction_id ?? $this->id;
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * bankAccount
     *
     * @return void
     */
    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** @return HasMany<Profit, $this> */
    public function profits(): HasMany
    {
        return $this->hasMany(Profit::class);
    }

    public function receivable()
    {
        return $this->hasOne(Receivable::class);
    }

    /** @return HasOne<DineOrder, $this> */
    public function dineOrder(): HasOne
    {
        return $this->hasOne(DineOrder::class);
    }

    /** @return HasMany<KitchenItem, $this> */
    public function kitchenItems(): HasMany
    {
        return $this->hasMany(KitchenItem::class);
    }

    /** The sales search: part of the invoice or of the queue number. */
    public function scopeMatchesInvoiceOrQueue($query, string $term)
    {
        return $query->where(fn ($match) => $match
            ->where('invoice', 'like', '%'.$term.'%')
            ->orWhere('queue_number', 'like', '%'.$term.'%'));
    }

    /** Statuses of an open bill the cashier may still pay: nothing paid, or a gateway attempt that failed or expired. */
    public const OPEN_BILL_PAYABLE = ['unpaid', 'failed', 'expired'];

    /** Unsettled bills a cashier can take payment for: accepted dine-in orders, or guest pay-later sales. Not a credit sale: no receivable. */
    public function scopeOpenBills($query)
    {
        return $query->where(fn ($bills) => $bills
            ->where(fn ($dine) => $dine->whereIn('payment_status', [...self::OPEN_BILL_PAYABLE, 'pending'])
                ->whereHas('dineOrder', fn ($order) => $order->whereIn('status', DineOrder::IN_PROGRESS)))
            ->orWhere(fn ($posBills) => $posBills->payLaterBills()));
    }

    /** POS pay-later sales left unpaid (a pending gateway attempt included): no receivable, no dine order, not fully returned. */
    public function scopePayLaterBills($query)
    {
        return $query->where('is_pay_later', true)
            ->whereIn('payment_status', [...self::OPEN_BILL_PAYABLE, 'pending'])
            ->doesntHave('receivable')
            ->doesntHave('dineOrder')
            ->notFullyReturned()
            // A bill-level discount can leave nothing owed while some quantity is unreturned: such a bill can't be paid.
            ->whereRaw('transactions.grand_total > coalesce((select sum(sr2.total_return_amount) from sales_returns sr2'
                ." where sr2.transaction_id = transactions.id and sr2.status = 'completed'), 0)");
    }

    /** Bayar sekarang sales: never a bill (pay later or dine-in), one with a completed return (BR-15) or a cancelled one. */
    public function scopePayNow($query)
    {
        return $query->payNowKind()
            ->whereDoesntHave('salesReturns', fn ($returns) => $returns->where('status', 'completed'));
    }

    /** The same without the return rule: a sale with money received stays collectable after a return (#647). */
    public function scopePayNowKind($query)
    {
        return $query->where('is_pay_later', false)
            ->whereNotIn('payment_method', ['pay_later', self::METHOD_OPEN_BILL])
            ->doesntHave('dineOrder')
            ->doesntHave('receivable')
            ->notRestocked();
    }

    /** Bayar sekarang sales with no money received, cancelled when their shift closes (REQ-003 AC-20). */
    public function scopeUnpaidPayNow($query)
    {
        return $query->payNow()
            ->whereIn('payment_status', ['pending', 'failed', 'expired'])
            ->whereDoesntHave('tenders', self::receivedTender());
    }

    /** Pay-later and dine-in bills, never a credit sale: a short transfer leaves them bills that owe less (#648). */
    public function scopeBillKind($query)
    {
        return $query->where(fn ($bills) => $bills->where('is_pay_later', true)->orWhereHas('dineOrder'))
            ->doesntHave('receivable')
            ->notRestocked();
    }

    /** A bill that holds money received, whatever its status. */
    public function scopeBillHoldingMoney($query)
    {
        return $query->billKind()->whereHas('tenders', self::receivedTender());
    }

    /** Bayar sekarang split sales with some money received but not all of it: they hold their shift's close (#396). */
    public function scopePartlyPaidSplit($query)
    {
        return $query->payNowKind()
            ->where('payment_method', 'split')
            ->where('payment_status', '!=', 'paid')
            ->whereHas('tenders', self::receivedTender());
    }

    /** Is this row one the partly paid split rule selects? The history page asks it for the Bayar action (#530). */
    public function isPartlyPaidSplit(): bool
    {
        return static::partlyPaidSplit()->whereKey($this->getKey())->exists();
    }

    /** The one test of "money received": the close cancels a sale without it and is held by a split with it. */
    private static function receivedTender(): Closure
    {
        return fn ($tenders) => $tenders->where('payment_status', TransactionTender::STATUS_PAID);
    }

    /** Not cancelled: see wasRestocked(). */
    public function scopeNotRestocked($query)
    {
        return $query->whereNotIn('transactions.id', StockMutation::query()
            ->where('reference_type', 'transaction_expire')
            ->select('reference_id'));
    }

    /** Some quantity is still unreturned (no completed return, or returned qty below sold qty). */
    public function scopeNotFullyReturned($query)
    {
        return $query->where(fn ($q) => $q
            ->whereDoesntHave('salesReturns', fn ($returns) => $returns->where('status', 'completed'))
            ->orWhereRaw('(select coalesce(sum(sri.qty_return), 0) from sales_return_items sri'
                .' join sales_returns sr on sr.id = sri.sales_return_id'
                ." where sr.transaction_id = transactions.id and sr.status = 'completed')"
                .' < (select coalesce(sum(td.qty), 0) from transaction_details td where td.transaction_id = transactions.id)'));
    }

    /** @return HasMany<SalesReturn, $this> */
    public function salesReturns(): HasMany
    {
        return $this->hasMany(SalesReturn::class);
    }

    /** What is still owed after partial returns: grand_total minus completed returns' total_return_amount (the sum SalesReturnController::calculateSettlement subtracts from a receivable). */
    public function remainingTotal(): int
    {
        return max(0, (int) $this->grand_total
            - (int) $this->salesReturns()->where('status', 'completed')->sum('total_return_amount'));
    }

    /** What is still owed after returns, paid tenders and the split parts already paid (paid allocations). */
    public function owedTotal(): int
    {
        return max(0, $this->unpaidAmount() - $this->paidAllocationsTotal());
    }

    /** What the split ledger has already collected on this bill. */
    public function paidAllocationsTotal(): int
    {
        return (int) $this->billPaymentAllocations()
            ->whereHas('payment', fn ($query) => $query->where('status', BillPayment::STATUS_PAID))
            ->sum('amount');
    }

    /** @return HasMany<BillPaymentAllocation, $this> */
    public function billPaymentAllocations(): HasMany
    {
        return $this->hasMany(BillPaymentAllocation::class);
    }

    /**
     * What a sale owes after the returns that handed nothing back, those completed before it was paid: a payment beyond
     * it is an overpayment (#444). The shift recap takes off the same returns.
     */
    public function owedAfterReturns(): int
    {
        return max(0, (int) $this->grand_total
            - (int) $this->salesReturns()->nothingRefunded()->sum('total_return_amount'));
    }

    /**
     * What a no-tender transfer settles: the amount the cashier recorded as received on confirm, else the inferred
     * amount (the retry's ask, then grand_total). One rule for the overpayment flag and the shift recap (#507).
     */
    public function transferSettledAmount(int $inferred): int
    {
        return (int) ($this->transfer_received_amount ?? $inferred);
    }

    /**
     * The part of overpaid_amount taken in cash (#444): what a split's excess is beyond its paid non-cash tenders. The
     * cashier hands it back in cash, and the shift recap takes it off the cash sales.
     */
    public function cashExcess(): int
    {
        // Only a split holds both: any other overpaid sale was paid without cash.
        if ($this->payment_method !== 'split' || $this->overpaid_amount < 1) {
            return 0;
        }

        return max(0, (int) $this->overpaid_amount - (int) $this->tenders()
            ->where('payment_status', TransactionTender::STATUS_PAID)
            ->where('method', '!=', TransactionTender::METHOD_CASH)
            ->sum('amount'));
    }

    /**
     * For the refund notice of the sale page, as the overpayment audit row kept it: the cash to hand back, and whether the
     * sale's shift was open when the excess was flagged. That picks the instruction, and a later close does not change it
     * (BR-6). A row without that fact gives no cash line.
     *
     * @return array{cash_excess: int, flagged_shift_open: bool}
     */
    public function cashRefundNotice(): array
    {
        $meta = $this->overpaid_amount > 0
            ? AuditLog::where('event', 'payment.overpaid_after_return')
                ->where('auditable_type', $this->getMorphClass())
                ->where('auditable_id', $this->id)
                ->latest('id')
                ->first()?->meta
            : null;

        return isset($meta['shift_open'])
            ? ['cash_excess' => $meta['cash_excess'], 'flagged_shift_open' => $meta['shift_open']]
            : ['cash_excess' => 0, 'flagged_shift_open' => false];
    }

    /**
     * What the customer is asked for this sale, after returns. A credit sale keeps its total (its receivable says what is
     * owed). An unpaid, failed or expired sale is asked what it still owes. A pending or paid one was asked the sum of
     * its tenders; without tenders, an open bill or a retried payment its total less the returns that refunded nothing,
     * and any other sale its total. CashierShiftService::calculateSummary counts by the same rule.
     */
    public function amountDue(): int
    {
        // Read without setting the relation: the model may be serialised into a page afterwards.
        $related = fn (string $name) => $this->relationLoaded($name) ? $this->getRelation($name) : $this->{$name}()->getResults();
        $total = (int) $this->grand_total;

        if ($related('receivable')) {
            return $total;
        }

        $payable = in_array($this->payment_status, self::OPEN_BILL_PAYABLE, true);

        if (! $payable) {
            $tenders = $related('tenders');

            if ($tenders->isNotEmpty()) {
                return (int) $tenders->sum('amount');
            }

            if (! $this->is_pay_later && ! $this->payment_attempt && ! $related('dineOrder')) {
                return $total;
            }
        }

        $returns = $related('salesReturns')->where('status', 'completed');

        if (! $payable) {
            $returns = $returns->where('refund_amount', 0)->where('credited_amount', 0);
        }

        return max(0, $total - (int) $returns->sum('total_return_amount'));
    }

    /** For screens and receipts: the amount to ask when returns put a sale not yet paid below its total, else null. */
    public function reducedAmountDue(): ?int
    {
        if ($this->payment_status === 'paid') {
            return null;
        }

        $due = $this->owesRestAsBill() ? $this->owedTotal() : $this->amountDue();

        if ($due >= (int) $this->grand_total) {
            return null;
        }

        // A partly paid sale with a return owes only what its paid parts leave (#647 BR-2).
        return $this->isPartlyPaidSplit() ? $this->unpaidAmount() : $due;
    }

    /**
     * A payable bill with money received asks only the rest (#648). Every other sale keeps amountDue(). Reads without
     * setting relations, like amountDue().
     */
    private function owesRestAsBill(): bool
    {
        $related = fn (string $name) => $this->relationLoaded($name) ? $this->getRelation($name) : $this->{$name}()->getResults();

        return in_array($this->payment_status, self::OPEN_BILL_PAYABLE, true)
            && $related('tenders')->contains('payment_status', TransactionTender::STATUS_PAID)
            && ($this->is_pay_later || $related('dineOrder'))
            && ! $related('receivable');
    }

    /**
     * The history page's amounts: owed_total is what the "Bayar" dialog of an open bill asks, amount_due what is shown
     * when returns lowered the amount. Eager load them with withScreenAmounts() for a list.
     *
     * @return array{owed_total: int, amount_due: ?int}
     */
    public function screenAmounts(): array
    {
        $returned = (int) $this->getRelationValue('salesReturns')->where('status', 'completed')->sum('total_return_amount');
        $owed = $this->owesRestAsBill() ? $this->owedTotal() : max(0, (int) $this->grand_total - $returned);

        return ['owed_total' => $owed, 'amount_due' => $this->reducedAmountDue()];
    }

    /** The relations screenAmounts() reads beyond receivable and dineOrder, for a list of sales, and the abandoned-claim flag. */
    public function scopeWithScreenAmounts($query)
    {
        return $query->with('salesReturns', 'tenders')->withAbandonedClaim();
    }

    /**
     * 1 or null per row: a pending gateway tender with no reference after the claim went stale (the POS "Belum Lunas"
     * list offers Bayar for it, and History shows the same). One definition of "abandoned", shared by both lists.
     */
    public function scopeWithAbandonedClaim($query)
    {
        return $query->addSelect(['abandoned_claim' => TransactionTender::query()->abandonedClaim()->selectRaw('1')
            ->whereColumn('transaction_tenders.transaction_id', 'transactions.id')->limit(1)]);
    }

    public function tenders()
    {
        return $this->hasMany(TransactionTender::class);
    }

    /** What a bill still has to collect: the remaining total less the parts already paid. */
    public function unpaidAmount(): int
    {
        return max(0, $this->remainingTotal()
            - (int) $this->tenders()->where('payment_status', TransactionTender::STATUS_PAID)->sum('amount'));
    }

    /**
     * Does a cashier's tender hold the bill, so a late online payment must not be booked on top of it?
     * A pending or paid tender does (the cashier is collecting, or money was taken); a failed or expired one never held
     * money and does not (business answer on #327). The one place this rule lives.
     */
    public function hasBlockingTenders(): bool
    {
        return $this->tenders()->whereIn('payment_status', [TransactionTender::STATUS_PENDING, TransactionTender::STATUS_PAID])->exists();
    }

    /**
     * The expiry command or a shift close returned the stock of this sale: it is cancelled for good.
     *
     * @param  bool  $locking  inside a transaction that already read something: a locking read sees what was committed since
     */
    public function wasRestocked(bool $locking = false): bool
    {
        $marker = StockMutation::where('reference_type', 'transaction_expire')->where('reference_id', $this->id);

        return $locking ? $marker->lockForUpdate()->first() !== null : $marker->exists();
    }

    /**
     * Store a gateway charge's outcome only while its attempt is still the bill's current one and still pending: a
     * newer claim or a webhook that already settled the bill wins. One guarded UPDATE, so no lock is needed.
     *
     * @param  array<string, mixed>  $values
     * @return int affected rows: 0 means the attempt is no longer current and nothing was written
     */
    public static function storeChargeResult(int $id, int $attempt, array $values): int
    {
        return self::whereKey($id)
            ->where('payment_attempt', $attempt)
            ->where('payment_status', 'pending')
            ->update($values);
    }

    /**
     * The guest's online charge is in flight: pending, charged at least once, and no tender rows. A guest charge
     * never writes tenders; a cashier's own charge or transfer always does (whatever its attempt number, since a
     * cashier's gateway charge after a guest attempt also carries one).
     */
    public function isAwaitingGuestPayment(bool $locking = false): bool
    {
        if ($this->payment_status !== 'pending' || $this->payment_attempt < 1) {
            return false;
        }

        // A write path that has not taken its last lock reads the tenders with a lock (#638).
        if ($locking) {
            return $this->tenders()->sharedLock()->value('id') === null;
        }

        // The POS list selects a tenders_exists column (1 or null), so a list of bills costs no query per row.
        $hasTenders = array_key_exists('tenders_exists', $this->attributes)
            ? (bool) $this->attributes['tenders_exists']
            : $this->tenders()->exists();

        return ! $hasTenders;
    }

    public function usedCustomerVoucher()
    {
        return $this->hasOne(CustomerVoucher::class, 'used_transaction_id');
    }

    public function campaignLogs()
    {
        return $this->hasMany(CustomerCampaignLog::class);
    }

    public function discountApprover()
    {
        return $this->belongsTo(User::class, 'discount_approved_by');
    }

    public function discountApprovalLogs()
    {
        return $this->hasMany(DiscountApprovalLog::class);
    }

    public function needsDiscountApproval(): bool
    {
        $threshold = (int) Setting::get('discount_approval_threshold', 0);
        $percentThreshold = (int) Setting::get('discount_approval_percent_threshold', 0);

        if ($threshold > 0 && $this->discount >= $threshold) {
            return true;
        }
        if ($percentThreshold > 0 && $this->grand_total > 0) {
            $percent = ($this->discount / $this->grand_total) * 100;
            if ($percent >= $percentThreshold) {
                return true;
            }
        }

        return false;
    }

    /**
     * "PB1 10%" on a PB1 sale. Null on a PPN one, whose wording each document keeps (a null kind, from before
     * the bill rules, reads as PPN).
     */
    public function pb1Label(): ?string
    {
        return $this->tax_kind === 'pb1' ? __('pdf/labels.receipt.pb1_rate', ['rate' => (float) $this->tax_rate]) : null;
    }
}
