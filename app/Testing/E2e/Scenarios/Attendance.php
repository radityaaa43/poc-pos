<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\AttendanceEntry;
use App\Models\Outlet;
use App\Models\User;
use App\Services\AttendanceService;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Staff clock-in and clock-out (e2e folder 102): an own outlet pair and user per run, so no other spec changes the entries. */
class Attendance
{
    /**
     * @return array<string, \Closure(array<string, string>): mixed>
     */
    public static function registry(): array
    {
        return [
            // Two outlets and a staff user holding attendance-clock (and dashboard-access, to open the dashboard), with A as the default outlet.
            // --arg=locale=id|en sets the user's language.
            'attendance.setup' => function (array $args): array {
                $tag = Str::lower(Str::random(8));
                [$a, $b] = self::outlets($tag, ['A', 'B']);
                $user = self::user($tag, ['dashboard-access', 'attendance-clock'], $args['locale'] ?? 'id');
                $user->outlets()->sync([$a->id => ['is_default' => true], $b->id => ['is_default' => false]]);

                return [
                    'email' => $user->email,
                    'user' => $user->id,
                    'outlet_a' => $a->id,
                    'outlet_b' => $b->id,
                    'outlet_a_name' => $a->name,
                    'outlet_b_name' => $b->name,
                ];
            },

            // One entry of --arg=user=<id> at outlet --arg=outlet=A|B (default A). Never in the future.
            //   hours_ago (default 1): clock-in is that long before now. open=1: no clock-out; otherwise it closes
            //   --arg=minutes (default 60) later. source=clock|manager, corrected=1 sets corrected_at.
            //   months_ago=0: this WIB month, start + --arg=at_hours (default 1), held back to a minute ago;
            //   months_ago>=1: the 10th of that month, 10:00 WIB.
            // Returns the clock-in as WIB HH:mm (`in`) and WIB month (`month`) for the specs' assertions.
            'attendance.entry' => function (array $args): array {
                $user = User::findOrFail((int) $args['user']);
                $outletId = $user->outlets()->orderBy('outlets.code')->pluck('outlets.id')->values()[($args['outlet'] ?? 'A') === 'B' ? 1 : 0];
                $in = self::clockIn($args);
                $out = empty($args['open']) ? $in->copy()->addMinutes((int) ($args['minutes'] ?? 60)) : null;

                $entry = (new AttendanceEntry)->forceFill([
                    'outlet_id' => $outletId,
                    'user_id' => $user->id,
                    'user_name' => $user->name,
                    'clock_in_at' => $in,
                    'clock_out_at' => $out,
                    'source' => $args['source'] ?? 'clock',
                    'corrected_at' => empty($args['corrected']) ? null : $in->copy()->addMinute(),
                ]);
                $entry->save();

                return [
                    'id' => $entry->id,
                    'in' => AttendanceService::wibTime($in),
                    'month' => $in->copy()->setTimezone('Asia/Jakarta')->format('Y-m'),
                ];
            },

            // How many entries --arg=user=<id> has and how many of them are still without a clock-out.
            'attendance.count' => fn (array $args): array => [
                'total' => AttendanceEntry::where('user_id', (int) $args['user'])->count(),
                'open' => AttendanceEntry::where('user_id', (int) $args['user'])->whereNull('clock_out_at')->count(),
            ],

            // A user who can open the dashboard but does not hold attendance-clock.
            'attendance.no-permission' => function (): array {
                $tag = Str::lower(Str::random(8));
                [$outlet] = self::outlets($tag, ['C']);
                $user = self::user($tag, ['dashboard-access', 'transactions-access'], 'id');
                $user->outlets()->sync([$outlet->id => ['is_default' => true]]);

                return ['email' => $user->email, 'user' => $user->id];
            },

            // A fresh outlet whose only history is one closed entry, so deleting it must be refused.
            'attendance.outlet-with-entry' => function (): array {
                $tag = Str::lower(Str::random(8));
                [$outlet] = self::outlets($tag, ['D']);
                $user = self::user($tag, ['dashboard-access', 'attendance-clock'], 'id');
                $in = Carbon::now()->subHours(3);
                (new AttendanceEntry)->forceFill([
                    'outlet_id' => $outlet->id, 'user_id' => $user->id, 'user_name' => $user->name,
                    'clock_in_at' => $in, 'clock_out_at' => $in->copy()->addHour(), 'source' => 'clock',
                ])->save();

                return ['outlet' => $outlet->id, 'outlet_name' => $outlet->name];
            },
        ];
    }

    /**
     * @param  list<string>  $letters
     * @return list<Outlet>
     */
    private static function outlets(string $tag, array $letters): array
    {
        // The code starts with Z: other features rely on E2E being the lowest outlet code.
        return array_map(fn (string $letter) => Outlet::create([
            'code' => 'ZAT'.$letter.'-'.Str::upper($tag), 'name' => "Absen {$letter} {$tag}", 'is_active' => true,
        ]), $letters);
    }

    /** @param list<string> $permissions */
    private static function user(string $tag, array $permissions, string $locale): User
    {
        $user = User::create([
            'name' => "Staf {$tag}", 'email' => "att-{$tag}@e2e.test", 'password' => Hash::make(E2eSeeder::PASSWORD),
            // Every tour done, otherwise a driver.js overlay intercepts clicks.
            'completed_tours' => TourController::TOURS,
        ]);
        $user->markEmailAsVerified();
        $user->forceFill(['locale' => $locale])->save();
        $user->givePermissionTo($permissions);

        return $user;
    }

    /** @param array<string, string> $args */
    private static function clockIn(array $args): Carbon
    {
        $now = Carbon::now();

        if (! isset($args['months_ago'])) {
            return $now->copy()->subMinutes((int) round((float) ($args['hours_ago'] ?? 1) * 60));
        }

        $month = Carbon::now('Asia/Jakarta')->startOfMonth();
        if ((int) $args['months_ago'] > 0) {
            return $month->subMonthsNoOverflow((int) $args['months_ago'])->day(10)->setTime(10, 0);
        }

        return $month->addHours((int) ($args['at_hours'] ?? 1))->min($now->copy()->subMinute());
    }
}
