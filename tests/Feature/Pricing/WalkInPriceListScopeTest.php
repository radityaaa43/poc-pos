<?php

namespace Tests\Feature\Pricing;

use App\Models\Category;
use App\Models\Customer;
use App\Models\PriceList;
use App\Models\Product;
use App\Services\PriceListService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalkInPriceListScopeTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $category = Category::create(['name' => 'Kategori Test', 'image' => '', 'description' => '']);
        $this->product = Product::create([
            'title' => 'Produk Uji',
            'barcode' => 'WALK-001',
            'sku' => 'SKU-WALK-001',
            'image' => '',
            'description' => '',
            'buy_price' => 5000,
            'sell_price' => 25000,
            'stock' => 10,
            'category_id' => $category->id,
            'tax_rate' => 0,
        ]);
    }

    private function priceList(string $scope, int $price, int $priority): PriceList
    {
        $list = PriceList::create([
            'name' => "Daftar {$scope}",
            'slug' => "daftar-{$scope}",
            'customer_scope' => $scope,
            'is_active' => true,
            'priority' => $priority,
        ]);
        $list->items()->create(['product_id' => $this->product->id, 'price' => $price]);

        return $list;
    }

    private function customer(bool $member = false): Customer
    {
        return Customer::create([
            'name' => 'Pelanggan Uji',
            'no_telp' => '081234567890',
            'address' => 'Jl. Test No. 1',
            'is_loyalty_member' => $member,
            'loyalty_points' => 0,
        ]);
    }

    public function test_walk_in_list_prices_a_sale_without_a_customer_only(): void
    {
        $this->priceList('walk_in', 20000, 10);
        $service = app(PriceListService::class);

        $this->assertSame(20000, $service->getBasePrice($this->product, null));
        $this->assertSame(25000, $service->getBasePrice($this->product, $this->customer()));
    }

    public function test_member_list_wins_over_a_higher_priority_walk_in_list(): void
    {
        $this->priceList('walk_in', 20000, 50);
        $this->priceList('member', 22000, 10);

        $this->assertSame(
            22000,
            app(PriceListService::class)->getBasePrice($this->product, $this->customer(member: true))
        );
    }
}
