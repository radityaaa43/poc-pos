<?php

namespace Tests\Feature\FixedCosts;

use App\Models\FixedCost;
use App\Models\Outlet;
use App\Models\Profit;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** REQ-013 AC-12, AC-27, AC-28, AC-34: Biaya tetap and Laba bersih on the profit report. */
class FixedCostReportTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Permission::firstOrCreate(['name' => 'profits-access', 'guard_name' => 'web']);
        $this->outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);
        $this->warehouse = Warehouse::create([
            'outlet_id' => $this->outlet->id, 'code' => 'WH-A1', 'name' => 'WH-A1', 'type' => 'branch',
            'is_active' => true, 'sort_order' => 0,
        ]);
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('profits-access');
        $this->user->outlets()->attach($this->outlet->id, ['is_default' => true]);
    }

    public function test_the_report_subtracts_the_fixed_cost_from_profit_after_waste(): void
    {
        $this->rent(3_100_000);
        $this->sale(1_500_000, '2027-01-05');

        $summary = $this->summary();

        $this->assertSame(['operating_expense', 'fixed_cost', 'payment_fee'], array_column($summary['cost_lines'], 'key'));
        $this->assertSame(['key' => 'operating_expense', 'amount' => 0, 'failed' => false], $summary['cost_lines'][0]);
        $this->assertSame(['key' => 'fixed_cost', 'amount' => 1_000_000, 'failed' => false], $summary['cost_lines'][1]);
        $this->assertSame(1_000_000, $summary['fixed_cost_total']);
        $this->assertSame(500_000, $summary['net_profit']);
    }

    public function test_net_profit_can_be_negative(): void
    {
        $this->rent(3_100_000);

        $this->assertSame(-1_000_000, $this->summary()['net_profit']);
    }

    public function test_without_a_fixed_cost_the_line_is_zero_and_net_equals_profit_after_waste(): void
    {
        $this->sale(1_500_000, '2027-01-05');

        $summary = $this->summary();

        $this->assertSame(0, $summary['fixed_cost_total']);
        $this->assertSame(1_500_000, $summary['profit_after_waste']);
        $this->assertSame(1_500_000, $summary['net_profit']);
    }

    public function test_a_period_before_the_start_month_is_not_backfilled(): void
    {
        $this->rent(3_100_000);

        $summary = $this->summary(['start_date' => '2026-12-01', 'end_date' => '2026-12-31']);

        $this->assertSame(0, $summary['fixed_cost_total']);
        $this->assertSame(0, $summary['net_profit']);
    }

    /** @return array<string, array{string}> */
    public static function hidingFilters(): array
    {
        return [
            'invoice' => ['invoice'],
            'cashier' => ['cashier_id'],
            'customer' => ['customer_id'],
            'warehouse' => ['warehouse_id'],
        ];
    }

    #[DataProvider('hidingFilters')]
    public function test_a_filter_hides_the_line_and_net_profit(string $filter): void
    {
        $this->rent(3_100_000);

        $summary = $this->summary([$filter => $filter === 'warehouse_id' ? $this->warehouse->id : '1']);

        $this->assertSame(['operating_expense', 'fixed_cost', 'payment_fee'], array_column($summary['cost_lines'], 'key'));
        $this->assertSame(['key' => 'operating_expense', 'amount' => null, 'failed' => false], $summary['cost_lines'][0]);
        $this->assertSame(['key' => 'fixed_cost', 'amount' => null, 'failed' => false], $summary['cost_lines'][1]);
        $this->assertNull($summary['fixed_cost_total']);
        $this->assertNull($summary['net_profit']);
    }

    public function test_another_outlets_cost_is_not_counted(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $this->user->outlets()->attach($other->id);
        $this->rent(3_100_000);
        $this->rent(9_300_000, $other->id);

        // The page follows its active outlet (the default one).
        $this->assertSame(1_000_000, $this->summary()['fixed_cost_total']);
    }

    public function test_a_deactivated_outlets_cost_returns_when_it_is_reactivated(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $this->user->outlets()->attach($other->id);
        $this->rent(3_100_000);

        $this->outlet->update(['is_active' => false]);
        $this->assertSame(0, $this->summary()['fixed_cost_total']);

        $this->outlet->update(['is_active' => true]);
        $this->assertSame(1_000_000, $this->summary()['fixed_cost_total']);
    }

    public function test_the_api_returns_the_same_line(): void
    {
        $this->rent(3_100_000);
        Sanctum::actingAs($this->user, ['*']);

        $this->getJson('/api/v1/reports/profits?start_date=2027-01-01&end_date=2027-01-10')
            ->assertOk()
            ->assertJsonPath('data.summary.fixed_cost_total', 1_000_000)
            ->assertJsonPath('data.summary.cost_lines.1.amount', 1_000_000)
            ->assertJsonPath('data.summary.net_profit', -1_000_000);
    }

    public function test_the_report_reads_the_fixed_costs_once(): void
    {
        $this->rent(3_100_000);
        $this->rent(310_000);
        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            $reads += str_contains($query->sql, 'fixed_costs') ? 1 : 0;
        });

        $this->summary();

        $this->assertSame(1, $reads);
    }

    private function rent(int $amount, ?int $outletId = null): FixedCost
    {
        return FixedCost::factory()->create([
            'outlet_id' => $outletId ?? $this->outlet->id, 'monthly_amount' => $amount, 'start_month' => '2027-01-01',
        ]);
    }

    /** The summary the page receives, for 1 to 10 January 2027 unless the query says otherwise. */
    private function summary(array $query = []): array
    {
        $query += ['start_date' => '2027-01-01', 'end_date' => '2027-01-10'];
        $props = [];
        $this->actingAs($this->user)
            ->get(route('reports.profits.index', $query))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props['summary'];
    }

    private function sale(int $profit, string $day): void
    {
        $transaction = Transaction::create([
            'cashier_id' => $this->user->id, 'warehouse_id' => $this->warehouse->id, 'invoice' => 'INV-'.uniqid(),
            'cash' => 0, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'grand_total' => $profit * 2,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $transaction->forceFill(['created_at' => $day.' 10:00:00'])->save();
        Profit::create(['transaction_id' => $transaction->id, 'total' => $profit]);
    }
}
