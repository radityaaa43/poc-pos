<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One effective period of an outlet's monthly fixed cost (REQ-013). `start_month` and `end_month` are the 1st of a
 * month. A string is stored as given; SQLite stores a Carbon with a time part, so a query on them must allow it.
 *
 * @property Carbon $start_month
 * @property Carbon|null $end_month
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
        return [
            'outlet_id' => 'integer', 'monthly_amount' => 'integer', 'start_month' => 'date:Y-m-d', 'end_month' => 'date:Y-m-d',
            'cancelled_at' => 'datetime',
        ];
    }

    /** The status the list shows: an active cost whose end month is past has ended. `$month` is Y-m-d. */
    public function shownStatus(string $month): string
    {
        $past = $this->end_month !== null && $this->end_month->toDateString() < $month;

        return $this->status === self::STATUS_ACTIVE && $past ? self::STATUS_ENDED : $this->status;
    }

    /** The rows `shownStatus` gives this status. */
    public function scopeShownAs(Builder $query, string $status, string $month): Builder
    {
        $runOut = fn (Builder $row) => $row->where('status', self::STATUS_ACTIVE)->where('end_month', '<', $month);

        return match ($status) {
            self::STATUS_ACTIVE => $query->where('status', $status)
                ->where(fn (Builder $row) => $row->whereNull('end_month')->orWhere('end_month', '>=', $month)),
            self::STATUS_ENDED => $query->where(fn (Builder $any) => $any->where('status', $status)->orWhere($runOut)),
            default => $query->where('status', $status),
        };
    }

    /** @return BelongsTo<Outlet, $this> */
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
