<?php

namespace Tests\Feature\Reports;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Modifiers\ModifierSaleTestCase;

// REQ-008 success metrics (#609): BR-1 "Pemakaian" and BR-2 "Nilai baris" on the modifier report.
class ModifierMetricsReportTest extends ModifierSaleTestCase
{
    private Product $plain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cashier->givePermissionTo('reports-access');
        // The menu got its modifiers on 2026-04-01 (the stored wall-time string, the same in UTC and WIB).
        DB::table('product_modifier_group')->where('product_id', $this->menu->id)->update([
            'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-04-01 09:00:00',
        ]);
        $this->plain = $this->product('Teh', 15000, 50);
    }

    // BR-1: a line of a menu with modifiers counts in the denominator, a paid option in the numerator.
    public function test_usage_counts_the_denominator_and_the_paid_lines(): void
    {
        $this->line('2026-05-10', 5000);
        $this->line('2026-05-11', 0);
        $this->line('2026-05-12', 0);
        $this->line('2026-05-13', 0, $this->plain); // no modifier groups ever: not counted

        $this->assertSame([['2026-05', 3, 1]], $this->usage(['start_date' => '2026-05-01', 'end_date' => '2026-05-31']));
    }

    // BR-6/A1: an undated link counts the line when the menu still has a link today.
    public function test_usage_counts_a_line_of_a_menu_whose_link_has_no_date(): void
    {
        $group = $this->menu->modifierGroups()->firstOrFail();
        $this->menu->modifierGroups()->updateExistingPivot($group->id, ['created_at' => null, 'updated_at' => null]);
        $this->line('2026-05-10', 0);

        $this->assertSame([['2026-05', 1, 0]], $this->usage(['start_date' => '2026-05-01', 'end_date' => '2026-05-31']));
    }

    // §8 row 2/3: a month without lines keeps its row; an outlet without modifier menus has none.
    public function test_months_without_lines_and_an_outlet_without_modifier_menus(): void
    {
        $this->line('2026-05-10', 5000);

        $this->assertSame([
            ['2026-05', 1, 1],
            ['2026-06', 0, 0],
            ['2026-07', 0, 0],
        ], $this->usage(['start_date' => '2026-05-05', 'end_date' => '2026-07-20']));
    }

    // BR-3: with no modifier line at all, both metrics report no menu and no average.
    public function test_an_outlet_without_modifier_sales(): void
    {
        $props = $this->props([]);

        $this->assertSame([], $props['lineValue']['menus']);
        $this->assertSame(['lines' => 0, 'average' => null], $props['lineValue']['total']['before']);
        $this->assertSame(['lines' => 0, 'average' => null], $props['lineValue']['total']['after']);
        $this->assertNotEmpty($props['usage']);
        $this->assertSame(0, array_sum(array_column($props['usage'], 'total')));
    }

    // §8 row 4: another outlet's lines never reach the numbers.
    public function test_is_scoped_to_the_active_outlet(): void
    {
        $other = Outlet::create(['code' => 'O2', 'name' => 'Outlet 2', 'is_active' => true, 'is_sales_enabled' => true]);
        $warehouse = Warehouse::create(['code' => 'W2', 'name' => 'Gudang 2', 'status' => 'active', 'outlet_id' => $other->id]);
        $this->line('2026-05-10', 5000);
        $foreign = $this->line('2026-05-11', 5000);
        $foreign->update(['warehouse_id' => $warehouse->id]);

        $this->assertSame([['2026-05', 1, 1]], $this->usage(['start_date' => '2026-05-01', 'end_date' => '2026-05-31']));

        $owner = User::where('email', 'arya@gmail.com')->firstOrFail();
        $owner->markEmailAsVerified();
        $this->actingAs($owner)->withSession(['active_outlet_id' => $other->id]);
        $this->assertSame([['2026-05', 1, 1]], $this->usage(['start_date' => '2026-05-01', 'end_date' => '2026-05-31']));
    }

    // §8 row 5: a fully returned line drops out; a partly returned line counts at price - returned value.
    public function test_net_of_returns(): void
    {
        Carbon::setTestNow('2026-04-20 10:00:00');
        $full = $this->sale('2026-04-05');
        $this->detail($full, 20000, 0, 2);
        $partial = $this->sale('2026-04-06');
        $this->detail($partial, 20000, 0, 2);
        $this->returnOf($full, 2, 20000);
        $this->returnOf($partial, 1, 10000);

        $props = $this->props(['start_date' => '2026-04-01', 'end_date' => '2026-04-30']);
        // One line left (the partly returned one) at 20.000 - 10.000.
        $this->assertSame(['lines' => 1, 'average' => 10000], $props['lineValue']['total']['after']);
        // BR-4 for BR-1 too: the fully returned line is not counted in the usage denominator.
        $this->assertSame([['2026-04', 1, 0]], $this->usage(['start_date' => '2026-04-01', 'end_date' => '2026-04-30']));
    }

    // BR-2 follows the outlet filter only: a date filter narrows usage, never the fixed 30-day windows.
    public function test_line_value_ignores_the_date_filter(): void
    {
        Carbon::setTestNow('2026-04-20 10:00:00');
        $this->detail($this->sale('2026-04-02'), 25000, 0, 1);

        $props = $this->props(['start_date' => '2099-01-01', 'end_date' => '2099-12-31']);

        $this->assertSame(['lines' => 1, 'average' => 25000], $props['lineValue']['total']['after']);
        $this->assertSame(0, array_sum(array_column($props['usage'], 'total')));
    }

    // §8 row 6: cancelled, failed and unpaid non-credit sales are not counted.
    public function test_skips_cancelled_and_unpaid_sales(): void
    {
        foreach (['failed', 'expired', 'unpaid'] as $status) {
            $this->line('2026-05-10', 5000)->update(['payment_status' => $status]);
        }
        $this->line('2026-05-11', 0)->update(['payment_status' => 'paid']);

        $this->assertSame([['2026-05', 1, 0]], $this->usage(['start_date' => '2026-05-01', 'end_date' => '2026-05-31']));
    }

    // §8 row 7/8: a free default option is in the denominator, not the numerator; a line with no option too.
    public function test_counts_only_paid_options(): void
    {
        $free = $this->sale('2026-05-10');
        $this->detail($free, 20000, 0, 1);
        $paid = $this->sale('2026-05-11');
        $this->detail($paid, 20000, 5000, 1);

        $this->assertSame([['2026-05', 2, 1]], $this->usage(['start_date' => '2026-05-01', 'end_date' => '2026-05-31']));
    }

    // §8 row 9: an undated link is left out of BR-2.
    public function test_ignores_menus_without_a_set_up_date(): void
    {
        Carbon::setTestNow('2026-04-20 10:00:00');
        DB::table('product_modifier_group')->where('product_id', $this->menu->id)->update(['created_at' => null]);
        $this->line('2026-04-02', 5000);

        $this->assertSame([], $this->props([])['lineValue']['menus']);
    }

    // §8 row 10: D-30..D-1 is "before", D..D+29 is "after"; D-31 and D+30 are outside.
    public function test_thirty_day_windows_are_whole_days(): void
    {
        Carbon::setTestNow('2026-05-20 10:00:00');
        foreach (['2026-03-02' => 20000, '2026-03-20' => 20000] as $day => $price) {
            $this->detail($this->sale($day), $price, 0, 1);
        }
        foreach (['2026-04-01' => 25000, '2026-04-10' => 25000] as $day => $price) {
            $this->detail($this->sale($day), $price, 0, 1);
        }
        // Outside: the day before the before-window and the day after the after-window.
        $this->detail($this->sale('2026-03-01'), 90000, 0, 1);
        $this->detail($this->sale('2026-05-01'), 90000, 0, 1);

        $value = $this->props([])['lineValue'];
        $this->assertSame(['lines' => 2, 'average' => 20000], $value['menus'][0]['before']);
        $this->assertSame(['lines' => 2, 'average' => 25000], $value['menus'][0]['after']);
        $this->assertSame(25000, $value['total']['after']['average']);
    }

    // TC-3: the link timestamps arrive with attach() and sync().
    public function test_links_are_stamped_when_attached(): void
    {
        $group = $this->menu->modifierGroups()->firstOrFail();
        $this->menu->modifierGroups()->detach($group->id);
        $this->menu->modifierGroups()->sync([$group->id]);

        $stamp = DB::table('product_modifier_group')->where(['product_id' => $this->menu->id, 'modifier_group_id' => $group->id])->first();
        $this->assertNotNull($stamp->created_at);
        $this->assertNotNull($stamp->updated_at);
    }

    // TC-2: the same number of queries for five menus as for one.
    public function test_the_query_count_does_not_grow_with_menus(): void
    {
        Carbon::setTestNow('2026-04-20 10:00:00');
        $this->line('2026-04-02', 5000);

        // Only the queries the report itself runs: middleware and session statements vary with fixtures on MySQL
        // and are not what this criterion fixes.
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('reports.modifiers.index'))->assertOk();
            $queries = collect(DB::getQueryLog())->filter(
                fn (array $entry) => str_contains($entry['query'], 'transaction_details')
                    || str_contains($entry['query'], 'product_modifier_group')
                    || str_contains($entry['query'], 'transaction_detail_modifiers')
            )->count();
            DB::disableQueryLog();

            return $queries;
        };

        $one = $count();
        // A filter that matched nothing would pass 0 == 0: the report must run its statements.
        $this->assertGreaterThan(0, $one);
        for ($i = 1; $i <= 4; $i++) {
            $menu = $this->product("Menu {$i}", 20000, 50);
            $menu->modifierGroups()->attach($this->menu->modifierGroups()->firstOrFail()->id, ['sort' => $i]);
            $this->detail($this->sale('2026-04-03'), 20000, 5000, 1, $menu);
        }

        $this->assertSame($one, $count());
    }

    /** @return list<array{0: string, 1: int, 2: int}> month, total, paid */
    private function usage(array $filters): array
    {
        return array_map(
            fn (array $row) => [$row['month'], $row['total'], $row['paid']],
            $this->props($filters)['usage']
        );
    }

    /** @return array{usage: list<array{month: string, total: int, paid: int}>, lineValue: array<string, mixed>} */
    private function props(array $filters): array
    {
        $props = [];
        $this->get(route('reports.modifiers.index', $filters))->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $all = $page->component('Dashboard/Reports/ModifierSales')->toArray()['props'];
                $props = ['usage' => $all['usage'], 'lineValue' => $all['lineValue']];
            });

        return $props;
    }

    private function sale(string $at, string $status = 'paid'): Transaction
    {
        $sale = new Transaction([
            'cashier_id' => $this->cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'MET-'.strtoupper(uniqid()),
            'cash' => 0, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'service_charge' => 0,
            'tax_total' => 0, 'grand_total' => 0, 'payment_method' => 'cash', 'payment_status' => $status,
        ]);
        $sale->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        return $sale;
    }

    private function detail(Transaction $sale, int $price, int $modifierTotal, int $qty, ?Product $product = null): void
    {
        $sale->details()->create([
            'product_id' => ($product ?? $this->menu)->id,
            'conversion_factor' => 1,
            'qty' => $qty,
            'base_unit_price' => $price,
            'unit_price' => $price,
            'price' => $price,
            'discount_total' => 0,
            'modifier_total' => $modifierTotal,
        ]);
    }

    private function line(string $at, int $modifierTotal, ?Product $product = null): Transaction
    {
        $sale = $this->sale($at);
        $this->detail($sale, 20000, $modifierTotal, 1, $product);

        return $sale;
    }

    private function returnOf(Transaction $sale, int $qty, int $value): void
    {
        $return = SalesReturn::create([
            'code' => 'RET-MET-'.strtoupper(uniqid()),
            'transaction_id' => $sale->id,
            'warehouse_id' => $this->warehouse->id,
            'cashier_id' => $this->cashier->id,
            'status' => 'completed',
            'return_type' => 'refund_cash',
            'total_return_amount' => $value,
        ]);
        $detail = $sale->details()->sole();
        $return->items()->create([
            'transaction_detail_id' => $detail->id,
            'product_id' => $detail->product_id,
            'qty_sold' => (int) $detail->qty,
            'qty_returned_before' => 0,
            'qty_return' => $qty,
            'unit_price' => (int) $detail->unit_price,
            'subtotal' => $value,
            'return_reason' => 'Uji',
        ]);
    }
}
