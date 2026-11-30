<?php

namespace Tests\Feature\Transactions;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * #582: every line stores the tax type and rate it was charged with, so a product edited later never changes what a
 * past sale refunds. No stored total moves.
 */
class LineTaxSnapshotTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['transactions-access', 'cashier-shifts-access', 'cashier-shifts-open', 'cashier-shifts-close'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->outlet = Outlet::create(['code' => 'SNP', 'name' => 'Snapshot', 'is_active' => true]);
        $this->warehouse = Warehouse::create([
            'code' => 'WH-SNP', 'name' => 'Gudang Snapshot', 'status' => 'active', 'outlet_id' => $this->outlet->id,
        ]);
        $this->cashier = User::factory()->create();
        $this->cashier->givePermissionTo(['transactions-access', 'cashier-shifts-access', 'cashier-shifts-open', 'cashier-shifts-close']);
        $this->cashier->outlets()->attach($this->outlet->id, ['is_default' => true]);
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
    }

    public function test_a_web_checkout_stamps_every_line(): void
    {
        $inclusive = $this->product(111000, 'inclusive', 11);
        $exclusive = $this->product(20000, 'exclusive', 5);
        $this->cart($inclusive, 1);
        $this->cart($exclusive, 1);

        $this->checkout(['cash' => 200000])->assertSessionHasNoErrors();

        $sale = Transaction::sole();
        $lines = $sale->details()->orderBy('id')->get();
        $this->assertSame(['inclusive', 11.0], [$lines[0]->tax_type, (float) $lines[0]->tax_rate]);
        $this->assertSame(['exclusive', 5.0], [$lines[1]->tax_type, (float) $lines[1]->tax_rate]);
        // The bill itself is what it was before the snapshot: 131.000 + 1.000 added PPN, 11.000 of it inside prices.
        $this->assertSame(132000, (int) $sale->grand_total);
        $this->assertSame(12000, (int) $sale->tax_total);
        $this->assertSame(11000, (int) $sale->tax_included);
    }

    public function test_an_api_checkout_stamps_every_line(): void
    {
        $product = $this->product(166500, 'inclusive', 11);
        Sanctum::actingAs($this->cashier, ['*']);
        $this->postJson('/api/v1/pos/cart', ['product_id' => $product->id, 'qty' => 1])->assertOk();
        $this->postJson('/api/v1/pos/checkout', ['payment_method' => 'cash', 'cash' => 200000])->assertCreated();

        $line = Transaction::sole()->details()->sole();
        $this->assertSame(['inclusive', 11.0], [$line->tax_type, (float) $line->tax_rate]);
    }

    public function test_an_offline_synced_sale_stamps_every_line(): void
    {
        $product = $this->product(20000, 'exclusive', 11);
        Sanctum::actingAs($this->cashier, ['*']);
        $this->postJson('/api/v1/pos/transactions/sync', ['transactions' => [[
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'qty' => 1, 'unit_id' => null]],
            'cash' => 50000,
        ]]])->assertOk()->assertJsonPath('data.results.0.status', 'synced');

        $line = Transaction::sole()->details()->sole();
        $this->assertSame(['exclusive', 11.0], [$line->tax_type, (float) $line->tax_rate]);
    }

    public function test_an_accepted_dine_order_stamps_every_line(): void
    {
        $this->setUpDineBill();
        $order = $this->acceptedOrder();

        $lines = $this->bill($order)->details()->with('product')->get();
        $this->assertNotEmpty($lines);
        foreach ($lines as $line) {
            $this->assertNotNull($line->tax_type);
            $this->assertSame($line->product->tax_type, $line->tax_type);
            $this->assertSame((float) $line->product->tax_rate, (float) $line->tax_rate);
        }
    }

    public function test_editing_the_product_never_changes_a_stamped_line(): void
    {
        $product = $this->product(100000, 'exclusive', 11);
        $this->cart($product, 1);
        $this->checkout(['cash' => 200000])->assertSessionHasNoErrors();

        $product->update(['tax_type' => 'inclusive', 'tax_rate' => 5]);

        $line = Transaction::sole()->details()->sole()->fresh();
        $this->assertSame(['exclusive', 11.0], [$line->tax_type, (float) $line->tax_rate]);
        $this->assertSame('exclusive', $line->chargedTaxType());
        $this->assertSame(11.0, $line->chargedTaxRate());
    }

    public function test_a_pb1_sale_is_stamped_and_its_totals_are_unchanged(): void
    {
        Setting::setForOutlet('tax_kind', 'pb1', $this->outlet);
        Setting::setForOutlet('pb1_rate', '10', $this->outlet);
        $product = $this->product(20000, 'exclusive', 11);
        $this->cart($product, 1);
        $this->checkout(['cash' => 100000])->assertSessionHasNoErrors();

        $sale = Transaction::sole();
        $line = $sale->details()->sole();
        $this->assertSame('exclusive', $line->tax_type);
        $this->assertSame(0, (int) $sale->tax_included);
        $this->assertSame(2000, (int) $sale->tax_total);
    }

    private function product(int $sellPrice, string $taxType, float $taxRate): Product
    {
        $category = Category::create(['name' => 'K '.Str::random(5), 'image' => '', 'description' => '']);
        $product = Product::create([
            'title' => 'P '.Str::random(5), 'barcode' => 'SNP-'.Str::upper(Str::random(8)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)), 'image' => '', 'description' => '',
            'buy_price' => 5000, 'sell_price' => $sellPrice, 'stock' => 100,
            'category_id' => $category->id, 'tax_type' => $taxType, 'tax_rate' => $taxRate,
            'min_stock' => 0, 'max_stock' => 1000, 'is_composite' => false,
        ]);
        $product->warehouses()->attach($this->warehouse->id, ['stock' => 100]);

        return $product;
    }

    private function cart(Product $product, int $qty): void
    {
        Cart::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id,
            'product_id' => $product->id, 'qty' => $qty, 'price' => $product->sell_price * $qty,
        ]);
    }

    private function checkout(array $body)
    {
        return $this->actingAs($this->cashier)
            ->post(route('transactions.store'), $body + ['discount' => 0, 'shipping_cost' => 0, 'grand_total' => 999999]);
    }
}
