<?php

namespace Tests\Feature\Expenses;

use App\Models\Outlet;
use App\Models\Profit;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OperatingExpenseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** REQ-013 AC-07, AC-27 to AC-31, AC-34: Biaya harian and Laba bersih on the profit report. */
class ProfitExpenseLineTest extends TestCase
{
    use MakesExpenses, RefreshDatabase;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.timezone' => 'Asia/Jakarta']);
        Carbon::setTestNow('2027-01-15 03:00:00');

        $this->outlet = $this->makeOutlet('OUT-A');
        $this->warehouse = Warehouse::create([
            'outlet_id' => $this->outlet->id, 'code' => 'WH-A1', 'name' => 'WH-A1', 'type' => 'branch',
            'is_active' => true, 'sort_order' => 0,
        ]);
        // No expense permission: the totals belong to the profit report (AC-31).
        $this->user = $this->userWith(['profits-access'], [$this->outlet]);
    }

    public function test_net_profit_subtracts_the_daily_expenses_as_the_list_totals_them(): void
    {
        $this->sale(15000, '2027-01-05');
        $this->expense($this->outlet, 4000, '2027-01-05');
        // Cancelled on the 15th: it stays in the 5th's period and comes back in the 15th's.
        $this->expense($this->outlet, 1000, '2027-01-05', $this->voidedOn('2027-01-15'));

        $day = $this->summary(['start_date' => '2027-01-05', 'end_date' => '2027-01-05']);

        $this->assertSame(['key' => 'operating_expense', 'amount' => 5000, 'failed' => false], $day['cost_lines'][0]);
        $this->assertSame(5000, $day['operating_expense_total']);
        $this->assertSame(10000, $day['net_profit']);
        $this->assertSame(
            app(OperatingExpenseService::class)->netTotal([$this->outlet->id], '2027-01-05', '2027-01-05'),
            $day['operating_expense_total'],
        );

        $later = $this->summary(['start_date' => '2027-01-15', 'end_date' => '2027-01-15']);

        $this->assertSame(-1000, $later['operating_expense_total']);
        $this->assertSame(1000, $later['net_profit']);
    }

    public function test_net_profit_can_be_negative(): void
    {
        $this->expense($this->outlet, 4000, '2027-01-05');

        $this->assertSame(-4000, $this->summary()['net_profit']);
    }

    public function test_without_records_the_line_is_zero_and_net_equals_profit_after_waste(): void
    {
        $this->sale(15000, '2027-01-05');

        $summary = $this->summary();

        $this->assertSame(0, $summary['operating_expense_total']);
        $this->assertSame($summary['profit_after_waste'], $summary['net_profit']);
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
        $this->expense($this->outlet, 4000, '2027-01-05');

        $summary = $this->summary([$filter => $filter === 'warehouse_id' ? $this->warehouse->id : '1']);

        $this->assertSame(['key' => 'operating_expense', 'amount' => null, 'failed' => false], $summary['cost_lines'][0]);
        $this->assertNull($summary['operating_expense_total']);
        $this->assertNull($summary['net_profit']);
    }

    public function test_an_open_period_counts_everything(): void
    {
        $this->expense($this->outlet, 7, '2026-11-30');
        $this->expense($this->outlet, 4000, '2027-01-05');
        $this->expense($this->outlet, 1000, '2026-12-05', $this->voidedOn('2027-01-15'));

        $this->assertSame(4007, $this->summary(['start_date' => '', 'end_date' => ''])['operating_expense_total']);
    }

    public function test_only_the_active_outlets_expenses_count(): void
    {
        $other = $this->makeOutlet('OUT-B');
        $this->user->outlets()->attach($other->id);
        $this->expense($this->outlet, 4000, '2027-01-05');
        $this->expense($other, 9000, '2027-01-05');

        // The report follows its active outlet (the default one).
        $this->assertSame(4000, $this->summary()['operating_expense_total']);
    }

    public function test_the_totals_need_no_expense_permission_but_the_list_does(): void
    {
        $this->expense($this->outlet, 4000, '2027-01-05');

        $this->assertSame(4000, $this->summary()['operating_expense_total']);
        $this->actingAs($this->user)->get(route('expenses.index'))->assertForbidden();
        $this->actingAs($this->userWith([], [$this->outlet]))->get(route('reports.profits.index'))->assertForbidden();
    }

    public function test_the_api_returns_the_same_line_and_hides_it_the_same_way(): void
    {
        $this->expense($this->outlet, 4000, '2027-01-05');
        Sanctum::actingAs($this->user, ['*']);

        $this->getJson('/api/v1/reports/profits?start_date=2027-01-01&end_date=2027-01-10')
            ->assertOk()
            ->assertJsonPath('data.summary.operating_expense_total', 4000)
            ->assertJsonPath('data.summary.net_profit', -4000);

        $this->getJson('/api/v1/reports/profits?invoice=INV')
            ->assertOk()
            ->assertJsonPath('data.summary.operating_expense_total', null)
            ->assertJsonPath('data.summary.net_profit', null);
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
