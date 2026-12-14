<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One staff clock-in at one outlet (REQ-015). AttendanceService alone writes it. The status is computed on read, never
 * stored, so no job is needed to turn a forgotten clock-out into "missed".
 *
 * @property Carbon $clock_in_at
 * @property Carbon|null $clock_out_at
 * @property Carbon|null $corrected_at
 * @property Carbon|null $voided_at
 */
class AttendanceEntry extends Model
{
    /** An entry open this long without a clock-out is a missed clock-out (REQ-015 AC-04). */
    public const MISSED_AFTER_HOURS = 16;

    protected $fillable = [
        'outlet_id', 'user_id', 'user_name', 'clock_in_at', 'clock_out_at', 'source',
        'corrected_at', 'corrected_by', 'reason', 'voided_at', 'voided_by',
    ];

    protected function casts(): array
    {
        return [
            'clock_in_at' => 'datetime',
            'clock_out_at' => 'datetime',
            'corrected_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Outlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /** voided | done | missed | open: the same rule order everywhere (bar, list, summary). */
    public function status(): string
    {
        return match (true) {
            $this->voided_at !== null => 'voided',
            $this->clock_out_at !== null => 'done',
            $this->clock_in_at->lte(now()->subHours(self::MISSED_AFTER_HOURS)) => 'missed',
            default => 'open',
        };
    }

    /** The entries that still block a new clock-in: not closed, not voided, not yet missed. */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('clock_out_at')
            ->whereNull('voided_at')
            ->where('clock_in_at', '>', now()->subHours(self::MISSED_AFTER_HOURS));
    }

    /** Whole minutes worked: only a finished entry counts hours (REQ-015 AC-04). */
    public function minutes(): ?int
    {
        return $this->status() === 'done' ? (int) $this->clock_in_at->diffInMinutes($this->clock_out_at) : null;
    }
}
