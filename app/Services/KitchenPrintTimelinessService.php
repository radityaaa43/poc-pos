<?php

namespace App\Services;

use App\Models\KitchenItem;
use App\Models\KitchenStation;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Read-only report (#579): how many kitchen tickets printed within 10 seconds of the item reaching the kitchen.
 * Same ticket, day and grace definitions as KitchenUnprintedReportService (#555), so the printed and never-printed
 * halves always add up: a ticket either has a print row or it waits in that list.
 */
class KitchenPrintTimelinessService
{
    // REQ-004 "paling lambat 10 detik": exactly 10 s is on time.
    public const WITHIN_SECONDS = 10;

    public const TARGET_PERCENT = 95;

    /**
     * @param  array<int, int>  $warehouseIds
     * @param  array<int, array{date: string, count: int}>  $neverPrintedDays  #555's day counts
     * @return array{tickets: int, printed: int, on_time: int, never: int, percent: float|null, below_target: bool, target: int, seconds: int, days: array<int, array<string, mixed>>}
     */
    public function build(array $warehouseIds, CarbonInterface $from, CarbonInterface $to, array $neverPrintedDays): array
    {
        // shortcut: one outlet-period is loaded in memory like KitchenUnprintedReportService; chunk beyond ~50k items.
        $items = KitchenItem::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('status', '!=', KitchenItem::STATUS_CANCELLED)
            ->whereRaw('COALESCE(accepted_at, created_at) between ? and ?', [$from, $to])
            ->whereHas('ticketPrints')
            ->withMin('ticketPrints', 'printed_at')
            ->get(['id', 'transaction_id', 'kitchen_station_id', 'accepted_at', 'created_at']);

        // A null station is the default one (Dapur) by name, without defaultId(), which writes.
        $defaultId = KitchenStation::where('is_default', true)->value('id');
        $stationOf = fn ($item) => $item->kitchen_station_id ?? $defaultId;
        $dueOf = fn ($item) => $item->accepted_at ?? $item->created_at;

        $timezone = config('app.timezone');
        $groups = $items->groupBy(fn ($item) => $item->transaction_id.'-'.($stationOf($item) ?? 0))->map(function (Collection $group) use ($dueOf, $timezone) {
            $due = $group->map($dueOf)->sortBy(fn (CarbonInterface $at) => $at->getTimestamp())->first();
            $printed = $group->map(fn ($item) => Carbon::parse($item->getAttribute('ticket_prints_min_printed_at'), $timezone))
                ->sortBy(fn (CarbonInterface $at) => $at->getTimestamp())
                ->first();

            return [
                'date' => $due->copy()->setTimezone($timezone)->toDateString(),
                'on_time' => $printed->getTimestamp() - $due->getTimestamp() <= self::WITHIN_SECONDS,
            ];
        });

        $neverByDay = collect($neverPrintedDays)->pluck('count', 'date');
        $days = $groups->groupBy('date')
            ->map(fn (Collection $day, string $date) => $this->row(
                $date,
                $day->count(),
                $day->filter(fn (array $ticket) => $ticket['on_time'])->count(),
                (int) ($neverByDay[$date] ?? 0),
            ))
            // Days with only never-printed tickets still count.
            ->union($neverByDay->map(fn ($count, $date) => $this->row((string) $date, 0, 0, (int) $count))->all())
            ->sortKeys()
            ->values();

        $printed = (int) $days->sum('printed');
        $onTime = (int) $days->sum('on_time');
        $never = (int) $days->sum('never');
        $tickets = $printed + $never;

        return [
            ...$this->summary($onTime, $tickets),
            'printed' => $printed,
            'on_time' => $onTime,
            'never' => $never,
            'target' => self::TARGET_PERCENT,
            'seconds' => self::WITHIN_SECONDS,
            'days' => $days->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function row(string $date, int $printed, int $onTime, int $never): array
    {
        $tickets = $printed + $never;

        return [
            'date' => $date,
            'printed' => $printed,
            'on_time' => $onTime,
            'never' => $never,
            ...$this->summary($onTime, $tickets),
        ];
    }

    /**
     * The share floored to one decimal, so 94.96 shows 94.9 and is marked: a figure at the target is truly at it.
     *
     * @return array{tickets: int, percent: float|null, below_target: bool}
     */
    private function summary(int $onTime, int $tickets): array
    {
        return [
            'tickets' => $tickets,
            'percent' => $tickets > 0 ? intdiv($onTime * 1000, $tickets) / 10 : null,
            'below_target' => $tickets > 0 && $onTime * 100 < self::TARGET_PERCENT * $tickets,
        ];
    }
}
