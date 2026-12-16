<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceEntry;
use App\Models\AttendanceRoster;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * REQ-015 AC-22 to AC-26 and BR-1 to BR-3: the monthly attendance summary of the active outlet.
 * "Now" is Monday 15 March 2027, 10:00 WIB (03:00 UTC); every time written in a test is WIB.
 */
class SummaryTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private User $manager;

    private User $ann;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2027-03-15 03:00:00', 'UTC'));

        foreach (['attendance-clock', 'attendance-roster-manage', 'attendance-manage'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet OUT-A', 'is_active' => true]);
        $this->manager = $this->person('Manager', 'attendance-manage');
        $this->ann = $this->person('Ann');
    }

    private function person(string $name, string $permission = 'attendance-clock', ?Outlet $outlet = null): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->givePermissionTo($permission);
        $user->outlets()->attach(($outlet ?? $this->outlet)->id, ['is_default' => true]);

        return $user;
    }

    private function wib(string $time): Carbon
    {
        return Carbon::parse($time, 'Asia/Jakarta')->setTimezone(config('app.timezone'));
    }

    private function entry(User $user, string $in, ?string $out = null, ?Outlet $outlet = null, array $extra = []): AttendanceEntry
    {
        return AttendanceEntry::create([
            'outlet_id' => ($outlet ?? $this->outlet)->id, 'user_id' => $user->id, 'user_name' => $user->name,
            'clock_in_at' => $this->wib($in), 'clock_out_at' => $out ? $this->wib($out) : null, 'source' => 'clock',
        ] + $extra);
    }

    private function shift(User $user, string $date, string $start = '08:00', string $end = '16:00', ?Outlet $outlet = null): AttendanceRoster
    {
        return AttendanceRoster::create([
            'outlet_id' => ($outlet ?? $this->outlet)->id, 'user_id' => $user->id, 'user_name' => $user->name,
            'work_date' => $date, 'starts_at' => "{$start}:00", 'ends_at' => "{$end}:00",
        ]);
    }

    private function summary(array $query = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->manager)->get(route('attendance.summary.index', $query));
    }

    // AC-22

    public function test_defaults_to_this_month_and_lists_one_row_per_staff_with_a_totals_row(): void
    {
        $bob = $this->person('Bob');
        $this->entry($this->ann, '2027-03-02 08:00', '2027-03-02 16:00');
        $this->shift($bob, '2027-03-20'); // a schedule alone gives a row
        $this->entry($this->ann, '2027-02-27 08:00', '2027-02-27 16:00'); // last month

        $this->summary()->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/Attendance/Summary')
            ->where('outlet.name', 'Outlet OUT-A')
            ->where('filters', ['month' => '2027-03'])
            ->has('rows', 2)
            ->where('rows.0.name', 'Ann')
            ->where('rows.0.days', 1)
            ->where('rows.0.minutes', 480)
            ->where('rows.1.name', 'Bob')
            ->where('rows.1.days', 0)
            ->where('totals', ['days' => 1, 'minutes' => 480, 'late_count' => 0, 'late_minutes' => 0, 'absent' => 0, 'missed' => 0]));
    }

    public function test_the_month_filter_picks_another_month(): void
    {
        $this->entry($this->ann, '2027-02-27 08:00', '2027-02-27 16:00');

        $this->summary(['month' => '2027-02'])->assertInertia(fn (Assert $page) => $page
            ->where('filters.month', '2027-02')->has('rows', 1)->where('rows.0.days', 1));
        $this->summary(['month' => '2027-3'])->assertSessionHasErrors('month');
    }

    public function test_only_the_active_outlet_counts_and_a_two_outlet_member_shows_with_each_outlets_entries(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet OUT-B', 'is_active' => true]);
        $this->ann->outlets()->attach($other->id);
        $this->entry($this->ann, '2027-03-02 08:00', '2027-03-02 16:00');
        $this->entry($this->ann, '2027-03-03 08:00', '2027-03-03 12:00', $other);
        $this->shift($this->ann, '2027-03-04', '08:00', '16:00', $other);

        $this->summary()->assertInertia(fn (Assert $page) => $page
            ->has('rows', 1)->where('rows.0.minutes', 480)->where('rows.0.absent', 0));
    }

    public function test_it_needs_attendance_manage(): void
    {
        $this->summary(as: $this->ann)->assertForbidden();
        $this->summary(as: $this->person('Lead', 'attendance-roster-manage'))->assertForbidden();
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(route('attendance.summary.index'))->assertRedirect();
    }

    // AC-23

    public function test_days_present_and_hours_count_finished_entries_only(): void
    {
        $this->entry($this->ann, '2027-03-02 08:00', '2027-03-02 12:00'); // 240
        $this->entry($this->ann, '2027-03-02 13:00', '2027-03-02 16:30'); // 210: same day, so one day
        $this->entry($this->ann, '2027-03-03 08:00', '2027-03-03 09:00', null, ['voided_at' => now()]);
        $this->entry($this->ann, '2027-03-04 08:00'); // never closed and 11 days old: missed
        $this->entry($this->ann, '2027-03-15 09:00'); // open today: counts nowhere

        $this->summary()->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.days', 1)->where('rows.0.minutes', 450)->where('rows.0.missed', 1));
    }

    public function test_an_overnight_entry_belongs_to_its_clock_in_date_and_month(): void
    {
        $this->entry($this->ann, '2027-02-28 22:00', '2027-03-01 06:00'); // February
        $this->entry($this->ann, '2027-03-01 00:30', '2027-03-01 08:30'); // 17:30 UTC on 28 Feb: still March in WIB

        $this->summary()->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.days', 1)->where('rows.0.minutes', 480));
        $this->summary(['month' => '2027-02'])->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.days', 1)->where('rows.0.minutes', 480));
    }

    public function test_late_is_more_than_five_minutes_after_the_start_counted_from_the_start(): void
    {
        $bob = $this->person('Bob');
        $cat = $this->person('Cat');
        foreach ([$this->ann, $bob, $cat] as $person) {
            $this->shift($person, '2027-03-02');
        }
        $this->entry($this->ann, '2027-03-02 08:05:00', '2027-03-02 16:00'); // exactly 5 minutes: on time
        $this->entry($bob, '2027-03-02 08:05:30', '2027-03-02 16:00'); // late, 5 whole minutes
        $this->entry($cat, '2027-03-02 08:40', '2027-03-02 16:00');
        $this->shift($cat, '2027-03-03', '07:00', '15:00');
        $this->entry($cat, '2027-03-03 06:30', '2027-03-03 15:00'); // early

        $this->summary()->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.name', 'Ann')->where('rows.0.late_count', 0)->where('rows.0.late_minutes', 0)
            ->where('rows.1.name', 'Bob')->where('rows.1.late_count', 1)->where('rows.1.late_minutes', 5)
            ->where('rows.2.name', 'Cat')->where('rows.2.late_count', 1)->where('rows.2.late_minutes', 40)
            ->where('totals.late_count', 2)->where('totals.late_minutes', 45));
    }

    public function test_late_uses_the_first_clock_in_of_the_date_and_ignores_voided_ones(): void
    {
        $this->shift($this->ann, '2027-03-02');
        $this->shift($this->ann, '2027-03-03');
        $this->entry($this->ann, '2027-03-02 07:59', '2027-03-02 12:00');
        $this->entry($this->ann, '2027-03-02 13:00', '2027-03-02 16:00'); // a later entry is never the first
        $this->entry($this->ann, '2027-03-03 07:00', '2027-03-03 07:30', null, ['voided_at' => now()]);
        $this->entry($this->ann, '2027-03-03 08:20', '2027-03-03 16:00');

        $this->summary()->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.late_count', 1)->where('rows.0.late_minutes', 20));
    }

    public function test_a_night_shift_is_late_from_its_start_and_an_entry_without_a_schedule_is_never_late(): void
    {
        $this->shift($this->ann, '2027-03-02', '22:00', '06:00');
        $this->entry($this->ann, '2027-03-02 22:30', '2027-03-03 06:00');
        $this->entry($this->ann, '2027-03-05 11:00', '2027-03-05 15:00'); // no schedule

        $this->summary()->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.late_count', 1)->where('rows.0.late_minutes', 30)
            ->where('rows.0.days', 2)->where('rows.0.minutes', 450 + 240));
    }

    public function test_absent_is_a_past_schedule_without_an_entry_of_that_date_and_outlet(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet OUT-B', 'is_active' => true]);
        $this->ann->outlets()->attach($other->id);
        $this->shift($this->ann, '2027-03-02'); // nothing: absent
        $this->shift($this->ann, '2027-03-03'); // only a voided entry: absent
        $this->entry($this->ann, '2027-03-03 08:00', '2027-03-03 16:00', null, ['voided_at' => now()]);
        $this->shift($this->ann, '2027-03-04'); // an entry at another outlet only: absent here
        $this->entry($this->ann, '2027-03-04 08:00', '2027-03-04 16:00', $other);
        $this->shift($this->ann, '2027-03-05'); // an entry that is still not closed counts as present
        $this->entry($this->ann, '2027-03-05 08:00');
        $this->shift($this->ann, '2027-03-06'); // attended

        $this->entry($this->ann, '2027-03-06 08:00', '2027-03-06 16:00');

        $this->summary()->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.absent', 3)->where('totals.absent', 3));
    }

    public function test_a_voided_entry_counts_nowhere_and_gives_no_row(): void
    {
        $this->entry($this->ann, '2027-03-02 08:00', '2027-03-02 16:00', null, ['voided_at' => now()]);
        $this->entry($this->ann, '2027-03-03 08:00', null, null, ['voided_at' => now()]);

        $this->summary()->assertInertia(fn (Assert $page) => $page->has('rows', 0));
    }

    // AC-24

    public function test_this_month_counts_absences_up_to_yesterday_only(): void
    {
        $this->shift($this->ann, '2027-03-14'); // yesterday
        $this->shift($this->ann, '2027-03-15'); // today, no entry yet
        $this->shift($this->ann, '2027-03-16');

        $this->summary()->assertInertia(fn (Assert $page) => $page->where('rows.0.absent', 1));
    }

    public function test_a_past_month_counts_every_schedule_without_an_entry_and_a_later_month_none(): void
    {
        $this->shift($this->ann, '2027-02-01');
        $this->shift($this->ann, '2027-02-28');
        $this->shift($this->ann, '2027-04-01');

        $this->summary(['month' => '2027-02'])->assertInertia(fn (Assert $page) => $page->where('rows.0.absent', 2));
        $this->summary(['month' => '2027-04'])->assertInertia(fn (Assert $page) => $page->where('rows.0.absent', 0));
    }

    // AC-25

    public function test_a_deleted_staff_member_keeps_a_row_with_the_stored_name(): void
    {
        $bob = $this->person('Bob');
        $this->entry($bob, '2027-03-02 08:00', '2027-03-02 16:00');
        $this->shift($bob, '2027-03-03');
        $bob->delete();

        $this->summary()->assertInertia(fn (Assert $page) => $page
            ->has('rows', 1)->where('rows.0.name', 'Bob')->where('rows.0.deleted', true)
            ->where('rows.0.days', 1)->where('rows.0.absent', 1));
    }

    public function test_a_staff_member_who_lost_outlet_access_still_shows_for_their_old_entries(): void
    {
        $this->entry($this->ann, '2027-03-02 08:00', '2027-03-02 16:00');
        $this->ann->outlets()->detach($this->outlet->id);

        $this->summary()->assertInertia(fn (Assert $page) => $page->has('rows', 1)->where('rows.0.deleted', false));
    }

    // AC-26

    public function test_a_month_without_entries_or_schedules_has_no_rows(): void
    {
        $this->entry($this->ann, '2027-02-27 08:00', '2027-02-27 16:00');

        $this->summary()->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('rows', 0)->where('totals.days', 0));
    }

    public function test_without_an_active_outlet_the_summary_is_empty(): void
    {
        $lead = User::factory()->create();
        $lead->givePermissionTo('attendance-manage');

        $this->summary(as: $lead)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('outlet', null)->has('rows', 0));
    }
}
