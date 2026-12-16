<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceEntry;
use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * REQ-015 AC-15 to AC-21 and BR-1 to BR-4: managers list, correct, add and void attendance entries.
 * "Now" is Monday 15 March 2027, 10:00 WIB (03:00 UTC); every time written in a test is WIB.
 */
class CorrectionTest extends TestCase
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

    /** The form values a manager sends: `Y-m-dTH:i`, WIB. */
    private function times(string $in, ?string $out): array
    {
        return ['clock_in_at' => str_replace(' ', 'T', $in), 'clock_out_at' => $out ? str_replace(' ', 'T', $out) : null];
    }

    private function correct(User $by, AttendanceEntry $entry, string $in, ?string $out, string $reason = 'Forgot to clock out')
    {
        return $this->actingAs($by)->put(route('attendance.entries.update', $entry), $this->times($in, $out) + ['reason' => $reason]);
    }

    private function add(User $by, User $staff, string $in, ?string $out, string $reason = 'Never clocked in')
    {
        return $this->actingAs($by)->post(route('attendance.entries.store'), $this->times($in, $out) + ['user_id' => $staff->id, 'reason' => $reason]);
    }

    private function void(User $by, AttendanceEntry $entry, string $reason = 'Wrong entry')
    {
        return $this->actingAs($by)->post(route('attendance.entries.void', $entry), ['reason' => $reason]);
    }

    private function list(array $query = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->manager)->get(route('attendance.entries.index', $query));
    }

    // AC-15

    public function test_list_defaults_to_this_week_and_this_outlet(): void
    {
        $this->entry($this->ann, '2027-03-15 08:00', '2027-03-15 16:00');
        // 00:30 WIB on Monday is still Sunday in UTC: the WIB week starts here.
        $this->entry($this->ann, '2027-03-15 00:30', '2027-03-15 01:00');
        $this->entry($this->ann, '2027-03-14 20:00', '2027-03-14 22:00'); // last Sunday
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet OUT-B', 'is_active' => true]);
        $this->entry($this->person('Bob', 'attendance-clock', $other), '2027-03-15 08:00', '2027-03-15 16:00', $other);

        $this->list()->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/Attendance/Entries')
            ->where('filters', ['from' => '2027-03-15', 'to' => '2027-03-21', 'user_id' => null, 'status' => null])
            ->has('entries', 2)
            ->where('entries.0.name', 'Ann')
            ->where('entries.0.in', '08:00')
            ->where('entries.0.out', '16:00')
            ->where('entries.0.status', 'done')
            ->where('entries.1.in', '00:30'));
    }

    public function test_list_filters_by_range_staff_and_status(): void
    {
        $bob = $this->person('Bob');
        $this->entry($this->ann, '2027-03-15 08:00', '2027-03-15 16:00');
        $this->entry($bob, '2027-03-15 09:00', '2027-03-15 17:00');
        $this->entry($this->ann, '2027-03-10 08:00', '2027-03-10 09:00');
        $this->entry($bob, '2027-03-08 08:00'); // never closed: missed
        $this->entry($bob, '2027-03-15 09:30', null, null, ['voided_at' => now()]);

        $this->list(['from' => '2027-03-08', 'to' => '2027-03-21', 'user_id' => $this->ann->id])
            ->assertInertia(fn (Assert $page) => $page->has('entries', 2)->where('entries.0.name', 'Ann')->where('entries.1.name', 'Ann'));
        $this->list(['from' => '2027-03-08', 'to' => '2027-03-21', 'status' => 'missed'])
            ->assertInertia(fn (Assert $page) => $page->has('entries', 1)->where('entries.0.status', 'missed'));
        $this->list(['status' => 'voided'])
            ->assertInertia(fn (Assert $page) => $page->has('entries', 1)->where('entries.0.status', 'voided'));
        $this->list(['from' => '2027-03-10', 'to' => '2027-03-10'])
            ->assertInertia(fn (Assert $page) => $page->has('entries', 1)->where('entries.0.in', '08:00'));
    }

    public function test_list_offers_the_staff_of_the_outlet(): void
    {
        $this->person('No clock', 'attendance-manage');
        $this->list()->assertInertia(fn (Assert $page) => $page->where('staff.0.name', 'Ann')->has('staff', 1));
    }

    // AC-16

    public function test_correction_changes_the_times_and_is_marked(): void
    {
        $entry = $this->entry($this->ann, '2027-03-14 08:00');

        $this->correct($this->manager, $entry, '2027-03-14 08:30', '2027-03-14 16:00')
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Entry corrected.');

        $entry->refresh();
        $this->assertSame('done', $entry->status());
        $this->assertTrue($this->wib('2027-03-14 08:30')->eq($entry->clock_in_at));
        $this->assertTrue($this->wib('2027-03-14 16:00')->eq($entry->clock_out_at));
        $this->assertSame($this->manager->id, $entry->corrected_by);
        $this->assertNotNull($entry->corrected_at);
        $this->assertSame('Forgot to clock out', $entry->reason);
        $this->assertSame('clock', $entry->source);

        $this->list(['from' => '2027-03-14'])->assertInertia(fn (Assert $page) => $page
            ->where('entries.0.corrected', true)->where('entries.0.reason', 'Forgot to clock out')->where('entries.0.added', false));
    }

    public function test_correction_audit_has_the_times_but_neither_name_nor_reason(): void
    {
        $entry = $this->entry($this->ann, '2027-03-14 08:00');
        $this->correct($this->manager, $entry, '2027-03-14 08:30', '2027-03-14 16:00', 'Secret reason text')->assertSessionHasNoErrors();

        $log = AuditLog::where('event', 'attendance.corrected')->sole();
        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame('attendance', $log->module);
        $this->assertNull($log->auditable_type);
        $this->assertSame($this->outlet->id, $log->meta['outlet_id']);
        $this->assertSame($entry->id, $log->meta['entry_id']);
        $this->assertSame(['clock_in_at' => '2027-03-14 08:00', 'clock_out_at' => null], $log->before);
        $this->assertSame(['clock_in_at' => '2027-03-14 08:30', 'clock_out_at' => '2027-03-14 16:00'], $log->after);
        $this->assertStringNotContainsString('Ann', json_encode($log->toArray()));
        $this->assertStringNotContainsString('Secret', json_encode($log->toArray()));
    }

    public function test_missed_entry_can_be_closed_and_a_closed_one_stays_closed(): void
    {
        $missed = $this->entry($this->ann, '2027-03-12 08:00');
        $this->assertSame('missed', $missed->status());

        $this->correct($this->manager, $missed, '2027-03-12 08:00', '2027-03-12 17:00')->assertSessionHasNoErrors();
        $this->assertSame('done', $missed->fresh()->status());

        $this->correct($this->manager, $missed, '2027-03-12 08:00', null)
            ->assertSessionHasErrors(['clock_out_at' => 'A clock-out can be changed, not removed.']);
        $this->assertSame('done', $missed->fresh()->status());
    }

    public function test_reason_is_three_to_two_hundred_characters(): void
    {
        $entry = $this->entry($this->ann, '2027-03-14 08:00');

        foreach (['', 'ab', str_repeat('x', 201)] as $reason) {
            $this->correct($this->manager, $entry, '2027-03-14 08:00', '2027-03-14 16:00', $reason)
                ->assertSessionHasErrors(['reason' => 'A reason of 3 to 200 characters is required.']);
        }
        $this->assertNull($entry->fresh()->corrected_at);

        $this->correct($this->manager, $entry, '2027-03-14 08:00', '2027-03-14 16:00', str_repeat('x', 200))->assertSessionHasNoErrors();
    }

    // AC-17

    public function test_add_creates_an_entry_marked_added_by_a_manager(): void
    {
        $this->add($this->manager, $this->ann, '2027-03-14 08:00', '2027-03-14 16:00')
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Entry added.');

        $entry = AttendanceEntry::sole();
        $this->assertSame([$this->outlet->id, $this->ann->id, 'Ann', 'manager', 'Never clocked in'], [$entry->outlet_id, $entry->user_id, $entry->user_name, $entry->source, $entry->reason]);
        $this->assertSame('done', $entry->status());

        $log = AuditLog::where('event', 'attendance.added')->sole();
        $this->assertSame([$this->manager->id, $this->outlet->id, $entry->id], [$log->user_id, $log->meta['outlet_id'], $log->meta['entry_id']]);
        $this->assertNull($log->before);
        $this->assertSame(['clock_in_at' => '2027-03-14 08:00', 'clock_out_at' => '2027-03-14 16:00'], $log->after);
        $this->assertStringNotContainsString('Never clocked in', json_encode($log->toArray()));
    }

    public function test_add_without_clock_out_leaves_the_entry_in(): void
    {
        $this->add($this->manager, $this->ann, '2027-03-15 08:00', null)->assertSessionHasNoErrors();
        $this->assertSame('open', AttendanceEntry::sole()->status());
    }

    public function test_add_refuses_a_user_of_another_outlet(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet OUT-B', 'is_active' => true]);
        $bob = $this->person('Bob', 'attendance-clock', $other);

        $this->add($this->manager, $bob, '2027-03-14 08:00', '2027-03-14 16:00')
            ->assertSessionHasErrors(['user_id' => 'Choose a staff member of this outlet.']);
        $this->assertSame(0, AttendanceEntry::count());
    }

    // AC-18

    public function test_refusals_name_the_case(): void
    {
        $entry = $this->entry($this->ann, '2027-03-14 08:00', '2027-03-14 16:00');

        $cases = [
            ['2027-03-14 09:00', '2027-03-14 09:00', 'clock_out_at', 'Clock-out must be after clock-in.'],
            ['2027-03-14 09:00', '2027-03-14 08:00', 'clock_out_at', 'Clock-out must be after clock-in.'],
            ['2027-03-12 08:00', '2027-03-13 08:01', 'clock_out_at', "One entry can't be longer than 24 hours."],
            ['2027-03-15 10:01', '2027-03-15 11:00', 'clock_in_at', "Times can't be in the future."],
            ['2027-03-15 09:00', '2027-03-15 10:01', 'clock_out_at', "Times can't be in the future."],
        ];

        foreach ($cases as [$in, $out, $field, $message]) {
            $this->correct($this->manager, $entry, $in, $out)->assertSessionHasErrors([$field => $message]);
            $this->add($this->manager, $this->person('Zed'), $in, $out)->assertSessionHasErrors([$field => $message]);
        }

        // Exactly 24 hours is allowed.
        $this->correct($this->manager, $entry, '2027-03-13 08:00', '2027-03-14 08:00')->assertSessionHasNoErrors();
    }

    public function test_overlap_with_another_entry_of_the_same_user_is_refused(): void
    {
        $this->entry($this->ann, '2027-03-14 08:00', '2027-03-14 12:00');
        $later = $this->entry($this->ann, '2027-03-14 13:00', '2027-03-14 17:00');
        $message = 'These times overlap another entry of Ann on 2027-03-14.';

        $this->add($this->manager, $this->ann, '2027-03-14 11:00', '2027-03-14 14:00')->assertSessionHasErrors(['clock_in_at' => $message]);
        $this->correct($this->manager, $later, '2027-03-14 11:59', '2027-03-14 17:00')->assertSessionHasErrors(['clock_in_at' => $message]);
        // An entry with no clock-out runs until now, so it overlaps a later one.
        $this->add($this->manager, $this->ann, '2027-03-14 07:00', null)->assertSessionHasErrors(['clock_in_at' => $message]);

        // Touching is fine, and so is another user's entry, and so is its own old times.
        $this->add($this->manager, $this->ann, '2027-03-14 12:00', '2027-03-14 13:00')->assertSessionHasNoErrors();
        $this->add($this->manager, $this->person('Bob'), '2027-03-14 08:00', '2027-03-14 12:00')->assertSessionHasNoErrors();
        $this->correct($this->manager, $later, '2027-03-14 13:00', '2027-03-14 18:00')->assertSessionHasNoErrors();
    }

    public function test_a_voided_entry_does_not_block_its_hours(): void
    {
        $this->entry($this->ann, '2027-03-14 08:00', '2027-03-14 12:00', null, ['voided_at' => now()]);
        $this->add($this->manager, $this->ann, '2027-03-14 09:00', '2027-03-14 11:00')->assertSessionHasNoErrors();
    }

    // AC-19

    public function test_void_keeps_the_entry_in_the_list_and_locks_it(): void
    {
        $entry = $this->entry($this->ann, '2027-03-14 08:00', '2027-03-14 16:00');

        $this->void($this->manager, $entry, 'Secret void reason')->assertSessionHasNoErrors()->assertSessionHas('success', 'Entry voided.');

        $entry->refresh();
        $this->assertSame('voided', $entry->status());
        $this->assertSame($this->manager->id, $entry->voided_by);
        $this->assertNull($entry->minutes());
        $this->assertSame('Secret void reason', $entry->reason);
        $this->list(['from' => '2027-03-14'])->assertInertia(fn (Assert $page) => $page->has('entries', 1)->where('entries.0.status', 'voided'));

        $log = AuditLog::where('event', 'attendance.voided')->sole();
        $this->assertSame([$this->manager->id, $this->outlet->id, $entry->id], [$log->user_id, $log->meta['outlet_id'], $log->meta['entry_id']]);
        $this->assertSame(['clock_in_at' => '2027-03-14 08:00', 'clock_out_at' => '2027-03-14 16:00'], $log->before);
        $this->assertStringNotContainsString('Ann', json_encode($log->toArray()));
        $this->assertStringNotContainsString('Secret', json_encode($log->toArray()));

        $locked = ['entry' => "This entry is voided and can't be changed."];
        $this->correct($this->manager, $entry, '2027-03-14 09:00', '2027-03-14 16:00')->assertSessionHasErrors($locked);
        $this->void($this->manager, $entry)->assertSessionHasErrors($locked);
        $this->assertSame(1, AuditLog::where('event', 'like', 'attendance.%')->count());
    }

    public function test_void_needs_a_reason(): void
    {
        $entry = $this->entry($this->ann, '2027-03-14 08:00', '2027-03-14 16:00');
        $this->void($this->manager, $entry, 'ab')->assertSessionHasErrors(['reason' => 'A reason of 3 to 200 characters is required.']);
        $this->assertNull($entry->fresh()->voided_at);
    }

    // AC-20

    public function test_a_manager_cannot_change_their_own_entries(): void
    {
        $own = $this->entry($this->manager, '2027-03-14 08:00', '2027-03-14 16:00');
        $message = 'Your own entries are corrected by another manager.';

        $this->correct($this->manager, $own, '2027-03-14 09:00', '2027-03-14 16:00')->assertSessionHasErrors(['entry' => $message]);
        $this->void($this->manager, $own)->assertSessionHasErrors(['entry' => $message]);
        $this->add($this->manager, $this->manager, '2027-03-13 08:00', '2027-03-13 16:00')->assertSessionHasErrors(['user_id' => $message]);

        $this->assertSame(1, AttendanceEntry::count());
        $this->assertNull($own->fresh()->corrected_at);
        $this->assertNull($own->fresh()->voided_at);
        $this->assertSame(0, AuditLog::where('event', 'like', 'attendance.%')->count());
    }

    public function test_a_super_admin_may_change_their_own_entries(): void
    {
        Role::findOrCreate('super-admin', 'web');
        $admin = $this->person('Admin', 'attendance-manage');
        $admin->assignRole('super-admin');
        $own = $this->entry($admin, '2027-03-14 08:00', '2027-03-14 16:00');

        $this->correct($admin, $own, '2027-03-14 09:00', '2027-03-14 16:00')->assertSessionHasNoErrors();
        $this->void($admin, $own)->assertSessionHasNoErrors();
        $this->assertSame('voided', $own->fresh()->status());
    }

    // AC-21

    public function test_without_the_permission_every_route_is_403(): void
    {
        $entry = $this->entry($this->ann, '2027-03-14 08:00', '2027-03-14 16:00');

        $this->list([], $this->ann)->assertForbidden();
        $this->correct($this->ann, $entry, '2027-03-14 09:00', '2027-03-14 16:00')->assertForbidden();
        $this->add($this->ann, $this->ann, '2027-03-13 08:00', '2027-03-13 16:00')->assertForbidden();
        $this->void($this->ann, $entry)->assertForbidden();

        $roster = $this->person('Planner', 'attendance-roster-manage');
        $this->list([], $roster)->assertForbidden();
        $this->assertNull($entry->fresh()->corrected_at);
    }

    public function test_an_entry_of_an_outlet_the_manager_cannot_access_is_403(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet OUT-B', 'is_active' => true]);
        $entry = $this->entry($this->person('Bob', 'attendance-clock', $other), '2027-03-14 08:00', '2027-03-14 16:00', $other);

        $this->correct($this->manager, $entry, '2027-03-14 09:00', '2027-03-14 16:00')->assertForbidden();
        $this->void($this->manager, $entry)->assertForbidden();
        $this->assertNull($entry->fresh()->corrected_at);
        $this->assertNull($entry->fresh()->voided_at);
    }

    public function test_the_page_shows_nothing_without_an_active_outlet(): void
    {
        $nobody = User::factory()->create();
        $nobody->givePermissionTo('attendance-manage');

        $this->list([], $nobody)->assertOk()->assertInertia(fn (Assert $page) => $page->where('outlet', null)->has('entries', 0)->has('staff', 0));
        $this->add($nobody, $this->ann, '2027-03-14 08:00', '2027-03-14 16:00')->assertNotFound();
    }

    // BR-3, BR-4

    public function test_the_time_zone_is_wib_not_the_app_zone(): void
    {
        // 23:30 WIB on the 14th is 16:30 UTC on the 14th; 00:30 WIB on the 15th is 17:30 UTC on the 14th.
        $this->add($this->manager, $this->ann, '2027-03-14 23:30', '2027-03-15 00:30')->assertSessionHasNoErrors();

        $this->assertSame('2027-03-14 16:30:00', AttendanceEntry::sole()->getRawOriginal('clock_in_at'));
        $this->list(['from' => '2027-03-15', 'to' => '2027-03-15'])->assertInertia(fn (Assert $page) => $page->has('entries', 0));
        $this->list(['from' => '2027-03-14', 'to' => '2027-03-14'])->assertInertia(fn (Assert $page) => $page->has('entries', 1)->where('entries.0.date', '2027-03-14'));
    }

    public function test_an_entry_from_before_the_release_corrects_like_any_other(): void
    {
        // No source, reason or correction columns set: the table defaults, as a clock-in wrote it.
        $old = $this->entry($this->ann, '2027-03-14 08:00', '2027-03-14 15:00');

        $this->correct($this->manager, $old, '2027-03-14 08:00', '2027-03-14 16:00')->assertSessionHasNoErrors();
        $this->assertNotNull($old->fresh()->corrected_at);
    }
}
