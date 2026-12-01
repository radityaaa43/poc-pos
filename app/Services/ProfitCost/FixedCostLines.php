<?php

namespace App\Services\ProfitCost;

use App\Models\FixedCost;
use Carbon\CarbonImmutable;

/**
 * Biaya tetap (REQ-013): each monthly cost spread over the days of its month. For an amount A in a month of `dim`
 * days, the first k days cost C(k) = A x k / dim rounded half up, and days d1..d2 cost C(d2) - C(d1 - 1). So a full
 * month is exactly A and two adjacent periods always add up to their union. Business dates are WIB.
 */
final class FixedCostLines implements ProfitCostLine
{
    private const TIMEZONE = 'Asia/Jakarta';

    public function key(): string
    {
        return 'fixed_cost';
    }

    public function amount(ProfitCostScope $scope): ?int
    {
        if (! $scope->wholeOutlet) {
            return null;
        }

        $start = $this->date($scope->start);
        // An open end is today's date in WIB, read as a plain day like the filters.
        $end = $this->date($scope->end ?? CarbonImmutable::now(self::TIMEZONE)->toDateString());

        // A period that cannot be read, or that ends before it starts, holds nothing.
        if (($scope->start !== null && ! $start) || ! $end || ($start && $start->gt($end))) {
            return 0;
        }

        return (int) FixedCost::query()
            ->counted()
            ->whereIn('outlet_id', $scope->outletIds)
            // Up to the day's last second: SQLite may hold a month with a time part, which sorts after the plain day.
            // Not "before the next day": after 9999-12-31 comes '10000-01-01', which sorts first as text.
            ->where('start_month', '<=', $end->toDateString().' 23:59:59')
            ->when($start, fn ($query) => $query->where(fn ($open) => $open
                ->whereNull('end_month')
                ->orWhere('end_month', '>=', $start->startOfMonth()->toDateString())))
            ->get(['monthly_amount', 'start_month', 'end_month'])
            ->sum(fn (FixedCost $cost) => $this->share($cost, $start, $end));
    }

    /** One row's cost between the two days, both included; an open start is the row's own first day. */
    private function share(FixedCost $cost, ?CarbonImmutable $start, CarbonImmutable $end): int
    {
        $from = $this->date($cost->start_month->toDateString());
        $until = $cost->end_month ? $this->date($cost->end_month->toDateString())->endOfMonth()->startOfDay() : null;

        $from = $start && $start->gt($from) ? $start : $from;
        $to = $until && $until->lt($end) ? $until : $end;

        if ($from->gt($to)) {
            return 0;
        }

        $amount = $cost->monthly_amount;
        // Whole months between the first and the last; no loop, so a far end date costs nothing.
        $months = ($to->year - $from->year) * 12 + $to->month - $from->month;
        $first = $this->firstDays($amount, $from->day - 1, $from->daysInMonth);

        if ($months === 0) {
            return $this->firstDays($amount, $to->day, $to->daysInMonth) - $first;
        }

        return ($amount - $first) + ($months - 1) * $amount + $this->firstDays($amount, $to->day, $to->daysInMonth);
    }

    /** A x days / daysInMonth, rounded half up, in whole rupiah. */
    private function firstDays(int $amount, int $days, int $daysInMonth): int
    {
        return intdiv(2 * $amount * $days + $daysInMonth, 2 * $daysInMonth);
    }

    /** A calendar day from a Y-m-d string; null for anything else. */
    private function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::create((int) $parts[1], (int) $parts[2], (int) $parts[3], 0, 0, 0, 'UTC');
    }
}
