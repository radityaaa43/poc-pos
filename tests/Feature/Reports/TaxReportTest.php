<?php

namespace Tests\Feature\Reports;

use App\Models\Outlet;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\TaxReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// #454 / REQ-010 T6: the tax report reads stored sale and return columns only.
class TaxReportTest extends TestCase
{
    use RefreshDatabase;

    private const MONTH = '2026-05';

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Permission::firstOrCreate(['name' => 'reports-access', 'guard_name' => 'web']);
        $this->outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);
        $this->warehouse = $this->warehouse($this->outlet, 'WH-A1');
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('reports-access');
        $this->user->outlets()->attach($this->outlet->id, ['is_default' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_shows_base_service_and_tax_per_kind_less_returns(): void
    {
        $ppn = $this->sale(['created_at' => self::MONTH.'-10 10:00:00']);
        $this->sale([
            'created_at' => self::MONTH.'-12 10:00:00', 'grand_total' => 600000,
            'tax_base' => 500000, 'tax_total' => 50000, 'service_charge' => 50000, 'tax_kind' => 'pb1',
        ]);
        $this->completedReturn($ppn, ['total_return_amount' => 111000, 'tax_refunded' => 11000]);

        $report = $this->page()['report'];

        $this->assertSame(
            ['bills' => 1, 'base' => 100000, 'service' => 0, 'tax' => 11000, 'returned_base' => 100000, 'returned_service' => 0,
                'returned_tax' => 11000, 'net_base' => 0, 'net_service' => 0, 'net_tax' => 0],
            $report['ppn'],
        );
        $this->assertSame(
            ['bills' => 1, 'base' => 500000, 'service' => 50000, 'tax' => 50000, 'returned_base' => 0, 'returned_service' => 0,
                'returned_tax' => 0, 'net_base' => 500000, 'net_service' => 50000, 'net_tax' => 50000],
            $report['pb1'],
        );
        $this->assertSame(
            ['bills' => 2, 'base' => 600000, 'service' => 50000, 'tax' => 61000, 'returned_base' => 100000, 'returned_service' => 0,
                'returned_tax' => 11000, 'net_base' => 500000, 'net_service' => 50000, 'net_tax' => 50000],
            $report['total'],
        );
    }

    public function test_tax_base_uses_the_stored_amount_and_old_sales_keep_their_own_row(): void
    {
        // Released: the base is what the tax was computed on (BR-2), not grand_total - tax.
        $this->sale(['created_at' => self::MONTH.'-10 10:00:00', 'grand_total' => 90000, 'tax_base' => 100000, 'tax_total' => 11000]);
        // Before release: no stored base, so the report derives it and keeps it apart.
        $this->sale([
            'created_at' => self::MONTH.'-11 10:00:00', 'grand_total' => 222000, 'tax_base' => null,
            'tax_total' => 22000, 'tax_kind' => null,
        ]);

        $report = $this->page()['report'];

        $this->assertSame(100000, $report['ppn']['base']);
        $this->assertSame(['bills' => 1, 'base' => 200000, 'service' => 0, 'tax' => 22000], array_intersect_key(
            $report['preRelease'], array_flip(['bills', 'base', 'service', 'tax']),
        ));
        $this->assertSame(300000, $report['total']['base']);
    }

    public function test_old_sales_count_as_ppn_so_their_returns_stay_in_the_same_row(): void
    {
        $old = $this->sale([
            'created_at' => self::MONTH.'-10 10:00:00', 'grand_total' => 111000, 'tax_base' => null,
            'tax_total' => 11000, 'tax_kind' => null,
        ]);
        $this->completedReturn($old, ['total_return_amount' => 55500, 'tax_refunded' => 5500]);

        $report = $this->page()['report'];

        $this->assertSame(1, $report['preRelease']['bills']);
        $this->assertSame(50000, $report['preRelease']['returned_base']);
        $this->assertSame(5500, $report['preRelease']['returned_tax']);
        $this->assertSame(0, $report['pb1']['returned_base']);
    }

    public function test_a_pb1_base_drops_shipping_and_a_ppn_base_keeps_it(): void
    {
        // Derived bases only exist before release; the formula still pins both rules.
        $this->sale([
            'created_at' => self::MONTH.'-10 10:00:00', 'grand_total' => 121000, 'tax_base' => null,
            'tax_total' => 11000, 'tax_kind' => null, 'shipping_cost' => 10000,
        ]);
        $this->sale([
            'created_at' => '2026-06-10 10:00:00', 'grand_total' => 610000, 'tax_base' => null,
            'tax_total' => 50000, 'service_charge' => 50000, 'tax_kind' => 'pb1', 'shipping_cost' => 10000,
        ]);

        $this->assertSame(110000, $this->page(['month' => self::MONTH])['report']['preRelease']['base']);
        $this->assertSame(500000, $this->page(['month' => '2026-06'])['report']['preRelease']['base']);
    }

    public function test_only_paid_sales_count(): void
    {
        $this->sale(['created_at' => self::MONTH.'-10 10:00:00']);
        foreach (['unpaid', 'pending', 'failed', 'cancelled'] as $status) {
            $this->sale(['created_at' => self::MONTH.'-11 10:00:00', 'payment_status' => $status]);
        }

        $this->assertSame(1, $this->page()['report']['total']['bills']);
    }

    public function test_a_credit_sale_counts_in_its_sale_month_once_it_is_paid(): void
    {
        $sale = $this->sale(['created_at' => self::MONTH.'-10 10:00:00', 'payment_status' => 'unpaid']);

        $this->assertSame(0, $this->page()['report']['total']['bills']);

        $sale->update(['payment_status' => 'paid']);

        $this->assertSame(1, $this->page()['report']['total']['bills']);
        $this->assertSame(0, $this->page(['month' => '2026-06'])['report']['total']['bills']);
    }

    public function test_month_boundaries_are_wib(): void
    {
        // 2026-04-30 16:59 UTC is 23:59 WIB; 17:00 UTC is 00:00 WIB on 1 May.
        $this->sale(['created_at' => '2026-04-30 16:59:00', 'grand_total' => 10000, 'tax_base' => 10000, 'tax_total' => 0]);
        $this->sale(['created_at' => '2026-04-30 17:00:00', 'grand_total' => 20000, 'tax_base' => 20000, 'tax_total' => 0]);

        $this->assertSame(10000, $this->page(['month' => '2026-04'])['report']['total']['base']);
        $this->assertSame(20000, $this->page(['month' => self::MONTH])['report']['total']['base']);
    }

    public function test_default_month_is_the_current_month_in_wib(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-04-30 18:00:00', 'UTC')); // 00:00 WIB on 1 May

        $props = $this->page(['month' => '']);

        $this->assertSame(self::MONTH, $props['filters']['month']);
    }

    public function test_returns_reduce_the_month_they_are_completed_in(): void
    {
        $sale = $this->sale(['created_at' => '2026-04-10 10:00:00']);
        $this->completedReturn($sale, ['completed_at' => self::MONTH.'-03 09:00:00', 'total_return_amount' => 111000, 'tax_refunded' => 11000]);
        $this->completedReturn($sale, ['completed_at' => '2026-06-03 09:00:00', 'total_return_amount' => 111000, 'tax_refunded' => 11000]);

        $may = $this->page()['report']['total'];
        $this->assertSame(0, $may['bills']);
        $this->assertSame(100000, $may['returned_base']);
        $this->assertSame(11000, $may['returned_tax']);
        $this->assertSame(0, $this->page(['month' => '2026-04'])['report']['total']['returned_base']);
        $this->assertSame(100000, $this->page(['month' => '2026-06'])['report']['total']['returned_base']);
    }

    public function test_return_amount_is_items_plus_the_stored_shares(): void
    {
        $sale = $this->sale(['created_at' => self::MONTH.'-10 10:00:00', 'grand_total' => 166000, 'tax_base' => 150000,
            'tax_total' => 11000, 'service_charge' => 5000]);
        $this->completedReturn($sale, ['total_return_amount' => 111000, 'service_refunded' => 5000, 'tax_refunded' => 11000]);

        $row = $this->page()['report']['ppn'];

        // A stored-ppn base includes the service, so the returned service stays in returned_base: 111000 - 11000.
        $this->assertSame(100000, $row['returned_base']);
        $this->assertSame(5000, $row['returned_service']);
        $this->assertSame(11000, $row['returned_tax']);
    }

    public function test_a_service_sale_returned_in_full_nets_zero(): void
    {
        // The base includes items 100000 + service 5000 = 105000 and the tax is on top.
        $sale = $this->sale(['created_at' => self::MONTH.'-10 10:00:00', 'grand_total' => 116000, 'tax_base' => 105000,
            'tax_total' => 11000, 'service_charge' => 5000]);
        $this->completedReturn($sale, ['total_return_amount' => 116000, 'service_refunded' => 5000, 'tax_refunded' => 11000]);

        $row = $this->page()['report']['ppn'];

        $this->assertSame(0, $row['net_base']);
        $this->assertSame(0, $row['net_service']);
        $this->assertSame(0, $row['net_tax']);
    }

    public function test_an_inclusive_return_nets_the_ppn_inside_its_price(): void
    {
        // A tax-inclusive sale (PPN inside the price) returned in full after #611: the included PPN is in
        // tax_included_refunded, so it leaves returned_base and joins returned_tax. Net base and net tax end at 0.
        $sale = $this->sale(['created_at' => self::MONTH.'-10 10:00:00', 'tax_included' => 11000]);
        $this->completedReturn($sale, ['total_return_amount' => 111000, 'tax_refunded' => 0, 'tax_included_refunded' => 11000]);

        $row = $this->page()['report']['ppn'];

        $this->assertSame(100000, $row['returned_base']);
        $this->assertSame(11000, $row['returned_tax']);
        $this->assertSame(0, $row['net_base']);
        $this->assertSame(0, $row['net_tax']);
        $this->assertSame(0, $this->page()['inclusive_returns']); // the column is set: no warning
    }

    public function test_only_old_inclusive_returns_without_the_column_warn(): void
    {
        // Before #611 an inclusive return has no tax_included_refunded (NULL): it still warns and is not netted.
        $old = $this->sale(['created_at' => self::MONTH.'-10 10:00:00', 'tax_included' => 11000]);
        $this->completedReturn($old, ['total_return_amount' => 111000, 'tax_refunded' => 0]);
        $this->assertSame(1, $this->page()['inclusive_returns']);

        // After #611 the column is set: the new return neither warns nor is left un-netted; one old + one new warns once.
        $new = $this->sale(['created_at' => self::MONTH.'-11 10:00:00', 'tax_included' => 11000]);
        $this->completedReturn($new, ['total_return_amount' => 111000, 'tax_refunded' => 0, 'tax_included_refunded' => 11000]);
        $this->assertSame(1, $this->page()['inclusive_returns']);

        // Another outlet's old return is out of scope and does not enter the count.
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $otherSale = $this->sale(['warehouse' => $this->warehouse($other, 'WH-B1'), 'tax_included' => 11000]);
        $this->completedReturn($otherSale, ['total_return_amount' => 111000, 'tax_refunded' => 0]);
        $this->assertSame(1, $this->page()['inclusive_returns']);
    }

    public function test_a_fully_returned_discounted_sale_leaves_no_discount_in_the_net_base(): void
    {
        // The stored tax_base is pre-discount (100000); the return gave items back minus a 2000 manual discount,
        // so the discount must be added back on the stored-ppn row or net_base would wrongly stay at 2000.
        $sale = $this->sale(['created_at' => self::MONTH.'-10 10:00:00', 'tax_base' => 100000, 'tax_total' => 11000]);
        $this->completedReturn($sale, ['total_return_amount' => 109000, 'tax_refunded' => 11000, 'discount_deducted' => 2000]);

        $row = $this->page()['report']['ppn'];

        $this->assertSame(0, $row['net_base']);
        $this->assertSame(0, $row['net_tax']);
    }

    public function test_a_pre_release_return_subtracts_its_stored_base_and_tax(): void
    {
        $old = $this->sale(['created_at' => self::MONTH.'-10 10:00:00', 'grand_total' => 111000, 'tax_base' => null,
            'tax_total' => 11000, 'tax_kind' => null]);
        $this->completedReturn($old, ['total_return_amount' => 111000, 'tax_refunded' => 11000]);

        $row = $this->page()['report']['preRelease'];

        $this->assertSame(100000, $row['returned_base']);
        $this->assertSame(11000, $row['returned_tax']);
        $this->assertSame(0, $row['net_base']);
    }

    public function test_return_of_an_unpaid_sale_is_ignored(): void
    {
        $sale = $this->sale(['created_at' => self::MONTH.'-10 10:00:00', 'payment_status' => 'unpaid']);
        $this->completedReturn($sale, ['total_return_amount' => 111000, 'tax_refunded' => 11000]);

        $report = $this->page();

        $this->assertSame(0, $report['report']['total']['returned_base']);
        $this->assertTrue($report['empty']);
    }

    public function test_net_can_be_negative(): void
    {
        $sale = $this->sale(['created_at' => '2026-04-10 10:00:00']);
        $this->completedReturn($sale, ['completed_at' => self::MONTH.'-03 09:00:00', 'total_return_amount' => 111000, 'tax_refunded' => 11000]);

        $report = $this->page();

        $this->assertSame(-100000, $report['report']['total']['net_base']);
        $this->assertSame(-11000, $report['report']['total']['net_tax']);
        $this->assertFalse($report['empty']);
    }

    public function test_outlet_scope_includes_all_its_warehouses_and_nothing_else(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $this->sale(['warehouse' => $this->warehouse($this->outlet, 'WH-A2'), 'grand_total' => 20000, 'tax_base' => 20000, 'tax_total' => 0]);
        $this->sale(['warehouse' => $this->warehouse($other, 'WH-B1'), 'grand_total' => 40000, 'tax_base' => 40000, 'tax_total' => 0]);

        $this->assertSame(20000, $this->page(['outlet_id' => $this->outlet->id])['report']['total']['base']);
    }

    public function test_outlet_without_access_is_refused(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);

        $this->actingAs($this->user)
            ->getJson(route('reports.tax.index', ['outlet_id' => $other->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('outlet_id');
    }

    public function test_permission_is_required(): void
    {
        $this->get(route('reports.tax.index'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())
            ->get(route('reports.tax.index'))
            ->assertForbidden();
    }

    public function test_invalid_month_is_refused_and_a_future_month_is_empty(): void
    {
        $this->actingAs($this->user)
            ->getJson(route('reports.tax.index', ['month' => '2026-13']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('month');

        $report = $this->page(['month' => '2099-01']);

        $this->assertSame('2099-01', $report['filters']['month']);
        $this->assertSame(0, $report['report']['total']['base']);
        $this->assertTrue($report['empty']);
    }

    public function test_a_setting_change_does_not_move_a_past_month(): void
    {
        $this->sale(['created_at' => self::MONTH.'-10 10:00:00']);
        $before = $this->page();

        Setting::setForOutlet('tax_kind', 'pb1', $this->outlet);
        Setting::setForOutlet('pb1_rate', 20, $this->outlet);

        $this->assertSame($before['report'], $this->page()['report']);
    }

    public function test_empty_month_returns_zeros(): void
    {
        $report = $this->page(['month' => '2026-06']);

        $this->assertTrue($report['empty']);
        $this->assertSame(0, $report['report']['ppn']['bills']);
        $this->assertSame(0, $report['report']['pb1']['bills']);
        $this->assertSame(0, $report['report']['total']['net_tax']);
    }

    public function test_report_is_three_aggregate_queries_and_writes_nothing(): void
    {
        $this->sale();
        $this->sale(['created_at' => '2026-04-10 10:00:00']);
        DB::flushQueryLog();
        DB::enableQueryLog();

        app(TaxReportService::class)->build(
            [$this->warehouse->id],
            Carbon::parse(self::MONTH.'-01 00:00:00'),
            Carbon::parse('2026-06-01 00:00:00'),
        );

        $queries = array_map(fn ($query) => strtolower($query['query']), DB::getQueryLog());
        $this->assertCount(3, $queries);
        foreach ($queries as $sql) {
            $this->assertStringStartsWith('select', $sql);
        }
    }

    /** The report props as the page receives them. */
    private function page(array $query = []): array
    {
        $query += ['month' => self::MONTH];
        $props = [];
        $this->actingAs($this->user)
            ->get(route('reports.tax.index', $query))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    private function sale(array $o = []): Transaction
    {
        $o += [
            'warehouse' => $this->warehouse, 'created_at' => self::MONTH.'-10 10:00:00',
            'grand_total' => 111000, 'tax_base' => 100000, 'tax_total' => 11000, 'service_charge' => 0,
            'tax_kind' => 'ppn', 'shipping_cost' => 0, 'payment_status' => 'paid', 'tax_included' => 0,
        ];
        $transaction = Transaction::create([
            'cashier_id' => $this->user->id,
            'warehouse_id' => $o['warehouse']->id,
            'invoice' => 'INV-'.uniqid(),
            'cash' => 0, 'change' => 0, 'discount' => 0,
            'shipping_cost' => $o['shipping_cost'],
            'grand_total' => $o['grand_total'],
            'payment_method' => 'cash',
            'payment_status' => $o['payment_status'],
            'tax_rate' => 11,
            'tax_total' => $o['tax_total'],
            'service_charge' => $o['service_charge'],
            'tax_kind' => $o['tax_kind'],
            'tax_base' => $o['tax_base'],
            'tax_included' => $o['tax_included'],
        ]);
        $transaction->forceFill(['created_at' => $o['created_at'], 'updated_at' => $o['created_at']])->save();

        return $transaction;
    }

    private function completedReturn(Transaction $sale, array $o = []): SalesReturn
    {
        $o += [
            'completed_at' => self::MONTH.'-20 12:00:00', 'status' => 'completed',
            'total_return_amount' => 111000, 'service_refunded' => 0, 'tax_refunded' => 11000, 'tax_included_refunded' => null,
        ];
        $return = SalesReturn::create([
            'code' => 'SR-'.uniqid(),
            'transaction_id' => $sale->id,
            'warehouse_id' => $sale->warehouse_id,
            'status' => $o['status'],
            'total_return_amount' => $o['total_return_amount'],
            'discount_deducted' => $o['discount_deducted'] ?? 0,
            'service_refunded' => $o['service_refunded'],
            'tax_refunded' => $o['tax_refunded'],
            'tax_included_refunded' => $o['tax_included_refunded'],
        ]);
        $return->forceFill(['completed_at' => $o['completed_at']])->save();

        return $return;
    }

    private function warehouse(Outlet $outlet, string $code): Warehouse
    {
        return Warehouse::create([
            'outlet_id' => $outlet->id, 'code' => $code, 'name' => $code, 'type' => 'branch', 'is_active' => true, 'sort_order' => 0,
        ]);
    }
}
