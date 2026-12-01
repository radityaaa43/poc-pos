<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillSplitPart extends Model
{
    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'bill_split_id',
        'position',
        'amount',
        'status',
        'bill_payment_id',
    ];

    protected function casts(): array
    {
        return [
            'bill_split_id' => 'integer',
            'position' => 'integer',
            'amount' => 'integer',
            'bill_payment_id' => 'integer',
        ];
    }

    /** @return BelongsTo<BillSplit, $this> */
    public function billSplit(): BelongsTo
    {
        return $this->belongsTo(BillSplit::class);
    }

    /** @return BelongsTo<BillPayment, $this> */
    public function billPayment(): BelongsTo
    {
        return $this->belongsTo(BillPayment::class);
    }

    /** @return HasMany<BillPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(BillPayment::class, 'bill_split_part_id');
    }

    /** @return HasMany<BillSplitPartItem, $this> */
    public function partItems(): HasMany
    {
        return $this->hasMany(BillSplitPartItem::class);
    }
}
