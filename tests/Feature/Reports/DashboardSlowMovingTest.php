<?php

namespace Tests\Feature\Reports;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DashboardSlowMovingTest extends TestCase
{
    use RefreshDatabase;

    public function test_raw_materials_are_left_out_of_slow_moving_but_kept_in_low_stock(): void
    {
        Permission::firstOrCreate(['name' => 'dashboard-access', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->givePermissionTo('dashboard-access');
        $category = Category::create(['name' => 'Kat', 'image' => '', 'description' => '']);
        $warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Utama',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        foreach (['Kopi Susu' => false, 'Biji Kopi' => true] as $title => $isRawMaterial) {
            $product = Product::create([
                'image' => '',
                'description' => '',
                'title' => $title,
                'sku' => $title,
                'barcode' => $title,
                'buy_price' => 1000,
                'sell_price' => 2000,
                'stock' => 5,
                'tax_rate' => 0,
                'category_id' => $category->id,
                'is_raw_material' => $isRawMaterial,
            ]);
            $warehouse->products()->attach($product->id, ['stock' => 5]);
        }

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertInertia(function (Assert $page) {
            $props = $page->toArray()['props'];

            $this->assertSame(['Kopi Susu'], array_column($props['slowMovingProducts'], 'name'));
            $this->assertEqualsCanonicalizing(['Kopi Susu', 'Biji Kopi'], array_column($props['lowStockProducts'], 'name'));
        });
    }
}
