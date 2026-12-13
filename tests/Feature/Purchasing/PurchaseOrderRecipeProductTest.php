<?php

namespace Tests\Feature\Purchasing;

use App\Models\Category;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * #743: a purchase order offers and accepts raw materials and ready-bought products, never recipe products.
 */
class PurchaseOrderRecipeProductTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->first();
        $this->admin->markEmailAsVerified();
    }

    private function product(string $title, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'title' => $title,
            'sku' => 'SKU-'.uniqid(),
            'barcode' => 'BC-'.uniqid(),
            'buy_price' => 250,
            'sell_price' => 1000,
            'stock' => 0,
            'image' => 'products/test.jpg',
            'description' => 'x',
            'tax_rate' => 0,
            'category_id' => Category::firstOrCreate(['name' => 'Bahan'], ['image' => 'c.jpg', 'description' => 'x'])->id,
        ], $overrides));
    }

    private function payload(Product ...$products): array
    {
        return [
            'items' => array_map(fn (Product $p) => ['product_id' => $p->id, 'qty_ordered' => 2, 'unit_price' => 250], $products),
        ];
    }

    public function test_web_rejects_a_recipe_product_and_accepts_materials_and_ready_bought_products(): void
    {
        $material = $this->product('Biji Kopi', ['is_raw_material' => true]);
        $bottled = $this->product('Air Botol');
        $latte = $this->product('Latte', ['is_composite' => true]);

        $this->actingAs($this->admin)
            ->post(route('purchase-orders.store'), $this->payload($material, $bottled, $latte))
            ->assertSessionHasErrors(['items.2.product_id' => 'Latte dibuat dari resep; tidak bisa dipesan ke supplier.']);
        $this->assertSame(0, PurchaseOrder::count());

        $this->actingAs($this->admin)
            ->post(route('purchase-orders.store'), $this->payload($material, $bottled))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, PurchaseOrder::firstOrFail()->items()->count());
    }

    public function test_api_rejects_a_recipe_product(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson('/api/v1/purchase-orders', $this->payload($this->product('Latte', ['is_composite' => true])))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.product_id']);

        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_create_page_and_api_product_list_hold_no_recipe_product(): void
    {
        $this->product('Biji Kopi', ['is_raw_material' => true]);
        $this->product('Air Botol');
        $this->product('Latte', ['is_composite' => true]);

        $this->actingAs($this->admin)
            ->get(route('purchase-orders.create'))
            ->assertInertia(fn ($page) => $page->has('products', 2)
                ->where('products.0.title', 'Air Botol')
                ->where('products.1.title', 'Biji Kopi'));

        Sanctum::actingAs($this->admin, ['*']);
        $this->getJson('/api/v1/purchase-orders/create')
            ->assertOk()
            ->assertJsonCount(2, 'data.products')
            ->assertJsonMissing(['title' => 'Latte']);
    }

    public function test_reorder_drafts_never_hold_a_recipe_product(): void
    {
        $warehouse = Warehouse::create(['code' => 'PUSAT', 'name' => 'Gudang Pusat', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        foreach ([$this->product('Latte', ['is_composite' => true]), $this->product('Air Botol')] as $product) {
            $product->update(['min_stock' => 50, 'max_stock' => 200, 'stock' => 10]);
            $product->warehouses()->attach($warehouse->id, ['stock' => 10]);
        }

        $this->artisan('reorder:generate')->assertSuccessful();

        $titles = PurchaseOrder::firstOrFail()->items()->with('product')->get()->pluck('product.title');
        $this->assertSame(['Air Botol'], $titles->all());
    }
}
