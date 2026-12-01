<?php

namespace App\Models;

use App\Services\TransactionTenderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One ledger payment for a split part, counted in the shift that took it. */
class BillPayment extends Model
{
    public const STATUS_PAID = 'paid';

    public const STATUS_PENDING = 'pending';

    public const STATUS_FAILED = 'failed';

    /** A pending gateway charge older than this is stale (the 15-minute gateway expiry plus 5 minutes of grace). */
    public const GATEWAY_STALE_MINUTES = 20;

    public const FAILURE_EXPIRED = 'expired';

    public const FAILURE_GATEWAY_ERROR = 'gateway_error';

    public const FAILURE_CANCELLED = 'cancelled';

    protected $fillable = [
        'outlet_id',
        'cashier_shift_id',
        'cashier_id',
        'amount',
        'method',
        'status',
        'failure_reason',
        'cash_received',
        'change',
        'rounding',
        'bank_account_id',
        'bill_split_part_id',
        'payment_reference',
        'payment_url',
        'qr_string',
        'attempt',
        'paid_at',
        'refund_flagged_at',
        'paid_after_close_at',
        'confirmed_at',
        'confirmed_by',
    ];

    protected function casts(): array
    {
        return [
            'outlet_id' => 'integer',
            'cashier_shift_id' => 'integer',
            'cashier_id' => 'integer',
            'amount' => 'integer',
            'cash_received' => 'integer',
            'change' => 'integer',
            'rounding' => 'integer',
            'bank_account_id' => 'integer',
            'bill_split_part_id' => 'integer',
            'attempt' => 'integer',
            'paid_at' => 'datetime',
            'refund_flagged_at' => 'datetime',
            'paid_after_close_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'confirmed_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Outlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /** @return BelongsTo<CashierShift, $this> */
    public function cashierShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class);
    }

    /** @return BelongsTo<User, $this> */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /** @return HasMany<BillPaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(BillPaymentAllocation::class);
    }

    /** @return BelongsTo<BillSplitPart, $this> */
    public function part(): BelongsTo
    {
        return $this->belongsTo(BillSplitPart::class, 'bill_split_part_id');
    }

    /**
     * Which of these bills a pending ledger payment holds (#663): a pay-together transfer writes its allocations at once
     * and leaves the bills unpaid until it is confirmed. `$locking` for a refusal inside a transaction: two locking
     * reads, as an EXISTS subquery would read the older REPEATABLE READ view.
     *
     * @param  array<int, int>  $transactionIds
     * @return array<int, int>
     */
    public static function heldBillIds(array $transactionIds, bool $locking = false): array
    {
        $allocations = BillPaymentAllocation::whereIn('transaction_id', $transactionIds)
            ->when($locking, fn ($query) => $query->sharedLock())
            ->get(['transaction_id', 'bill_payment_id']);

        if ($allocations->isEmpty()) {
            return [];
        }

        $pending = self::query()
            ->whereIn('id', $allocations->pluck('bill_payment_id')->unique()->all())
            ->where('status', self::STATUS_PENDING)
            ->when($locking, fn ($query) => $query->sharedLock())
            ->pluck('id')
            ->all();

        return $allocations->whereIn('bill_payment_id', $pending)->pluck('transaction_id')->unique()->values()->all();
    }

    /** The gateway order id for this charge attempt: `BP{id}`, one per row so a stale attempt cannot share it. */
    public function orderId(): string
    {
        return 'BP'.$this->id;
    }

    /** The row a gateway notification names by `BP{digits}`, or null when the id is not ours. */
    public static function forProviderOrder(string $orderId): ?self
    {
        return preg_match('/^BP(\d+)$/', $orderId, $m) ? self::find((int) $m[1]) : null;
    }

    /** A pending gateway charge still inside the window; a stale one is failed on the next claim and not live. A pending bank transfer is live at any age (only a confirm or cancel ends it). */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING)->where(function (Builder $q) {
            $q->where(function (Builder $w) {
                $w->whereIn('method', TransactionTenderService::GATEWAY_METHODS)
                    ->where('created_at', '>', now()->subMinutes(self::GATEWAY_STALE_MINUTES));
            })->orWhere('method', TransactionTender::METHOD_BANK_TRANSFER);
        });
    }

    /** Fail the stale gateway charges of these parts, so an abandoned QR does not hold them forever (TC-3). */
    public static function failStale(array $partIds): void
    {
        self::whereIn('bill_split_part_id', $partIds)
            ->whereIn('method', TransactionTenderService::GATEWAY_METHODS)
            ->where('status', self::STATUS_PENDING)
            ->where('created_at', '<=', now()->subMinutes(self::GATEWAY_STALE_MINUTES))
            ->update(['status' => self::STATUS_FAILED, 'failure_reason' => self::FAILURE_EXPIRED]);
    }

    /** What the cashier reads when this live row holds its part (AC-12). */
    public function waitingMessage(): string
    {
        return $this->method === TransactionTender::METHOD_BANK_TRANSFER
            ? 'Bagian ini sedang menunggu konfirmasi transfer.'
            : 'Bagian ini sedang menunggu pembayaran gateway.';
    }

    /** Store a charge result only while the row is still pending (a webhook or a newer claim may have moved it). */
    public static function storeChargeResult(int $id, array $values): int
    {
        return self::whereKey($id)->where('status', self::STATUS_PENDING)->update($values);
    }
}
