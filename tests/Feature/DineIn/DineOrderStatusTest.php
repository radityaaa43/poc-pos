<?php

namespace Tests\Feature\DineIn;

use App\Models\Category;
use App\Models\DineArea;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DineOrderStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $this->category = Category::create([
            'name' => 'Kategori Dine',
            'image' => 'categories/test.jpg',
            'description' => 'Kategori untuk test dine',
        ]);

        $this->table = DiningTable::create([
            'name' => 'Meja 1',
            'is_active' => true,
            'capacity' => 4,
            'sort_order' => 0,
        ]);
        // A table lives in an area under an outlet, so the bill estimate reads that outlet's settings.
        $outlet = Outlet::create(['code' => 'STATUS-OUT', 'name' => 'Outlet Status', 'is_active' => true]);
        $area = DineArea::create(['name' => 'Indoor', 'outlet_id' => $outlet->id, 'sort_order' => 0, 'is_active' => true]);
        $this->table->update(['dine_area_id' => $area->id]);
    }

    private static int $seq = 0;

    private function createProduct(int $stock = 10): Product
    {
        self::$seq++;

        $product = Product::create([
            'title' => 'Menu Dine '.self::$seq,
            'sku' => 'SKU-DINEST-'.self::$seq,
            'buy_price' => 5000,
            'sell_price' => 10000,
            'stock' => $stock,
            'image' => 'products/test.jpg',
            'barcode' => 'BC-DINEST-'.self::$seq,
            'description' => 'Menu untuk test dine status',
            'tax_rate' => 0,
            'category_id' => $this->category->id,
        ]);

        $product->warehouses()->attach($this->warehouse->id, ['stock' => $stock]);

        return $product;
    }

    private function createOrder(?callable $mutate = null): DineOrder
    {
        $product = $this->createProduct();

        $order = DineOrder::create([
            'dine_table_id' => $this->table->id,
            'status' => DineOrder::STATUS_SUBMITTED,
            'payment_option' => DineOrder::PAY_AT_COUNTER,
            'subtotal' => 10000,
            'item_count' => 1,
            'access_token' => Str::uuid()->toString(),
        ]);

        $order->items()->create([
            'product_id' => $product->id,
            'qty' => 1,
            'price' => 10000,
        ]);

        if ($mutate) {
            $mutate($order);
        }

        return $order->fresh();
    }

    public function test_status_check_returns_minimal_order_fields(): void
    {
        $order = $this->createOrder();

        $response = $this->getJson(route('dine-order.status-check', $order->access_token));

        $response->assertOk();
        $response->assertJsonStructure([
            'order' => [
                'id', 'status', 'payment_option', 'payment_status', 'subtotal', 'item_count', 'updated_at',
            ],
        ]);

        $payload = $response->json('order');
        $this->assertArrayNotHasKey('items', $payload);
        $this->assertArrayNotHasKey('notes', $payload);
        $this->assertSame('submitted', $payload['status']);
    }

    public function test_status_check_unknown_token_returns_404(): void
    {
        $this->getJson(route('dine-order.status-check', Str::uuid()->toString()))
            ->assertNotFound();
    }

    public function test_status_check_stale_order_returns_410(): void
    {
        $order = $this->createOrder();

        DineOrder::whereKey($order->id)->update(['updated_at' => now()->subHours(25)]);

        $this->getJson(route('dine-order.status-check', $order->access_token))
            ->assertStatus(410);
    }

    public function test_status_page_still_renders_full_order_with_items(): void
    {
        $order = $this->createOrder();

        $response = $this->get(route('dine-order.status', $order->access_token));

        $response->assertOk();
        $response->assertSee('Menu Dine');
    }

    // REQ-010 TC-6: the public bill holds only what the guest page shows, never an internal id or figure.
    public function test_status_page_bill_holds_only_the_public_fields(): void
    {
        $order = $this->createOrder();

        $this->get(route('dine-order.status', $order->access_token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('bill', fn ($bill) => array_keys($bill->toArray()) === ['subtotal', 'service_charge', 'tax_kind', 'tax_rate', 'tax_total', 'tax_included', 'tax_included_rate', 'grand_total', 'estimated'])
                ->where('bill.subtotal', 10000)
                ->where('bill.estimated', true));
    }

    // tech-lead decision (#451): no estimate when the table's outlet is unknown, rather than a wrong one.
    public function test_no_estimate_when_the_tables_outlet_is_unknown(): void
    {
        $order = $this->createOrder();
        // A table with no area has no outlet to read the bill settings from.
        $this->table->update(['dine_area_id' => null]);

        $this->get(route('dine-order.status', $order->access_token))
            ->assertInertia(fn (Assert $page) => $page->where('bill', null));
    }

    // REQ-010 TC-4: the poll stays light and never computes an estimate.
    public function test_poll_returns_no_bill_before_accept(): void
    {
        $order = $this->createOrder();

        $this->getJson(route('dine-order.status-check', $order->access_token))
            ->assertOk()
            ->assertJsonPath('bill', null);
    }

    public function test_rejected_order_has_no_bill(): void
    {
        $order = $this->createOrder(fn (DineOrder $order) => $order->update(['status' => DineOrder::STATUS_REJECTED]));

        $this->get(route('dine-order.status', $order->access_token))
            ->assertInertia(fn (Assert $page) => $page->where('bill', null));
        $this->getJson(route('dine-order.status-check', $order->access_token))
            ->assertOk()
            ->assertJsonPath('bill', null);
    }
}
