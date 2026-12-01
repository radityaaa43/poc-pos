<?php

namespace Tests\Feature\MenuSoldOut;

use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\MenuSoldOutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\DineIn\Concerns\MakesPosTableOrders;
use Tests\TestCase;

/** REQ-014 AC-11, AC-12: the table's QR menu shows a marked menu as Habis and refuses an order that holds it. */
class DineMenuSoldOutTest extends TestCase
{
    use MakesPosTableOrders, RefreshDatabase;

    private const REFUSAL = 'Maaf, Nasi goreng baru saja habis. Hapus dari pesanan untuk melanjutkan.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPosTable();
    }

    private function markSoldOut(?Product $product = null): void
    {
        app(MenuSoldOutService::class)->mark($this->outlet, $product ?? $this->nasi, $this->cashier);
    }

    /** @return array<int, bool> product id => sold_out, as the guest's menu gets it */
    private function menu(?DiningTable $table = null): array
    {
        $soldOut = [];
        $this->get(route('dine.menu', ($table ?? $this->table)->token))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$soldOut) {
                $soldOut = array_column($page->toArray()['props']['products'], 'sold_out', 'id');
            });

        return $soldOut;
    }

    private function submit(?DiningTable $table = null, array $payload = []): TestResponse
    {
        // A guest has no account: the page answers in the browser's language.
        return $this->withHeader('Accept-Language', 'id')->post(route('dine-order.store', ($table ?? $this->table)->token), $payload + [
            'items' => [['product_id' => $this->nasi->id, 'qty' => 1]],
            'payment_option' => DineOrder::PAY_AT_COUNTER,
        ]);
    }

    /** A second outlet that stocks the same menu, with a table of its own. */
    private function otherOutletTable(): DiningTable
    {
        $outlet = Outlet::create(['code' => 'OUT-2', 'name' => 'Outlet 2', 'is_active' => true, 'is_sales_enabled' => true]);
        $warehouse = Warehouse::create([
            'outlet_id' => $outlet->id, 'code' => 'WH-2', 'name' => 'Gudang 2', 'type' => 'branch', 'is_active' => true, 'sort_order' => 1,
        ]);
        $this->nasi->warehouses()->attach($warehouse->id, ['stock' => 10]);

        return $this->tableNamed('Meja B', $outlet);
    }

    public function test_a_marked_menu_is_sold_out_on_the_qr_menu(): void
    {
        $teh = $this->product('Teh', 5000);
        $this->markSoldOut();

        $menu = $this->menu();

        $this->assertTrue($menu[$this->nasi->id]);
        $this->assertFalse($menu[$teh->id]);
    }

    public function test_recipe_short_or_marked(): void
    {
        $ingredient = $this->product('Bahan', 1000, ['is_raw_material' => true]);
        $short = $this->product('Es kurang', 8000, ['is_composite' => true]);
        $enough = $this->product('Es cukup', 8000, ['is_composite' => true]);
        $short->components()->attach($ingredient->id, ['qty' => 1000]);
        $enough->components()->attach($ingredient->id, ['qty' => 1]);

        $menu = $this->menu();
        $this->assertTrue($menu[$short->id]);
        $this->assertFalse($menu[$enough->id]);

        $this->markSoldOut($short);
        $this->markSoldOut($enough);

        $menu = $this->menu();
        $this->assertTrue($menu[$short->id]);
        $this->assertTrue($menu[$enough->id]);
    }

    public function test_mark_is_per_outlet(): void
    {
        $other = $this->otherOutletTable();
        $this->markSoldOut();

        $this->assertFalse($this->menu($other)[$this->nasi->id]);
        $this->submit($other)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('dine_orders', 1);
    }

    public function test_table_without_outlet_shows_no_mark(): void
    {
        $table = $this->tableNamed('Meja lepas');
        $table->area->update(['outlet_id' => null]);
        $this->markSoldOut();

        $this->assertFalse($this->menu($table)[$this->nasi->id]);
        $this->submit($table)->assertSessionHasNoErrors();
    }

    public function test_submit_refused_when_marked_after_open(): void
    {
        $this->assertFalse($this->menu()[$this->nasi->id]);
        $this->markSoldOut();

        $this->submit()->assertSessionHasErrors(['order' => self::REFUSAL]);

        $this->assertDatabaseCount('dine_orders', 0);
        $this->assertDatabaseCount('dine_order_items', 0);
    }

    public function test_add_on_submit_refused(): void
    {
        $this->submit()->assertSessionHasNoErrors();
        $original = DineOrder::sole();
        $this->actingAs($this->cashier)->post(route('dine-orders.accept', $original))->assertSessionHasNoErrors();
        $this->markSoldOut();

        $this->submit(payload: ['add_on_to' => $original->access_token])
            ->assertSessionHasErrors(['order' => self::REFUSAL]);

        $this->assertDatabaseCount('dine_orders', 1);
    }
}
