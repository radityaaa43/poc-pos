<?php

namespace App\Services;

use App\Models\AttendanceEntry;
use App\Models\Outlet;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Staff clock-in and clock-out (REQ-015). Lock order for the whole feature: the user's `users` row first, then the
 * entry row. It never reads or writes cashier shifts or the audit log (BR-6).
 */
class AttendanceService
{
    /** Shown times are WIB whatever the app timezone is (BR-3). */
    public static function wibTime(CarbonInterface $time): string
    {
        return $time->copy()->setTimezone('Asia/Jakarta')->format('H:i');
    }

    public static function duration(int $minutes): string
    {
        return __('messages.attendance.duration', ['h' => intdiv($minutes, 60), 'm' => $minutes % 60]);
    }

    /** @return AttendanceEntry|string the new entry, or the refusal text to flash */
    public function clockIn(User $user, Outlet $outlet): AttendanceEntry|string
    {
        return DB::transaction(function () use ($user, $outlet) {
            // One row per person serialises two devices: the second request waits here, then sees the first entry.
            User::whereKey($user->id)->lockForUpdate()->first();

            $open = AttendanceEntry::where('user_id', $user->id)->open()
                ->with('outlet:id,name')->latest('clock_in_at')->first();

            if ($open) {
                return __('messages.attendance.already_in', [
                    'outlet' => $open->outlet->name,
                    'time' => self::wibTime($open->clock_in_at),
                ]);
            }

            return AttendanceEntry::create([
                'outlet_id' => $outlet->id,
                'user_id' => $user->id,
                'user_name' => $user->name,
                'clock_in_at' => now(),
                'source' => 'clock',
            ]);
        });
    }

    /** @return AttendanceEntry|string the closed entry, or the refusal text to flash */
    public function clockOut(User $user): AttendanceEntry|string
    {
        return DB::transaction(function () use ($user) {
            User::whereKey($user->id)->lockForUpdate()->first();

            $open = AttendanceEntry::where('user_id', $user->id)->open()->latest('clock_in_at')->lockForUpdate()->first();

            if (! $open) {
                return __('messages.attendance.not_in');
            }

            // The outlet is not checked: the entry keeps the outlet it started at (AC-02).
            $open->update(['clock_out_at' => now()]);

            return $open;
        });
    }

    /** The user's open entry for the top bar, or null. */
    public function openEntry(User $user): ?AttendanceEntry
    {
        return AttendanceEntry::where('user_id', $user->id)->open()
            ->with('outlet:id,name')->latest('clock_in_at')->first();
    }
}
