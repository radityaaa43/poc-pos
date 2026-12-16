<?php

namespace Tests\Feature\DineIn;

use App\Models\Cart;
use App\Models\DineOrder;
use App\Models\KitchenItem;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Product;
use App\Models\Setting;
use App\Models\TransactionDetail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\DineIn\Concerns\MakesPosTableOrders;
use Tests\TestCase;

// #728 (REQ-008 AC-12, AC-17, AC-19 through REQ-009 AC-02): a POS table order line keeps its options and note as a QR one does.
class PosTableOrderOptionsTest extends TestCase
{
    use MakesPosTableOrders, RefreshDatabase;

    private Product $oatMilk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPosTable();

        $this->oatMilk = $this->product('Susu oat', 0, ['is_raw_material' => true, 'buy_price' => 30]);
        // 200 ml per portion: the helper's 100 would be "habis" for the first one.
        $this->oatMilk->warehouses()->updateExistingPivot($this->warehouse->id, ['stock' => 1000]);
        $this->group('Size', true, 1, 1, [['Regular', 0, null], ['Large', 4000, null]]);
        $this->group('Milk', false, 0, 1, [['Whole', 0, null], ['Oat', 8000, 200]]);
    }

    /** @param  list<array{0: string, 1: int, 2: int|null}>  $options  name, price, ml of oat milk in the recipe */
    private function group(string $name, bool $required, int $min, int $max, array $options): void
    {
        $group = ModifierGroup::create(['name' => $name, 'is_required' => $required, 'min_select' => $min, 'max_select' => $max]);
        foreach ($options as $sort => [$option, $price, $ml]) {
            $row = $group->options()->create(['name' => $option, 'price_delta' => $price, 'is_default' => false, 'sort' => $sort]);
            $row->components()->sync($ml ? [$this->oatMilk->id => ['qty' => $ml]] : []);
        }
        $this->nasi->modifierGroups()->attach($group->id, ['sort' => $group->id]);
    }

    private function optionId(string $name): int
    {
        return ModifierOption::where('name', $name)->value('id');
    }

    /** @param  list<string>  $options */
    private function optionCart(array $options, int $qty, string $note): Cart
    {
        $delta = (int) ModifierOption::whereIn('name', $options)->sum('price_delta');

        return $this->cart($this->nasi, $qty, [
            'modifier_option_ids' => array_map($this->optionId(...), $options),
            'modifier_total' => $delta,
            'note' => $note,
            'price' => $qty * (10000 + $delta),
        ]);
    }

    private function oatStock(): int
    {
        return (int) $this->oatMilk->warehouses()->whereKey($this->warehouse->id)->firstOrFail()->pivot->stock;
    }

    public function test_the_line_keeps_its_options_note_and_takes_their_recipe_from_stock(): void
    {
        // Pay later: the order reaches the kitchen at once.
        Setting::setForOutlet('pay_later_enabled', '1', $this->outlet);
        $this->optionCart(['Large', 'Oat'], 2, 'less ice');
        $this->send(['payment_option' => DineOrder::PAY_LATER])->assertSessionHasNoErrors();

        $order = DineOrder::sole();
        $item = $order->items->sole();
        $this->assertSame([$this->optionId('Large'), $this->optionId('Oat')], $item->modifier_option_ids);
        $this->assertSame('less ice', $item->note);
        $this->assertSame(2 * 22000, (int) $order->subtotal);

        $line = TransactionDetail::where('transaction_id', $order->transaction->id)->sole();
        $this->assertSame(12000, (int) $line->modifier_total);
        $this->assertSame('less ice', $line->note);
        $this->assertSame(
            [['Size', 'Large', 4000], ['Milk', 'Oat', 8000]],
            $line->modifiers->map(fn ($m) => [$m->group_name, $m->option_name, (int) $m->price_delta])->all(),
        );
        // Two portions x 200: the option's recipe leaves the same warehouse in the same transaction.
        $this->assertSame(1000 - 2 * 200, $this->oatStock());
        $this->assertSame('less ice', KitchenItem::sole()->note);
    }

    // AC-19: once the bill is paid, the per-option report counts what the table order sold.
    public function test_the_per_option_report_counts_a_paid_table_order(): void
    {
        $this->cashier->givePermissionTo('reports-access');
        $this->optionCart(['Large', 'Oat'], 2, 'less ice');
        $this->send()->assertSessionHasNoErrors();
        $order = DineOrder::sole();

        $line = TransactionDetail::where('transaction_id', $order->transaction->id)->sole();
        // The stored option prices and the price the line was charged agree: menu 10.000 + options.
        $this->assertSame(10000 + (int) $line->modifier_total, (int) $line->unit_price);
        $this->assertSame((int) $line->modifier_total, (int) $line->modifiers->sum('price_delta'));

        $total = (int) $order->transaction->grand_total;
        $this->post(route('dine-orders.pay', $order), ['tenders' => [['method' => 'cash', 'amount' => $total, 'cash_received' => $total]]])
            ->assertSessionHasNoErrors();

        $rows = [];
        $this->get(route('reports.modifiers.index'))->assertOk()->assertInertia(function (Assert $page) use (&$rows) {
            $rows = collect($page->component('Dashboard/Reports/ModifierSales')->toArray()['props']['rows']['data'])
                ->map(fn (array $row) => [$row['group_name'], $row['option_name'], $row['qty'], $row['revenue']])->all();
        });
        // Two portions: Large 2 x 4.000, Oat 2 x 8.000.
        $this->assertSame([['Milk', 'Oat', 2, 16000], ['Size', 'Large', 2, 8000]], $rows);
    }

    public function test_an_add_on_order_keeps_its_options_too(): void
    {
        $first = $this->sentOrder();
        $this->optionCart(['Regular', 'Oat'], 1, 'no sugar');
        $this->send(['add_on_to_dine_order_id' => $first->id])->assertSessionHasNoErrors();

        $line = TransactionDetail::whereHas('modifiers', fn ($q) => $q->where('option_name', 'Oat'))->sole();
        $this->assertSame(8000, (int) $line->modifier_total);
        $this->assertSame('no sugar', $line->note);
        $this->assertSame(1000 - 200, $this->oatStock());
    }
}
