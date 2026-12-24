<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductTypeFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_shows_sale_products_unless_raw_materials_or_all_are_asked_for(): void
    {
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

        Permission::firstOrCreate(['name' => 'products-access', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->givePermissionTo('products-access');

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
                    $page->component('Dashboard/Products/Index')->where('filters.type', $type);

                    $this->assertEqualsCanonicalizing($titles, array_column($page->toArray()['props']['products']['data'], 'title'));
                });
        }
    }
}
