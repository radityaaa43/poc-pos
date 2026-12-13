<?php

namespace App\Services;

use App\Models\AttendanceRoster;
use App\Models\Outlet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The weekly work schedule of an outlet (REQ-015). Dates and times are WIB wall clock, computed in
 * `Asia/Jakarta` and never in the app time zone (UTC).
 */
class AttendanceRosterService
{
    public const TIMEZONE = 'Asia/Jakarta';

    public const CLOCK_PERMISSION = 'attendance-clock';

    public function __construct(private readonly AuditLogService $auditLogService) {}

    /** Today in WIB, `Y-m-d`. */
    public static function today(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->toDateString();
    }

    /** The Monday of the week holding `$date` (`Y-m-d`, WIB); this week's when there is none. */
    public static function mondayOf(?string $date): CarbonImmutable
    {
        $day = ($date ? CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE) : null) ?: CarbonImmutable::now(self::TIMEZONE);

        return $day->startOfWeek(CarbonImmutable::MONDAY);
    }

    /**
     * One row per staff member, sorted by name: `[{user_id, name, cells: {Y-m-d: {start, end, next_day}}}]`.
     * A manager sees every staff member of the outlet plus anyone scheduled this week; anyone else only themself.
     *
     * @return list<array{user_id: int, name: string, cells: array<string, array{start: string, end: string, next_day: bool}>}>
     */
    public function rows(Outlet $outlet, User $viewer, CarbonImmutable $monday, bool $canManage): array
    {
        $shifts = AttendanceRoster::query()
            ->where('outlet_id', $outlet->id)
            ->whereBetween('work_date', [$monday->toDateString(), $monday->addDays(6)->toDateString()])
            ->when(! $canManage, fn ($query) => $query->where('user_id', $viewer->id))
            ->get()
            ->groupBy('user_id');

        $people = $canManage
            // A deleted user's id no longer resolves, so their rows drop out (BR-4).
            ? $this->staffOf($outlet)->merge(User::whereIn('id', $shifts->keys())->get(['id', 'name']))
            : collect([$viewer]);

        return $people->unique('id')
            ->sortBy(fn (User $user) => mb_strtolower($user->name))
            ->map(fn (User $user) => [
                'user_id' => $user->id,
                'name' => $user->name,
                'cells' => ($shifts->get($user->id) ?? collect())->mapWithKeys(fn (AttendanceRoster $shift) => [
                    $shift->work_date => [
                        'start' => substr($shift->starts_at, 0, 5),
                        'end' => substr($shift->ends_at, 0, 5),
                        'next_day' => $shift->endsNextDay(),
                    ],
                ])->all(),
            ])
            ->values()
            ->all();
    }

    /** Add or change one cell. One statement on the unique key, so two managers at once leave one row and the last write wins. */
    public function save(Outlet $outlet, User $actor, int $userId, string $date, string $start, string $end): void
    {
        $this->refuseIfPast($date);
        if ($start === $end) {
            throw ValidationException::withMessages(['end' => __('messages.attendance_roster.same_time')]);
        }
        $staff = $this->schedulable($outlet, $userId);

        // Eloquent adds created_at and updated_at itself.
        AttendanceRoster::upsert(
            [[
                'outlet_id' => $outlet->id, 'user_id' => $staff->id, 'user_name' => $staff->name, 'work_date' => $date,
                'starts_at' => "{$start}:00", 'ends_at' => "{$end}:00", 'updated_by' => $actor->id,
            ]],
            ['user_id', 'outlet_id', 'work_date'],
            ['user_name', 'starts_at', 'ends_at', 'updated_by'],
        );

        $this->audit($outlet, $actor, $staff->id, ['work_date' => $date, 'start' => $start, 'end' => $end]);
    }

    /** Empty one cell. An empty cell stays empty without an audit line. */
    public function clear(Outlet $outlet, User $actor, int $userId, string $date): void
    {
        $this->refuseIfPast($date);

        $deleted = AttendanceRoster::where(['outlet_id' => $outlet->id, 'user_id' => $userId, 'work_date' => $date])->delete();
        if ($deleted) {
            $this->audit($outlet, $actor, $userId, ['work_date' => $date, 'start' => null, 'end' => null]);
        }
    }

    /** Users of the outlet who clock in: outlet access and `attendance-clock`, by role or directly. */
    private function staffOf(Outlet $outlet): Collection
    {
        return User::permission(self::CLOCK_PERMISSION)
            ->whereIn('users.id', $outlet->users()->select('users.id'))
            ->get(['users.id', 'users.name']);
    }

    private function refuseIfPast(string $date): void
    {
        if ($date < self::today()) {
            throw ValidationException::withMessages(['work_date' => __('messages.attendance_roster.past')]);
        }
    }

    /** A user of this outlet, or one already scheduled here: a manager cannot schedule another outlet's staff. */
    private function schedulable(Outlet $outlet, int $userId): User
    {
        $user = User::find($userId);
        $allowed = $user && ($outlet->users()->whereKey($userId)->exists()
            || AttendanceRoster::where(['outlet_id' => $outlet->id, 'user_id' => $userId])->exists());

        return $allowed ? $user : throw ValidationException::withMessages(['user_id' => __('messages.attendance_roster.foreign_user')]);
    }

    /** Ids only: the audit row never carries the staff name (BR-3), so there is no auditable model to label. */
    private function audit(Outlet $outlet, User $actor, int $userId, array $after): void
    {
        $this->auditLogService->log(
            event: 'attendance_roster.updated',
            module: 'attendance',
            auditable: null,
            description: __('audit.attendance_roster.updated'),
            after: $after,
            meta: ['outlet_id' => $outlet->id, 'user_id' => $userId],
            actor: $actor,
        );
    }
}
