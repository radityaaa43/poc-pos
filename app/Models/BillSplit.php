<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillSplit extends Model
{
    public const TYPE_EQUAL = 'equal';

    public const TYPE_ITEM = 'item';

    public const STATUS_OPEN = 'open';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'outlet_id',
        'dine_table_id',
        'type',
        'parts_count',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'outlet_id' => 'integer',
            'dine_table_id' => 'integer',
            'parts_count' => 'integer',
            'created_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Outlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /** @return BelongsTo<DiningTable, $this> */
    public function dineTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dine_table_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<BillSplitTransaction, $this> */
    public function billSplitTransactions(): HasMany
    {
        return $this->hasMany(BillSplitTransaction::class);
    }

    /** @return HasMany<BillSplitPart, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(BillSplitPart::class);
    }

    /** The open split that contains this bill, or null. A bill is in at most one open split (A2: found through the bill, so a moved bill is still seen). */
    public static function openFor(int $transactionId, bool $locking = false): ?self
    {
        if (! $locking) {
            return static::query()
                ->where('status', self::STATUS_OPEN)
                ->whereHas('billSplitTransactions', fn (Builder $split) => $split->where('transaction_id', $transactionId))
                ->first();
        }

        // A locking read on the pivot too: a FOR UPDATE does not lock (or freshly read) the rows of an EXISTS subquery,
        // so the pivot would still come from the REPEATABLE READ view fixed before the caller's sale lock.
        $splitIds = BillSplitTransaction::where('transaction_id', $transactionId)->sharedLock()->pluck('bill_split_id');

        return static::query()->whereIn('id', $splitIds)->where('status', self::STATUS_OPEN)->lockForUpdate()->first();
    }
}
