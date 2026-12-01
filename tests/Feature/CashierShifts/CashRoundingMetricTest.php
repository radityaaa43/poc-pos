<?php

namespace Tests\Feature\CashierShifts;

use App\Models\AuditLog;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashRoundingMetricService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** REQ-010 success metrics (#691): cash difference before and after rounding, and outlets using bill rules. */
class CashRoundingMetricTest extends TestCase
{
    use RefreshDatabase;

    private string $originalTimezone;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->originalTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
        $this->travelTo(Carbon::parse('2026-11-15 10:00:00', 'Asia/Jakarta'));

        foreach (['cashier-shifts-access', 'cashier-shifts-force-close', 'outlets-update'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $this->outlet = $this->outletNamed('AAA');
        $this->warehouse = $this->warehouseIn($this->outlet, 'WH-A');
        $this->cashier = $this->userWith(['cashier-shifts-access'], [$this->outlet]);
        Setting::setForOutlet('cash_rounding_unit', '500', $this->outlet);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimezone);
        parent::tearDown();
    }

    public function test_counts_both_periods_over_all_warehouses_of_the_outlet(): void
    {
        $this->switched(0, 500, '2026-11-05 09:00:00');
        $second = $this->warehouseIn($this->outlet, 'WH-A2', active: false);
        $other = $this->warehouseIn($this->outletNamed('BBB'), 'WH-B');

        $this->shift('2026-10-20 21:00:00', -1000);
        $this->shift('2026-10-21 21:00:00', 2001, ['warehouse_id' => $second->id, 'status' => CashierShift::STATUS_FORCE_CLOSED]);
        $this->shift('2026-11-06 21:00:00', 0);
        $this->shift('2026-11-07 21:00:00', -500);

        // None of these counts: no counted cash, still open, before the window, another outlet.
        $this->shift('2026-10-22 21:00:00', null);
        $this->shift('2026-11-08 21:00:00', 700, ['status' => CashierShift::STATUS_OPEN]);
        $this->shift('2026-10-05 23:59:59', 9000);
        $this->shift('2026-11-08 21:00:00', 9000, ['warehouse_id' => $other->id]);

        $summary = $this->summary();

        $this->assertSame('on', $summary['state']);
        $this->assertSame('2026-11-05', $summary['started_on']);
        $this->assertSame(11, $summary['after_days']);
        // (1.000 + 2.001) / 2 = 1.500,5 rounds half up.
        $this->assertSame(['shifts' => 2, 'average_difference' => 1501, 'with_difference' => 2], $summary['before']);
        $this->assertSame(['shifts' => 2, 'average_difference' => 250, 'with_difference' => 1], $summary['after']);
    }

    public function test_a_period_without_a_counted_shift_has_no_figures(): void
    {
        $this->switched(0, 100, '2026-11-05 09:00:00');

        $empty = ['shifts' => 0, 'average_difference' => null, 'with_difference' => null];
        $this->assertSame($empty, $this->summary()['before']);
        $this->assertSame($empty, $this->summary()['after']);
    }

    public function test_the_start_is_the_latest_switch_on_and_a_change_of_unit_is_none(): void
    {
        $this->switched(0, 100, '2026-09-01 09:00:00');
        $this->switched(100, 0, '2026-10-01 09:00:00');
        $this->switched(0, 100, '2026-10-20 09:00:00');
        $this->switched(100, 500, '2026-11-01 09:00:00');

        $this->assertSame('2026-10-20', $this->summary()['started_on']);
    }

    public function test_off_wins_over_an_old_start_and_a_start_without_an_audit_is_unknown(): void
    {
        $this->assertSame(['state' => 'unknown'], $this->summary());

        // Another outlet's switch-on is not this outlet's start.
        $this->switched(0, 500, '2026-11-05 09:00:00', $this->outletNamed('BBB'));
        $this->assertSame(['state' => 'unknown'], $this->summary());

        $this->switched(0, 500, '2026-11-05 09:00:00');
        Setting::setForOutlet('cash_rounding_unit', '0', $this->outlet);
        $this->assertSame(['state' => 'off'], $this->summary());
    }

    public function test_the_after_period_stops_at_thirty_days(): void
    {
        $this->switched(0, 500, '2026-10-06 09:00:00');
        $this->shift('2026-11-04 23:59:59', 100);
        $this->shift('2026-11-05 00:00:00', 100);

        $summary = $this->summary();

        $this->assertSame(30, $summary['after_days']);
        $this->assertSame(1, $summary['after']['shifts']);
    }

    public function test_the_periods_split_at_midnight_wib(): void
    {
        $this->switched(0, 500, '2026-11-05 00:30:00');
        $this->shift('2026-11-04 23:30:00', 100);
        $this->shift('2026-11-05 00:10:00', 200);

        $summary = $this->summary();

        $this->assertSame('2026-11-05', $summary['started_on']);
        $this->assertSame(100, $summary['before']['average_difference']);
        $this->assertSame(200, $summary['after']['average_difference']);
    }

    public function test_a_cashier_counts_only_own_shifts(): void
    {
        $this->outletNamed('BBB'); // with one active outlet a force-close user sees every shift anyway
        $this->switched(0, 500, '2026-11-05 09:00:00');
        $colleague = $this->userWith(['cashier-shifts-access'], [$this->outlet]);
        $this->shift('2026-11-06 21:00:00', 0);
        $this->shift('2026-11-07 21:00:00', 500, ['user_id' => $colleague->id]);

        $this->actingAs($this->cashier)->get(route('cashier-shifts.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cashRoundingMetric.after.shifts', 1)
                ->where('billRuleOutlets', null));

        $manager = $this->userWith(['cashier-shifts-access', 'cashier-shifts-force-close'], [$this->outlet]);

        $this->actingAs($manager)->get(route('cashier-shifts.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cashRoundingMetric.after.shifts', 2)
                ->where('billRuleOutlets', null));
    }

    public function test_bill_rule_outlets_counts_active_accessible_outlets_for_an_outlet_editor(): void
    {
        $plain = $this->outletNamed('BBB');
        $inactive = $this->outletNamed('CCC', active: false);
        $elsewhere = $this->outletNamed('DDD');
        Setting::setForOutlet('service_charge_rate', '5', $this->outlet);
        Setting::setForOutlet('tax_kind', 'pb1', $inactive);
        Setting::setForOutlet('tax_kind', 'pb1', $elsewhere);
        $editor = $this->userWith(['cashier-shifts-access', 'outlets-update'], [$this->outlet, $plain, $inactive]);

        $this->actingAs($editor)->get(route('cashier-shifts.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('billRuleOutlets.using', 1)
                ->where('billRuleOutlets.total', 2));

        Setting::setForOutlet('tax_kind', 'pb1', $plain);

        $this->actingAs($editor)->get(route('cashier-shifts.index'))
            ->assertInertia(fn (Assert $page) => $page->where('billRuleOutlets.using', 2));
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        return app(CashRoundingMetricService::class)->summary(CashierShift::query(), $this->outlet, now('Asia/Jakarta'));
    }

    private function switched(int $from, int $to, string $at, ?Outlet $outlet = null): void
    {
        $outlet ??= $this->outlet;

        AuditLog::create([
            'event' => 'outlet.bill_settings_updated',
            'module' => 'outlets',
            'auditable_type' => $outlet->getMorphClass(),
            'auditable_id' => $outlet->id,
            'description' => 'Outlet bill settings changed',
            'before' => ['cash_rounding_unit' => $from],
            'after' => ['cash_rounding_unit' => $to],
            'created_at' => Carbon::parse($at, 'Asia/Jakarta'),
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function shift(string $closedAt, ?int $difference, array $attributes = []): void
    {
        $closed = Carbon::parse($closedAt, 'Asia/Jakarta');

        CashierShift::create([
            'user_id' => $this->cashier->id,
            'opened_by' => $this->cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'opened_at' => $closed->copy()->subHours(8),
            'closed_at' => $closed,
            'status' => CashierShift::STATUS_CLOSED,
            'opening_cash' => 100000,
            'actual_cash' => $difference === null ? null : 100000 + $difference,
            'cash_difference' => $difference,
            ...$attributes,
        ]);
    }

    private function outletNamed(string $code, bool $active = true): Outlet
    {
        return Outlet::create(['code' => $code, 'name' => "Outlet {$code}", 'is_active' => $active, 'is_sales_enabled' => true]);
    }

    private function warehouseIn(Outlet $outlet, string $code, bool $active = true): Warehouse
    {
        return Warehouse::create([
            'outlet_id' => $outlet->id, 'code' => $code, 'name' => "Gudang {$code}", 'type' => 'branch',
            'is_active' => $active, 'sort_order' => 0,
        ]);
    }

    /**
     * @param  array<int, string>  $permissions
     * @param  array<int, Outlet>  $outlets
     */
    private function userWith(array $permissions, array $outlets): User
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        $user->givePermissionTo($permissions);
        $user->outlets()->attach(collect($outlets)->mapWithKeys(fn (Outlet $outlet, int $index) => [$outlet->id => ['is_default' => $index === 0]])->all());

        return $user;
    }
}
