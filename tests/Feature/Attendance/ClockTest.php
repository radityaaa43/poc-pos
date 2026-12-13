<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceEntry;
use App\Models\AuditLog;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** REQ-015 T1: clock in and out, the 16 hour rule, the lock order, the WIB month and the permission. */
class ClockTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Outlet $outletA;

    private Outlet $outletB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // 08:02 WIB; the app timezone is UTC, so the shown time proves the conversion.
        $this->travelTo(Carbon::parse('2027-03-15 01:02:00', 'UTC'));
        Permission::firstOrCreate(['name' => 'attendance-clock', 'guard_name' => 'web']);
        $this->outletA = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);
        $this->outletB = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $this->staff = $this->staffWith(['attendance-clock']);
    }

    private function staffWith(array $permissions, string $name = 'Sari'): User
    {
        $user = User::factory()->create(['name' => $name, 'locale' => 'id']);
        $user->givePermissionTo($permissions);
        $user->outlets()->attach($this->outletA->id, ['is_default' => true]);
        $user->outlets()->attach($this->outletB->id);

        return $user;
    }

    private function clockIn(?User $user = null)
    {
        return $this->actingAs($user ?? $this->staff)->from(route('profile.edit'))->post(route('attendance.clock-in'));
    }

    private function clockOut(?User $user = null)
    {
        return $this->actingAs($user ?? $this->staff)->from(route('profile.edit'))->post(route('attendance.clock-out'));
    }

    private function entry(array $attributes = []): AttendanceEntry
    {
        return AttendanceEntry::create($attributes + [
            'outlet_id' => $this->outletA->id, 'user_id' => $this->staff->id, 'user_name' => 'Sari',
            'clock_in_at' => now(), 'source' => 'clock',
        ]);
    }

    public function test_clock_in_and_out(): void
    {
        $this->clockIn()->assertSessionHas('attendance', ['type' => 'success', 'message' => 'Absen masuk tercatat pukul 08:02.']);

        $entry = AttendanceEntry::sole();
        $this->assertSame([$this->outletA->id, $this->staff->id, 'Sari', 'clock'], [$entry->outlet_id, $entry->user_id, $entry->user_name, $entry->source]);
        $this->assertSame('2027-03-15 01:02:00', $entry->clock_in_at->toDateTimeString());
        $this->assertSame('open', $entry->status());

        $this->travelTo(Carbon::parse('2027-03-15 03:07:00', 'UTC'));
        $this->clockOut()->assertSessionHas('attendance', ['type' => 'success', 'message' => 'Absen pulang tercatat pukul 10:07. Total 2 jam 5 menit.']);

        $entry->refresh();
        $this->assertSame('2027-03-15 03:07:00', $entry->clock_out_at->toDateTimeString());
        $this->assertSame(['done', 125], [$entry->status(), $entry->minutes()]);
    }

    public function test_second_clock_in_refused(): void
    {
        $this->entry(['outlet_id' => $this->outletB->id, 'clock_in_at' => now()->subHours(2)]);

        $this->clockIn()->assertSessionHas('attendance', ['type' => 'error', 'message' => 'Anda sudah absen masuk di Outlet B sejak 06:02.']);

        $this->assertSame(1, AttendanceEntry::count());
    }

    public function test_missed_after_16_hours(): void
    {
        $this->entry(['clock_in_at' => now()->subHours(16)->addMinute()]);
        $this->clockIn()->assertSessionHas('attendance.type', 'error');
        $this->assertSame(1, AttendanceEntry::count());

        $old = AttendanceEntry::sole();
        $old->update(['clock_in_at' => now()->subHours(16)]);
        $this->assertSame(['missed', null], [$old->fresh()->status(), $old->fresh()->minutes()]);

        $this->clockIn()->assertSessionHas('attendance.type', 'success');

        $this->assertSame(2, AttendanceEntry::count());
        $this->assertSame(['missed', 'open'], AttendanceEntry::orderBy('id')->get()->map->status()->all());
    }

    public function test_clock_out_not_in(): void
    {
        $this->clockOut()->assertSessionHas('attendance', ['type' => 'error', 'message' => 'Anda belum absen masuk.']);

        // A missed entry is not closable here.
        $missed = $this->entry(['clock_in_at' => now()->subHours(17)]);
        $this->clockOut()->assertSessionHas('attendance', ['type' => 'error', 'message' => 'Anda belum absen masuk.']);
        $this->assertNull($missed->fresh()->clock_out_at);
    }

    public function test_clock_out_from_other_outlet(): void
    {
        $entry = $this->entry(['clock_in_at' => now()->subHour()]);

        $this->actingAs($this->staff)->withSession(['active_outlet_id' => $this->outletB->id])
            ->from(route('profile.edit'))->post(route('attendance.clock-out'))
            ->assertSessionHas('attendance.type', 'success');

        $entry->refresh();
        $this->assertNotNull($entry->clock_out_at);
        $this->assertSame($this->outletA->id, $entry->outlet_id);
    }

    public function test_clock_in_uses_the_active_outlet(): void
    {
        $this->actingAs($this->staff)->withSession(['active_outlet_id' => $this->outletB->id])
            ->from(route('profile.edit'))->post(route('attendance.clock-in'));

        $this->assertSame($this->outletB->id, AttendanceEntry::sole()->outlet_id);
    }

    public function test_user_row_read_first(): void
    {
        $this->actingAs($this->staff);
        DB::enableQueryLog();

        $this->from(route('profile.edit'))->post(route('attendance.clock-in'));

        // SQLite renders no `for update`, so assert the order: the users select sits right before the transaction's
        // open-entry select (the last attendance_entries select; the shared props read the open entry earlier).
        $queries = array_column(DB::getQueryLog(), 'query');
        $reads = collect($queries)->keys()->filter(fn ($i) => str_starts_with($queries[$i], 'select') && preg_match('/from [`"]attendance_entries[`"]/', $queries[$i]));
        $this->assertNotEmpty($reads);
        $this->assertMatchesRegularExpression('/from [`"]users[`"]/', $queries[$reads->last() - 1]);
        $this->assertStringStartsWith('select', $queries[$reads->last() - 1]);
    }

    public function test_no_shift_no_audit(): void
    {
        $shift = CashierShift::create([
            'user_id' => $this->staff->id, 'opened_by' => $this->staff->id, 'opened_at' => now(),
            'opening_cash' => 100000, 'expected_cash' => 100000, 'status' => CashierShift::STATUS_OPEN,
        ]);
        $before = $shift->fresh()->getAttributes();
        $audits = AuditLog::count();

        $this->clockIn();
        $this->travelTo(now()->addHour());
        $this->clockOut();

        $this->assertSame(1, CashierShift::count());
        $this->assertSame($before, $shift->fresh()->getAttributes());
        $this->assertSame($audits, AuditLog::count());
    }

    public function test_no_outlet_is_refused(): void
    {
        $this->staff->outlets()->detach();
        Outlet::query()->update(['is_active' => false]);

        $this->clockIn()->assertSessionHas('attendance', ['type' => 'error', 'message' => 'Pilih outlet aktif sebelum absen.']);

        $this->assertSame(0, AttendanceEntry::count());
    }

    public function test_mine_month_is_wib(): void
    {
        // 23:30 WIB on 31 January is 16:30 UTC; 00:10 WIB on 1 February is 17:10 UTC on 31 January.
        $this->entry(['clock_in_at' => Carbon::parse('2027-01-31 23:30:00', 'Asia/Jakarta')->utc()]);
        $this->entry(['clock_in_at' => Carbon::parse('2027-02-01 00:10:00', 'Asia/Jakarta')->utc()]);

        $this->actingAs($this->staff)->get(route('attendance.mine', ['month' => '2027-01']))
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Attendance/Mine')
                ->where('filters.month', '2027-01')->has('entries', 1)
                ->where('entries.0.date', '2027-01-31')->where('entries.0.in', '23:30'));

        $this->actingAs($this->staff)->get(route('attendance.mine', ['month' => '2027-02']))
            ->assertInertia(fn (Assert $page) => $page->has('entries', 1)
                ->where('entries.0.date', '2027-02-01')->where('entries.0.in', '00:10'));

        // Without a month it is this month in WIB (March 2027).
        $this->actingAs($this->staff)->get(route('attendance.mine'))
            ->assertInertia(fn (Assert $page) => $page->where('filters.month', '2027-03')->has('entries', 0));
    }

    public function test_mine_lists_own_entries(): void
    {
        $other = $this->staffWith(['attendance-clock'], 'Budi');
        $first = $this->entry(['clock_in_at' => now()->subHours(5), 'clock_out_at' => now()->subHours(3)]);
        $this->entry(['clock_in_at' => now()->subHours(20), 'clock_out_at' => now()->subHours(18), 'source' => 'manager', 'corrected_at' => now()]);
        $this->entry(['user_id' => $other->id, 'user_name' => 'Budi']);

        $this->actingAs($this->staff)->get(route('attendance.mine'))
            ->assertInertia(fn (Assert $page) => $page->has('entries', 2)
                ->where('entries.0', ['id' => $first->id, 'date' => '2027-03-15', 'outlet' => 'Outlet A', 'in' => '03:02', 'out' => '05:02', 'minutes' => 120, 'status' => 'done', 'corrected' => false, 'added' => false])
                ->where('entries.1.added', true)->where('entries.1.corrected', true)->where('entries.1.date', '2027-03-14'));
    }

    public function test_mine_rejects_a_bad_month(): void
    {
        $this->actingAs($this->staff)->from(route('attendance.mine'))
            ->get(route('attendance.mine', ['month' => 'march']))
            ->assertSessionHasErrors('month');
    }

    public function test_needs_attendance_clock(): void
    {
        $nobody = $this->staffWith([], 'Tanpa');

        $this->clockIn($nobody)->assertForbidden();
        $this->clockOut($nobody)->assertForbidden();
        $this->actingAs($nobody)->get(route('attendance.mine'))->assertForbidden();
        $this->assertSame(0, AttendanceEntry::count());

        $this->actingAs($nobody)->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where('auth.attendance', null));
    }

    public function test_the_shared_prop_carries_the_open_entry(): void
    {
        $this->actingAs($this->staff)->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('auth.attendance', ['open' => null]));

        $this->entry(['outlet_id' => $this->outletB->id, 'clock_in_at' => now()->subHour()]);

        $this->actingAs($this->staff)->get(route('profile.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('auth.attendance', ['open' => ['outlet' => 'Outlet B', 'since' => '07:02']]));
    }

    public function test_entry_survives_user_delete(): void
    {
        $this->clockIn();

        $this->staff->delete();

        $entry = AttendanceEntry::sole();
        $this->assertSame(['Sari', $this->staff->id], [$entry->user_name, $entry->user_id]);
    }
}
