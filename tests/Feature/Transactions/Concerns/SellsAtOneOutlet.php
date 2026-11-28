<?php

namespace Tests\Feature\Transactions\Concerns;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use Spatie\Permission\Models\Permission;

/**
 * One outlet selling "Nasi" (Rp 10,000, 11 % PPN) with a cashier of its own, for the bill total tests.
 */
trait SellsAtOneOutlet
{
    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $cashier;

    private Product $product;

    private function setUpOutlet(string ...$morePermissions): void
    {
        $permissions = ['transactions-access', 'cashier-shifts-access', ...$morePermissions];
        foreach ($permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->outlet = Outlet::create(['code' => 'SVC', 'name' => 'Service']);
        $this->warehouse = Warehouse::create([
            'code' => 'WH-SVC', 'name' => 'Gudang', 'status' => 'active', 'outlet_id' => $this->outlet->id,
        ]);
        $category = Category::create(['name' => 'Kategori', 'image' => '', 'description' => '']);
        $this->product = Product::create([
            'title' => 'Nasi', 'barcode' => 'SVC-001', 'sku' => 'SKU-SVC-001', 'image' => '', 'description' => '',
            'buy_price' => 5000, 'sell_price' => 10000, 'stock' => 50, 'category_id' => $category->id,
            'tax_type' => 'exclusive', 'tax_rate' => 11,
        ]);
        $this->product->warehouses()->attach($this->warehouse->id, ['stock' => 50]);

        $this->cashier = User::factory()->create();
        $this->cashier->markEmailAsVerified();
        $this->cashier->givePermissionTo($permissions);
        $this->cashier->outlets()->attach($this->outlet->id, ['is_default' => true]);
    }

    private function openShift(): void
    {
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 0, null, $this->warehouse->id);
    }

    private function fillCart(): void
    {
        Cart::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id, 'qty' => 2, 'price' => 20000,
        ]);
    }
}
