<?php

namespace Tests\Feature\Attendance;

use App\Http\Middleware\EnsureApiStepUp;
use App\Models\AttendanceEntry;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** REQ-015 BR-5: an outlet with attendance is deactivated, never deleted. */
class OutletDeleteAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private const ATTENDANCE_ONLY = 'Outlet ini punya data absensi dan tidak bisa dihapus.';

    private const TODAYS_MESSAGE = 'Outlet yang sudah digunakan tidak dapat dihapus. Nonaktifkan outlet sebagai gantinya.';

    private User $admin;

    private Outlet $outlet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Permission::firstOrCreate(['name' => 'outlets-delete', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['locale' => 'id']);
        $this->admin->givePermissionTo('outlets-delete');
        $this->outlet = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $this->admin->outlets()->attach($this->outlet->id);
    }

    private function attendance(): void
    {
        AttendanceEntry::create([
            'outlet_id' => $this->outlet->id, 'user_id' => 999, 'user_name' => 'Sari',
            'clock_in_at' => now()->subHour(), 'clock_out_at' => now(), 'source' => 'clock',
        ]);
    }

    private function destroy()
    {
        return $this->withSession($this->recentlyConfirmedSession())->actingAs($this->admin)
            ->delete(route('settings.outlets.destroy', $this->outlet));
    }

    public function test_attendance_only_gets_the_attendance_message(): void
    {
        $this->attendance();

        $this->destroy()->assertSessionHas('error', self::ATTENDANCE_ONLY);

        $this->assertModelExists($this->outlet);

        // The API refuses it too, in the same words.
        Sanctum::actingAs($this->admin, ['*']);
        $this->withoutMiddleware(EnsureApiStepUp::class)
            ->deleteJson(route('api.settings.outlets.destroy', $this->outlet))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['outlet' => self::ATTENDANCE_ONLY]);
        $this->assertModelExists($this->outlet);
    }

    public function test_attendance_and_sales_keeps_todays_message(): void
    {
        $this->attendance();
        $warehouse = Warehouse::create([
            'outlet_id' => $this->outlet->id, 'code' => 'WH-B1', 'name' => 'WH-B1', 'type' => 'branch',
            'is_active' => true, 'sort_order' => 0,
        ]);
        CashierShift::create([
            'user_id' => $this->admin->id, 'warehouse_id' => $warehouse->id, 'opened_by' => $this->admin->id,
            'opened_at' => now(), 'opening_cash' => 0, 'expected_cash' => 0, 'status' => CashierShift::STATUS_OPEN,
        ]);

        $this->destroy()->assertSessionHas('error', self::TODAYS_MESSAGE);

        $this->assertModelExists($this->outlet);
    }

    public function test_without_attendance_the_outlet_is_deleted(): void
    {
        $this->destroy()->assertSessionHas('success', 'Outlet berhasil dihapus.');

        $this->assertModelMissing($this->outlet);
    }
}
