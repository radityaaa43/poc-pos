<?php

namespace App\Services;

use App\Models\AttendanceEntry;
use App\Models\AttendanceRoster;
use App\Models\Outlet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The monthly attendance summary of one outlet (REQ-015 AC-22 to AC-26). Read-only. Every date and month bound is
 * built in `Asia/Jakarta`, never in the app time zone; an entry belongs to the WIB date it clocked in on.
 */
class AttendanceSummaryService
{
    /** An entry later than this after the schedule's start is late (REQ-015 decision 5); the minutes run from the start. */
    public const GRACE_SECONDS = 5 * 60;

    /**
     * One row per staff member with a (not voided) entry or a schedule in the month, sorted by name, and the totals.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function month(Outlet $outlet, CarbonImmutable $first): array
    {
        $zone = AttendanceRosterService::TIMEZONE;
        $today = AttendanceRosterService::today();

        $entries = AttendanceEntry::where('outlet_id', $outlet->id)
            ->whereNull('voided_at')
            ->where('clock_in_at', '>=', $first->setTimezone(config('app.timezone')))
            ->where('clock_in_at', '<', $first->addMonth()->setTimezone(config('app.timezone')))
            ->get()
            ->groupBy('user_id');
        $shifts = AttendanceRoster::where('outlet_id', $outlet->id)
            ->whereBetween('work_date', [$first->toDateString(), $first->endOfMonth()->toDateString()])
            ->get()
            ->groupBy('user_id');

        $ids = $entries->keys()->merge($shifts->keys())->unique();
        // A deleted user no longer resolves: their row keeps the name stored on their records (AC-25).
        $live = User::whereIn('id', $ids)->pluck('name', 'id');

        $rows = $ids->map(function (int $id) use ($entries, $shifts, $live, $zone, $today) {
            $mine = $entries->get($id, collect());
            $done = $mine->filter(fn (AttendanceEntry $entry) => $entry->status() === 'done');
            $byDate = $mine->groupBy(fn (AttendanceEntry $entry) => $entry->clock_in_at->copy()->setTimezone($zone)->toDateString());

            $late = $absent = $lateMinutes = 0;
            foreach ($shifts->get($id, collect()) as $shift) {
                $date = substr($shift->work_date, 0, 10);
                $day = $byDate->get($date);
                if (! $day) {
                    $absent += $date < $today ? 1 : 0;

                    continue;
                }
                $start = CarbonImmutable::createFromFormat('Y-m-d H:i:s', "{$date} {$shift->starts_at}", $zone);
                $behind = $day->sortBy('clock_in_at')->first()->clock_in_at->getTimestamp() - $start->getTimestamp();
                if ($behind > self::GRACE_SECONDS) {
                    $late++;
                    $lateMinutes += intdiv($behind, 60);
                }
            }

            return [
                'user_id' => $id,
                'name' => $live[$id] ?? $mine->sortByDesc('clock_in_at')->concat($shifts->get($id, collect()))->first()->user_name,
                'deleted' => ! isset($live[$id]),
                'days' => $done->map(fn (AttendanceEntry $entry) => $entry->clock_in_at->copy()->setTimezone($zone)->toDateString())->unique()->count(),
                'minutes' => (int) $done->sum(fn (AttendanceEntry $entry) => $entry->minutes()),
                'late_count' => $late,
                'late_minutes' => $lateMinutes,
                'absent' => $absent,
                'missed' => $mine->filter(fn (AttendanceEntry $entry) => $entry->status() === 'missed')->count(),
            ];
        })->sortBy(fn (array $row) => mb_strtolower($row['name']))->values();

        return ['rows' => $rows->all(), 'totals' => $this->totals($rows)];
    }

    /** @return array<string, int> */
    public function totals(Collection $rows): array
    {
        return collect(['days', 'minutes', 'late_count', 'late_minutes', 'absent', 'missed'])
            ->mapWithKeys(fn (string $key) => [$key => (int) $rows->sum($key)])
            ->all();
    }
}
