<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One ledger payment for a split part, counted in the shift that took it. */
class BillPayment extends Model
{
    public const STATUS_PAID = 'paid';

    public const STATUS_PENDING = 'pending';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'outlet_id',
        'cashier_shift_id',
        'cashier_id',
        'amount',
        'method',
        'status',
        'cash_received',
        'change',
        'rounding',
        'bank_account_id',
        'payment_reference',
        'payment_url',
        'qr_string',
        'attempt',
        'paid_at',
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
            'attempt' => 'integer',
            'paid_at' => 'datetime',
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
}
