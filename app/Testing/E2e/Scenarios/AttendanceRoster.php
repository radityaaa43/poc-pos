<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\AttendanceRoster as Shift;
use App\Models\Outlet;
use App\Models\User;
use App\Services\AttendanceRosterService;
use Carbon\CarbonImmutable;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Work schedule group (e2e folder 102, REQ-015 T2): an own outlet and users per run, so no other spec sees the rows. */
class AttendanceRoster
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        return [
            // An outlet with a manager (attendance-roster-manage only) and two staff with attendance-clock, plus a third
            // staff member of another outlet. Dates are WIB. --arg=locale=id|en is every user's language;
            // --arg=staff=0 leaves the outlet without staff.
            'roster.setup' => function (array $options): array {
                $tag = Str::lower(Str::random(6));
                $outlet = Outlet::create(['code' => 'ZRS-'.Str::upper($tag), 'name' => "Outlet RS {$tag}", 'is_active' => true]);
                $elsewhere = Outlet::create(['code' => 'ZRS-'.Str::upper($tag).'B', 'name' => "Outlet RS {$tag} B", 'is_active' => true]);
                $user = function (string $name, string $permission, Outlet $outlet) use ($tag, $options): User {
                    $user = User::create([
                        'name' => "{$name} {$tag}", 'email' => 'rs-'.Str::lower(Str::random(10)).'@e2e.test',
                        'password' => Hash::make(E2eSeeder::PASSWORD),
                        // Every tour done, otherwise a driver.js overlay intercepts clicks.
                        'completed_tours' => TourController::TOURS,
                    ]);
                    $user->markEmailAsVerified();
                    $user->forceFill(['locale' => $options['locale'] ?? 'id'])->save();
                    $user->givePermissionTo($permission);
                    $user->outlets()->attach($outlet->id, ['is_default' => true]);

                    return $user;
                };

                $manager = $user('Manajer', 'attendance-roster-manage', $outlet);
                $staff = ($options['staff'] ?? '2') === '0' ? [] : [
                    $user('Ayu', 'attendance-clock', $outlet),
                    $user('Budi', 'attendance-clock', $outlet),
                ];
                $foreign = $user('Citra', 'attendance-clock', $elsewhere);

                $today = CarbonImmutable::now(AttendanceRosterService::TIMEZONE);

                return [
                    'outlet_id' => $outlet->id, 'outlet' => $outlet->name,
                    'manager' => $manager->email,
                    'ayu' => ($staff[0] ?? null)?->email, 'ayu_id' => $staff[0]->id ?? null, 'ayu_name' => $staff[0]->name ?? null,
                    'budi' => ($staff[1] ?? null)?->email, 'budi_id' => $staff[1]->id ?? null, 'budi_name' => $staff[1]->name ?? null,
                    'citra_name' => $foreign->name,
                    'week' => $today->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
                    'today' => $today->toDateString(),
                    'tomorrow' => $today->addDay()->toDateString(),
                    'yesterday' => $today->subDay()->toDateString(),
                ];
            },

            // A schedule row on any date, a past one included: --arg=outlet_id, user_id, date, start (08:00), end (16:00).
            'roster.entry' => function (array $options): array {
                $staff = User::findOrFail($options['user_id']);
                $shift = Shift::create([
                    'outlet_id' => $options['outlet_id'], 'user_id' => $staff->id, 'user_name' => $staff->name,
                    'work_date' => $options['date'],
                    'starts_at' => ($options['start'] ?? '08:00').':00', 'ends_at' => ($options['end'] ?? '16:00').':00',
                ]);

                return ['id' => $shift->id];
            },

            // The rows of --arg=outlet_id (and --arg=user_id when given), with the first one's times.
            'roster.count' => function (array $options): array {
                $shifts = Shift::where('outlet_id', $options['outlet_id'])
                    ->when($options['user_id'] ?? null, fn ($query, $id) => $query->where('user_id', $id))
                    ->orderBy('id')
                    ->get();

                return [
                    'count' => $shifts->count(),
                    'start' => $shifts->first() ? substr($shifts->first()->starts_at, 0, 5) : null,
                    'end' => $shifts->first() ? substr($shifts->first()->ends_at, 0, 5) : null,
                ];
            },
        ];
    }
}
