<?php

namespace App\Models;

use Carbon\CarbonImmutable;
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
 * @property string|null $cancel_reason
 */
class FixedCost extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const STATUS_CANCELLED = 'cancelled';

    /** Stored as the cancel reason of a replaced row, so each reader sees it in their own language. */
    public const REASON_REPLACED = 'messages.fixed_costs.replaced';

    protected $fillable = ['outlet_id', 'name', 'monthly_amount', 'start_month', 'end_month', 'status', 'created_by'];

    protected function casts(): array
    {
        return [
            'outlet_id' => 'integer', 'monthly_amount' => 'integer', 'start_month' => 'date:Y-m-d', 'end_month' => 'date:Y-m-d',
            'cancelled_at' => 'datetime',
        ];
    }

    /** A typed reason as it is; the replacement marker in the reader's language. */
    public function shownCancelReason(): ?string
    {
        return $this->cancel_reason === self::REASON_REPLACED ? __(self::REASON_REPLACED) : $this->cancel_reason;
    }

    /** The status the list shows: an active cost whose end month is past has ended. `$month` is Y-m-d. */
    public function shownStatus(string $month): string
    {
        $past = $this->end_month !== null && $this->end_month->toDateString() < $month;

        return $this->status === self::STATUS_ACTIVE && $past ? self::STATUS_ENDED : $this->status;
    }

    /** Shown as Aktif: the only cost `Ubah nominal` and `Akhiri` accept. `$month` is the running month, Y-m-d. */
    public function isOpen(string $month): bool
    {
        return $this->shownStatus($month) === self::STATUS_ACTIVE;
    }

    /** `Akhiri` only brings an end month earlier (AC-14), so there must be a month left to move it to. */
    public function canEnd(string $month): bool
    {
        return $this->isOpen($month)
            && ($this->end_month === null || $this->end_month->toDateString() > max($month, $this->start_month->toDateString()));
    }

    /** `Batalkan` undoes a mistake: only a cost that started last month or later (AC-15). */
    public function canCancel(string $month): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->startsSinceLastMonth($month);
    }

    public function startsSinceLastMonth(string $month): bool
    {
        return $this->start_month->toDateString() >= CarbonImmutable::parse($month)->subMonth()->toDateString();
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
