<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One effective period of an outlet's monthly fixed cost (REQ-013). `start_month` and `end_month` stay plain Y-m-d
 * strings, the 1st of a month: a date cast would write a time part, and the report compares them as dates.
 */
class FixedCost extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = ['outlet_id', 'name', 'monthly_amount', 'start_month', 'end_month', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['outlet_id' => 'integer', 'monthly_amount' => 'integer', 'cancelled_at' => 'datetime'];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /** The rows a report reads: a cancelled one was never a cost. */
    public function scopeCounted(Builder $query): void
    {
        $query->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_ENDED]);
    }
}
