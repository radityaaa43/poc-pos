<?php

namespace Tests\Feature\Reports;

use App\Models\CashierShift;
use App\Models\CreditApprovalRequest;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CreditExceptionReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** #543: the read-only credit exception report (REQ-007 exception metric, BR-1..BR-3). */
class CreditExceptionReportTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $user;

    private Customer $customer;

    private User $cashier;

    private User $approver;

    private CashierShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Permission::firstOrCreate(['name' => 'receivables-access', 'guard_name' => 'web']);
        $this->outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);
        $this->warehouse = Warehouse::create([
            'outlet_id' => $this->outlet->id, 'code' => 'WH-A', 'name' => 'Gudang A', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0,
        ]);
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('receivables-access');
        $this->user->outlets()->attach($this->outlet->id, ['is_default' => true]);
        $this->cashier = User::factory()->create(['name' => 'Kasir']);
        $this->approver = User::factory()->create(['name' => 'Manajer']);
        $this->customer = Customer::create(['name' => 'Budi', 'no_telp' => '628001', 'address' => 'Jl. Satu']);
        $this->shift = CashierShift::create([
            'user_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id, 'opened_by' => $this->cashier->id,
            'opened_at' => now(), 'status' => 'open',
        ]);
    }

    public function test_approved_exceptions_are_listed_newest_first_with_every_column(): void
    {
        $this->creditRequest(['decided_at' => Carbon::parse('2026-11-05 09:00:00'), 'amount' => 200000]);
        $this->creditRequest(['decided_at' => Carbon::parse('2026-11-20 15:00:00'), 'amount' => 300000]);

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['month' => '2026-11']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Reports/CreditExceptions')
                ->where('filters.month', '2026-11')
                ->where('count', 2)
                ->has('exceptions.data', 2)
                ->where('exceptions.data.0.customer', 'Budi')
                ->where('exceptions.data.0.amount', 300000)
                ->where('exceptions.data.0.remaining_limit', 100000)
                ->where('exceptions.data.0.over_by', 200000)
                ->where('exceptions.data.0.overdue', false)
                ->where('exceptions.data.0.approver', 'Manajer')
                ->where('exceptions.data.0.cashier', 'Kasir')
                ->where('exceptions.data.0.reason', 'Pelanggan lama')
                ->where('exceptions.data.1.amount', 200000));
    }

    public function test_only_approved_requests_are_listed_and_counted(): void
    {
        $this->creditRequest(['decided_at' => null, 'status' => CreditApprovalRequest::PENDING, 'decided_by' => null, 'decision_reason' => null]);
        $this->creditRequest(['decided_at' => Carbon::parse('2026-11-04 10:00:00'), 'status' => CreditApprovalRequest::DENIED]);
        $this->creditRequest(['decided_at' => Carbon::parse('2026-11-10 10:00:00')]);

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['month' => '2026-11']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('count', 1)
                ->has('exceptions.data', 1)
                ->where('exceptions.data.0.amount', 300000));
    }

    public function test_another_outlets_exceptions_are_not_listed(): void
    {
        $otherOutlet = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $otherWarehouse = Warehouse::create([
            'outlet_id' => $otherOutlet->id, 'code' => 'WH-B', 'name' => 'Gudang B', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0,
        ]);
        $otherCustomer = Customer::create(['name' => 'Orang Lain', 'no_telp' => '628002', 'address' => 'Jl. Dua']);
        $this->creditRequest(['warehouse_id' => $otherWarehouse->id, 'customer_id' => $otherCustomer->id]);
        $this->creditRequest();

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['month' => '2026-11']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('count', 1)
                ->has('exceptions.data', 1)
                ->where('exceptions.data.0.customer', 'Budi')
                ->has('outlets', 1));
    }

    public function test_foreign_outlet_id_is_refused(): void
    {
        $otherOutlet = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['outlet_id' => $otherOutlet->id]))
            ->assertRedirect()
            ->assertSessionHasErrors('outlet_id');
    }

    public function test_user_without_receivables_access_gets_403(): void
    {
        $intruder = User::factory()->create();

        $this->actingAs($intruder)
            ->get(route('credit-exceptions.index'))
            ->assertForbidden();
    }

    public function test_payload_and_customer_npwp_are_not_sent(): void
    {
        $this->creditRequest(['payload' => ['customer_npwp' => '01.234.567.8-901.000', 'note' => 'rahasia']]);

        $response = $this->actingAs($this->user)->get(route('credit-exceptions.index', ['month' => '2026-11']));

        $response->assertInertia(fn (Assert $page) => $page
            ->missing('exceptions.data.0.payload')
            ->missing('exceptions.data.0.customer_npwp'));
        $response->assertDontSee('01.234.567.8-901.000');
    }

    public function test_month_edges_follow_the_app_timezone(): void
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->creditRequest(['decided_at' => Carbon::parse('2026-11-30 23:59:59', 'Asia/Jakarta')]);
        $this->creditRequest(['decided_at' => Carbon::parse('2026-12-01 00:00:00', 'Asia/Jakarta')]);

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['month' => '2026-11']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('count', 1)
                ->where('exceptions.data.0.date', fn (string $date) => str_starts_with($date, '2026-11-30T23:59:59')));
    }

    public function test_empty_month_returns_zero(): void
    {
        $this->creditRequest(['decided_at' => Carbon::parse('2026-11-10 10:00:00')]);

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['month' => '2026-10']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('count', 0)
                ->has('exceptions.data', 0));
    }

    public function test_bad_month_is_rejected(): void
    {
        foreach (['2026-13', 'abc'] as $month) {
            $this->actingAs($this->user)
                ->get(route('credit-exceptions.index', ['month' => $month]))
                ->assertRedirect()
                ->assertSessionHasErrors('month');
        }
    }

    public function test_over_by_and_overdue_flags(): void
    {
        $this->creditRequest(['decided_at' => Carbon::parse('2026-11-20 10:00:00'), 'reason_code' => 'credit_limit_exceeded', 'amount' => 300000, 'remaining_limit' => 100000]);
        $this->creditRequest(['decided_at' => Carbon::parse('2026-11-10 10:00:00'), 'reason_code' => 'credit_overdue', 'amount' => 50000, 'remaining_limit' => 100000]);
        // The edge case: no limit left, so the whole amount is over it.
        $this->creditRequest(['decided_at' => Carbon::parse('2026-11-05 10:00:00'), 'reason_code' => 'credit_limit_exceeded', 'amount' => 150000, 'remaining_limit' => 0]);

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['month' => '2026-11']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('exceptions.data.0.over_by', 200000)
                ->where('exceptions.data.0.overdue', false)
                ->where('exceptions.data.1.over_by', null)
                ->where('exceptions.data.1.overdue', true)
                ->where('exceptions.data.2.over_by', 150000)
                ->where('exceptions.data.2.overdue', false));
    }

    public function test_missing_approver_renders(): void
    {
        $this->creditRequest(['decided_by' => null]);

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['month' => '2026-11']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('count', 1)
                ->where('exceptions.data.0.approver', null));
    }

    public function test_default_outlet_is_the_active_one(): void
    {
        $otherOutlet = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $this->user->outlets()->attach($otherOutlet->id, ['is_default' => false]);

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.outlet_id', $this->outlet->id)
                ->has('outlets', 2));
    }

    public function test_pagination_keeps_the_month_count(): void
    {
        foreach (range(1, 25) as $i) {
            $this->creditRequest(['decided_at' => Carbon::parse('2026-11-10 10:00:00')]);
        }

        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['month' => '2026-11']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('count', 25)
                ->where('exceptions.total', 25)
                ->where('exceptions.last_page', 2)
                ->has('exceptions.data', 20));

        // Page 2 keeps its filters in the pager links (withQueryString), so the next page is still that month and outlet.
        $this->actingAs($this->user)
            ->get(route('credit-exceptions.index', ['month' => '2026-11', 'outlet_id' => $this->outlet->id, 'page' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.month', '2026-11')
                ->where('filters.outlet_id', $this->outlet->id)
                ->where('count', 25)
                ->where('exceptions.current_page', 2)
                ->where('exceptions.total', 25)
                ->has('exceptions.data', 5)
                ->where('exceptions.data.0.customer', 'Budi'));
    }

    public function test_query_count_does_not_grow_with_rows(): void
    {
        $this->creditRequest();
        $from = Carbon::parse('2026-11-01 00:00:00');
        $to = Carbon::parse('2026-11-30 23:59:59');
        $service = app(CreditExceptionReportService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service->forMonth([$this->warehouse->id], $from, $to, 20);
        $oneRow = count(DB::getQueryLog());

        foreach (range(1, 5) as $i) {
            $this->creditRequest();
        }
        DB::flushQueryLog();
        $service->forMonth([$this->warehouse->id], $from, $to, 20);
        $sixRows = count(DB::getQueryLog());

        $this->assertSame($oneRow, $sixRows);
    }

    private function creditRequest(array $overrides = []): CreditApprovalRequest
    {
        return CreditApprovalRequest::create($overrides + [
            'customer_id' => $this->customer->id,
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $this->shift->id,
            'warehouse_id' => $this->warehouse->id,
            'hold_id' => 'HOLD-'.uniqid(),
            'amount' => 300000,
            'reason_code' => 'credit_limit_exceeded',
            'remaining_limit' => 100000,
            'payload' => ['customer_npwp' => '01.234.567.8-901.000', 'note' => 'x'],
            'status' => CreditApprovalRequest::APPROVED,
            'decided_by' => $this->approver->id,
            'decided_at' => Carbon::parse('2026-11-10 10:00:00'),
            'decision_reason' => 'Pelanggan lama',
        ]);
    }
}
