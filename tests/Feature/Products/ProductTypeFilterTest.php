<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductTypeFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_shows_sale_products_unless_raw_materials_or_all_are_asked_for(): void
    {
        Permission::firstOrCreate(['name' => 'products-access', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->givePermissionTo('products-access');
        $this->actingAs($user)->get('/dashboard/products')
            ->assertInertia(fn ($page) => $page->where('hasProducts', false));
        $category = Category::create(['name' => 'Umum', 'image' => '', 'description' => '']);

        foreach (['Kue' => false, 'Tepung' => true] as $title => $raw) {
            Product::create([
                'title' => $title,
                'barcode' => 'TYPE-'.$title,
                'sku' => 'TYPE-'.$title,
                'image' => '',
                'description' => '',
                'buy_price' => 100,
                'sell_price' => 150,
                'stock' => 1,
                'category_id' => $category->id,
                'tax_type' => 'exclusive',
                'tax_rate' => 0,
                'is_raw_material' => $raw,
            ]);
        }

        foreach ([
            '' => ['sellable', ['Kue']],
            '?type=sellable' => ['sellable', ['Kue']],
            '?type=raw' => ['raw', ['Tepung']],
            '?type=all' => ['all', ['Kue', 'Tepung']],
            '?type=nonsense' => ['sellable', ['Kue']],
        ] as $query => [$type, $titles]) {
            $this->actingAs($user)->get('/dashboard/products'.$query)
                ->assertOk()
                ->assertInertia(function ($page) use ($type, $titles) {
                    $page->component('Dashboard/Products/Index')->where('filters.type', $type)->where('hasProducts', true);

                    $this->assertEqualsCanonicalizing($titles, array_column($page->toArray()['props']['products']['data'], 'title'));
                });
        }
    }

    public function test_saving_returns_to_the_list_that_shows_the_saved_product(): void
    {
        Storage::fake('local');
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email', 'arya@gmail.com')->first();
        $admin->markEmailAsVerified();
        Warehouse::create(['code' => 'PUSAT', 'name' => 'Gudang Pusat', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $category = Category::create(['name' => 'Umum', 'image' => '', 'description' => '']);
        $payload = [
            'barcode' => 'BRCD-1', 'sku' => 'SKU-1', 'title' => 'Tepung', 'category_id' => $category->id,
            'buy_price' => 5, 'sell_price' => 10, 'stock' => 0, 'tax_rate' => 0,
        ];
        $raw = $payload + ['is_raw_material' => true, 'purchased_by' => 'outlet'];
        $rawList = route('products.index', ['type' => 'raw']);

        $this->actingAs($admin)->post(route('products.store'), $raw)
            ->assertSessionHasNoErrors()->assertRedirect($rawList);
        $product = Product::where('sku', 'SKU-1')->firstOrFail();

        $this->put(route('products.update', $product), $raw)->assertRedirect($rawList);
        $this->put(route('products.update', $product), $raw + ['image' => UploadedFile::fake()->image('tepung.png')])
            ->assertRedirect($rawList);
        $this->put(route('products.update', $product), $payload)->assertRedirect(route('products.index'));
    }
}
