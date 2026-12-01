<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\ReadyScreenMinute;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;

/**
 * REQ-012 "Layar terhubung": of the minutes in the last seven days with an open cashier shift at the outlet,
 * the share in which an order-ready screen was connected.
 */
class ReadyScreenUptimeService
{
    /**
     * @return array{percent: ?int}|null null: the outlet never had a screen; a null percent: no opening minute yet
     */
    public function forOutlet(Outlet $outlet): ?array
    {
        // Revoked screens count: the outlet had a screen from then on.
        $firstScreen = $outlet->screens()->min('created_at');

        if ($firstScreen === null) {
            return null;
        }

        // shortcut: "release" = the first minute any outlet recorded, so an outlet whose screens were already up
        // before then starts there too. Fine for one deploy.
        $firstRecorded = ReadyScreenMinute::query()->min('minute');

        if ($firstRecorded === null) {
            return ['percent' => null];
        }

        $end = CarbonImmutable::now()->startOfMinute();
        $start = max(
            $end->subDays(7),
            CarbonImmutable::parse($firstScreen)->startOfMinute(),
            CarbonImmutable::parse($firstRecorded),
        );

        $shifts = CashierShift::query()
            ->whereIn('warehouse_id', Warehouse::where('outlet_id', $outlet->id)->select('id'))
            ->where('opened_at', '<', $end->addMinute())
            ->where(fn ($query) => $query->whereNull('closed_at')->orWhere('closed_at', '>=', $start))
            ->get(['opened_at', 'closed_at']);

        // A set keyed by minute number, so overlapping shifts count a minute once (at most 10,081 keys).
        $open = [];

        foreach ($shifts as $shift) {
            $last = min($this->minute($end), $this->minute($shift->closed_at ?? $end));

            for ($minute = max($this->minute($start), $this->minute($shift->opened_at)); $minute <= $last; $minute++) {
                $open[$minute] = true;
            }
        }

        if ($open === []) {
            return ['percent' => null];
        }

        $connected = ReadyScreenMinute::query()
            ->where('outlet_id', $outlet->id)
            ->whereBetween('minute', [$start, $end])
            ->pluck('minute')
            ->filter(fn ($minute) => isset($open[$this->minute($minute)]))
            ->count();

        return ['percent' => (int) round(100 * $connected / count($open))];
    }

    private function minute(\DateTimeInterface $time): int
    {
        return intdiv($time->getTimestamp(), 60);
    }
}
