<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceRoster;
use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * REQ-015 AC-09 to AC-14 and BR-1 to BR-5: the weekly work schedule. "Now" is Monday 15 March 2027, 10:00 WIB.
 * The app time zone is UTC here, so every date below is the WIB one.
 */
class RosterTest extends TestCase
{
    use RefreshDatabase;

    private const ATTENDANCE = ['attendance-clock', 'attendance-roster-manage', 'attendance-manage'];

    private Outlet $outlet;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2027-03-15 03:00:00', 'UTC'));
        foreach (self::ATTENDANCE as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->outlet = $this->makeOutlet('OUT-A');
        $this->manager = $this->staff('Manager', 'attendance-roster-manage');
    }

    private function makeOutlet(string $code): Outlet
    {
        return Outlet::create(['code' => $code, 'name' => "Outlet {$code}", 'is_active' => true]);
    }

    /** A user of an outlet (this one unless given) holding one permission, or none. */
    private function staff(string $name, ?string $permission = 'attendance-clock', ?Outlet $outlet = null): User
    {
        $user = User::factory()->create(['name' => $name]);
        if ($permission) {
            $user->givePermissionTo($permission);
        }
        $user->outlets()->attach(($outlet ?? $this->outlet)->id, ['is_default' => true]);

        return $user;
    }

    /** A schedule row as the table holds it, whoever the user is. */
    private function shift(int $userId, string $date, string $start = '08:00', string $end = '16:00', ?Outlet $outlet = null): AttendanceRoster
    {
        return AttendanceRoster::create([
            'outlet_id' => ($outlet ?? $this->outlet)->id, 'user_id' => $userId, 'user_name' => 'Old name', 'work_date' => $date,
            'starts_at' => "{$start}:00", 'ends_at' => "{$end}:00",
        ]);
    }

    private function saveRoster(User $by, User|int $staff, string $date, string $start = '08:00', string $end = '16:00')
    {
        return $this->actingAs($by)->put(route('attendance.roster.save'), [
            'user_id' => $staff instanceof User ? $staff->id : $staff, 'work_date' => $date, 'start' => $start, 'end' => $end,
        ]);
    }

    private function clear(User $by, User|int $staff, string $date)
    {
        return $this->actingAs($by)->delete(route('attendance.roster.clear'), [
            'user_id' => $staff instanceof User ? $staff->id : $staff, 'work_date' => $date,
        ]);
    }

    public function test_save_shows_cell(): void
    {
        $ann = $this->staff('Ann');

        $this->saveRoster($this->manager, $ann, '2027-03-15')->assertSessionHasNoErrors()->assertSessionHas('success', 'Work schedule saved.');

        $this->actingAs($this->manager)->get(route('attendance.roster.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Attendance/Roster')
                ->where('week', '2027-03-15')
                ->where('today', '2027-03-15')
                ->where('canEdit', true)
                ->where('rows.0.name', 'Ann')
                ->where('rows.0.cells.2027-03-15', ['start' => '08:00', 'end' => '16:00', 'next_day' => false]));
    }

    public function test_night_shift_next_day(): void
    {
        $ann = $this->staff('Ann');

        $this->saveRoster($this->manager, $ann, '2027-03-16', '22:00', '06:00')->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->get(route('attendance.roster.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.0.cells.2027-03-16', ['start' => '22:00', 'end' => '06:00', 'next_day' => true]));
    }

    public function test_equal_times_refused(): void
    {
        $ann = $this->staff('Ann');

        $this->saveRoster($this->manager, $ann, '2027-03-16', '09:00', '09:00')
            ->assertSessionHasErrors(['end' => 'The end time must differ from the start time.']);

        $this->assertSame(0, AttendanceRoster::count());
    }

    public function test_clear_removes(): void
    {
        $ann = $this->staff('Ann');
        $this->saveRoster($this->manager, $ann, '2027-03-16')->assertSessionHasNoErrors();

        $this->clear($this->manager, $ann, '2027-03-16')->assertSessionHasNoErrors()->assertSessionHas('success', 'Work schedule cleared.');

        $this->assertSame(0, AttendanceRoster::count());
        $this->assertSame(2, AuditLog::where('event', 'attendance_roster.updated')->count());

        // An empty cell stays empty and leaves no audit line.
        $this->clear($this->manager, $ann, '2027-03-16')->assertSessionHasNoErrors();
        $this->assertSame(2, AuditLog::where('event', 'attendance_roster.updated')->count());
    }

    public function test_past_day_refused(): void
    {
        $ann = $this->staff('Ann');
        $old = $this->shift($ann->id, '2027-03-15');
        // 00:30 on the 16th in WIB, still the 15th in UTC: the 15th is already past.
        $this->travelTo(Carbon::parse('2027-03-15 17:30:00', 'UTC'));

        $this->saveRoster($this->manager, $ann, '2027-03-15', '09:00', '17:00')
            ->assertSessionHasErrors(['work_date' => "A schedule for a past day can't be changed."]);
        $this->clear($this->manager, $ann, '2027-03-15')
            ->assertSessionHasErrors(['work_date' => "A schedule for a past day can't be changed."]);
        $this->saveRoster($this->manager, $ann, '2027-03-14')->assertSessionHasErrors('work_date');

        $this->assertSame(['08:00:00', '16:00:00'], [$old->fresh()->starts_at, $old->fresh()->ends_at]);
        $this->assertSame(0, AuditLog::where('event', 'attendance_roster.updated')->count());

        $this->saveRoster($this->manager, $ann, '2027-03-16')->assertSessionHasNoErrors();
        $this->assertSame(2, AttendanceRoster::count());
    }

    public function test_last_save_wins(): void
    {
        $ann = $this->staff('Ann');
        $other = $this->staff('Other manager', 'attendance-roster-manage');

        $this->saveRoster($this->manager, $ann, '2027-03-16', '08:00', '16:00')->assertSessionHasNoErrors();
        $this->saveRoster($other, $ann, '2027-03-16', '09:00', '17:00')->assertSessionHasNoErrors();

        $row = AttendanceRoster::sole();
        $this->assertSame(['09:00:00', '17:00:00', $other->id], [$row->starts_at, $row->ends_at, (int) $row->updated_by]);
    }

    public function test_staff_sees_own_row_only(): void
    {
        $ann = $this->staff('Ann');
        $bob = $this->staff('Bob');
        $this->shift($ann->id, '2027-03-16');
        $this->shift($bob->id, '2027-03-16', '10:00', '18:00');

        $this->actingAs($ann)->get(route('attendance.roster.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canEdit', false)
                ->has('rows', 1)
                ->where('rows.0.name', 'Ann')
                ->where('rows.0.cells.2027-03-16.start', '08:00'));

        $this->saveRoster($ann, $ann, '2027-03-17')->assertForbidden();
        $this->clear($ann, $ann, '2027-03-16')->assertForbidden();
        $this->assertSame(2, AttendanceRoster::count());
    }

    public function test_needs_a_permission(): void
    {
        $nobody = $this->staff('Nobody', null);

        $this->actingAs($nobody)->get(route('attendance.roster.index'))->assertForbidden();
        $this->saveRoster($nobody, $nobody, '2027-03-16')->assertForbidden();
    }

    public function test_grid_rows(): void
    {
        $other = $this->makeOutlet('OUT-B');
        $ann = $this->staff('Ann');
        $this->staff('Cy', null);
        $dee = $this->staff('Dee', 'attendance-clock', $other);
        $fay = $this->staff('Fay', 'attendance-clock', $other);
        // Dee lost access to this outlet but is scheduled here this week; Fay is another outlet's staff.
        $this->shift($dee->id, '2027-03-17');
        $this->shift($fay->id, '2027-03-17', '08:00', '16:00', $other);
        $this->shift($ann->id, '2027-03-17', '07:00', '15:00', $other);
        // A deleted user: the row stays, the name does not resolve.
        $this->shift(987654, '2027-03-17');
        // Another week and another outlet never land in this grid.
        $this->shift($ann->id, '2027-03-22');

        $this->actingAs($this->manager)->get(route('attendance.roster.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('outlet.name', 'Outlet OUT-A')
                ->where('days', ['2027-03-15', '2027-03-16', '2027-03-17', '2027-03-18', '2027-03-19', '2027-03-20', '2027-03-21'])
                ->where('rows', fn ($rows) => collect($rows)->pluck('name')->all() === ['Ann', 'Dee'])
                ->where('rows.0.cells', [])
                ->where('rows.1.cells.2027-03-17.start', '08:00'));

        $this->actingAs($this->manager)->get(route('attendance.roster.index', ['week' => '2027-03-22']))
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.cells.2027-03-22.start', '08:00'));
    }

    public function test_cannot_schedule_foreign_user(): void
    {
        $fay = $this->staff('Fay', 'attendance-clock', $this->makeOutlet('OUT-B'));

        $this->saveRoster($this->manager, $fay, '2027-03-16')
            ->assertSessionHasErrors(['user_id' => 'Choose a staff member of this outlet.']);
        $this->saveRoster($this->manager, 987654, '2027-03-16')->assertSessionHasErrors('user_id');

        $this->assertSame(0, AttendanceRoster::count());

        // Someone already scheduled here may still be changed, even after their access was removed.
        $dee = User::factory()->create(['name' => 'Dee']);
        $this->shift($dee->id, '2027-03-16');
        $this->saveRoster($this->manager, $dee, '2027-03-16', '10:00', '18:00')->assertSessionHasNoErrors();
        $this->assertSame('10:00:00', AttendanceRoster::sole()->starts_at);
    }

    public function test_audit_has_no_name(): void
    {
        $ann = $this->staff('Zelda Staffname');

        $this->saveRoster($this->manager, $ann, '2027-03-16')->assertSessionHasNoErrors();

        $log = AuditLog::where('event', 'attendance_roster.updated')->sole();
        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame('attendance', $log->module);
        // MySQL's JSON columns reorder keys, so compare meta and after without order.
        $this->assertEquals(['outlet_id' => $this->outlet->id, 'user_id' => $ann->id], $log->meta);
        $this->assertEquals(['work_date' => '2027-03-16', 'start' => '08:00', 'end' => '16:00'], $log->after);
        $this->assertNull($log->target_label);
        $this->assertNull($log->auditable_type);
        $this->assertStringNotContainsString('Zelda', json_encode($log->getAttributes()));
    }

    public function test_week_starts_monday_wib(): void
    {
        // Sunday 14 March 18:00 UTC is already Monday 15 March 01:00 in WIB.
        $this->travelTo(Carbon::parse('2027-03-14 18:00:00', 'UTC'));
        $this->actingAs($this->manager);

        $this->get(route('attendance.roster.index'))->assertInertia(fn (Assert $page) => $page->where('week', '2027-03-15')->where('today', '2027-03-15'));
        $this->get(route('attendance.roster.index', ['week' => '2027-03-21']))->assertInertia(fn (Assert $page) => $page->where('week', '2027-03-15'));
        $this->get(route('attendance.roster.index', ['week' => '2027-03-23']))->assertInertia(fn (Assert $page) => $page->where('week', '2027-03-22'));
        $this->get(route('attendance.roster.index', ['week' => 'not-a-date']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('week', '2027-03-15'));
    }

    public function test_permissions_created(): void
    {
        Permission::whereIn('name', self::ATTENDANCE)->get()->each->delete();

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->assertSame(3, Permission::whereIn('name', self::ATTENDANCE)->count());
        $this->assertTrue(Role::findByName('super-admin')->hasPermissionTo('attendance-roster-manage'));
        $this->assertTrue(Role::findByName('manager')->hasPermissionTo('attendance-roster-manage'));
        // The cashier only clocks in (REQ-015 BR-1): it neither plans the week nor manages attendance.
        foreach (['attendance-roster-manage', 'attendance-manage'] as $name) {
            $this->assertFalse(Role::findByName('cashier')->hasPermissionTo($name));
        }
    }
}
