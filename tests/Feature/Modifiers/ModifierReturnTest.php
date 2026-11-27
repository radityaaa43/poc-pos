<?php

namespace Tests\Feature\Modifiers;

use App\Models\SalesReturn;
use App\Models\StockMutation;
use App\Models\Transaction;
use Laravel\Sanctum\Sanctum;

// REQ-008 AC-14, decision 14: a return gives back the whole line with its options.
class ModifierReturnTest extends ModifierSaleTestCase
{
    public function test_return_restocks_option_components_still_in_the_catalogue(): void
    {
        $syrup = $this->product('Sirup', 0, 10, ['is_raw_material' => true]);
        $this->option('Large')->components()->attach($syrup->id, ['qty' => 1]);
        $this->add(['Large'], 3);
        $this->checkout()->assertSessionHasNoErrors();

        // Both gone since the sale: the option keeps its recipe, the deleted ingredient drops out of it.
        $this->option('Large')->delete();
        $syrup->delete();
        $this->cashier->givePermissionTo(['sales-returns-access', 'sales-returns-create', 'sales-returns-complete']);

        $this->returnLine(1, restock: true, route: 'sales-returns.complete');
        $this->assertSame([[48, 48], [6, 6]], [$this->stockOf($this->menu), $this->stockOf($this->milk)]);

        // Not put back on the shelf: neither is its option stock.
        $this->returnLine(1, restock: false, route: 'sales-returns.complete');
        $this->assertSame([6, 6], $this->stockOf($this->milk));

        $this->returnLine(1, restock: true, route: 'api.sales-returns.complete');
        $this->assertSame([[49, 49], [8, 8]], [$this->stockOf($this->menu), $this->stockOf($this->milk)]);

        $mutations = StockMutation::where('product_id', $this->milk->id)->where('reference_type', 'sales_return')->get();
        $this->assertSame([[2, 4, 6], [2, 6, 8]], $mutations->map(fn ($row) => [(int) $row->qty, (int) $row->stock_before, (int) $row->stock_after])->all());
    }

    private function returnLine(int $qty, bool $restock, string $route): void
    {
        $sale = Transaction::sole();
        $this->post(route('sales-returns.store', $sale), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $sale->details()->sole()->id,
                'qty_return' => $qty,
                'return_reason' => 'Salah pesan',
                'restock_to_inventory' => $restock,
            ]],
        ])->assertSessionHasNoErrors();
        $draft = SalesReturn::latest('id')->firstOrFail();

        if (str_starts_with($route, 'api.')) {
            Sanctum::actingAs($this->cashier, ['*']);
            $this->postJson(route($route, $draft))->assertOk();
        } else {
            $this->post(route($route, $draft))->assertSessionHasNoErrors();
        }
    }
}
