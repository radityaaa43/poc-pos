<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One daily operating expense of an outlet (REQ-013).
 *
 * @property Carbon $expense_date
 * @property Carbon|null $voided_on
 */
class OperatingExpense extends Model
{
    public const STATUS_RECORDED = 'recorded';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [self::STATUS_RECORDED, self::STATUS_VOIDED];

    /** A fixed list (REQ-013 decision 3); the page translates each code. */
    public const CATEGORIES = ['utilities', 'fuel', 'cleaning', 'maintenance', 'transport', 'supplies', 'marketing', 'other'];

    public const MAX_AMOUNT = 1_000_000_000;

    protected $fillable = [
        'outlet_id',
        'category',
        'expense_date',
        'amount',
        'note',
        'status',
        'client_key',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'outlet_id' => 'integer',
            'amount' => 'integer',
            // The format keeps the JSON a plain day: a bare date cast serialises a timestamp the browser would shift.
            'expense_date' => 'date:Y-m-d',
            'voided_on' => 'date:Y-m-d',
            'voided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Outlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }
}
