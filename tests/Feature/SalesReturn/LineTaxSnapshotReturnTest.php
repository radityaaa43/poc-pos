<?php

namespace Tests\Feature\SalesReturn;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\ReturnBillShareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * #582: a return reads the tax type frozen on each line, so a product edited after the sale cannot change what it
 * refunds; only a line from before the snapshot falls back to the product (documented limit).
 */
class LineTaxSnapshotReturnTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['transactions-access', 'cashier-shifts-access', 'cashier-shifts-open', 'cashier-shifts-close', 'sales-returns-access', 'sales-returns-create'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->outlet = Outlet::create(['code' => 'SRL', 'name' => 'Snapshot Return', 'is_active' => true]);
        $this->warehouse = Warehouse::create([
            'code' => 'WH-SRL', 'name' => 'Gudang', 'status' => 'active', 'outlet_id' => $this->outlet->id,
        ]);
        $this->cashier = User::factory()->create();
        $this->cashier->givePermissionTo(['transactions-access', 'cashier-shifts-access', 'cashier-shifts-open', 'cashier-shifts-close', 'sales-returns-access', 'sales-returns-create']);
        $this->cashier->outlets()->attach($this->outlet->id, ['is_default' => true]);
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
    }

    // E1 (red before the fix): sell inclusive, switch the product to exclusive, return the line.
    public function test_returning_a_line_after_its_product_turned_exclusive_refunds_what_was_paid(): void
    {
        $inclusive = $this->product(111000, 'inclusive', 11);
        $exclusive = $this->product(100000, 'exclusive', 11);
        $this->cart($inclusive, 1);
        $this->cart($exclusive, 1);
        $this->checkout(['cash' => 300000])->assertSessionHasNoErrors();
        $sale = Transaction::sole();
        $this->assertSame(222000, (int) $sale->grand_total);

        $inclusive->update(['tax_type' => 'exclusive']);

        $line = $sale->details()->with('product')->orderBy('id')->firstOrFail();
        $service = app(ReturnBillShareService::class);
        $exclusiveValue = $service->isExclusiveLine($sale, $line) ? (int) $line->price : 0;
        $share = $service->forReturn($sale, (int) $line->price, exclusiveValue: $exclusiveValue);

        $this->assertSame(0, $share['tax_refunded']);
        $this->assertSame(111000, (int) $line->price + $share['service_refunded'] + $share['tax_refunded']);
    }

    // E2: sell exclusive in a mixed sale, switch it to inclusive, return both lines.
    public function test_returning_a_mixed_sale_after_an_exclusive_line_turned_inclusive_refunds_the_whole_bill(): void
    {
        $inclusive = $this->product(111000, 'inclusive', 11);
        $exclusive = $this->product(100000, 'exclusive', 11);
        $this->cart($inclusive, 1);
        $this->cart($exclusive, 1);
        $this->checkout(['cash' => 300000])->assertSessionHasNoErrors();
        $sale = Transaction::sole();

        $exclusive->update(['tax_type' => 'inclusive']);

        $service = app(ReturnBillShareService::class);
        [$first, $second] = $sale->details()->with('product')->orderBy('id')->get()->all();

        $a = $service->forReturn($sale, (int) $first->price, exclusiveValue: 0);
        $this->recordCompleted($sale, (int) $first->price, $a['service_refunded'], $a['tax_refunded']);

        $b = $service->forReturn($sale, (int) $second->price, exclusiveValue: $service->isExclusiveLine($sale, $second) ? (int) $second->price : 0);

        $this->assertSame(11000, $b['tax_refunded']);
        $this->assertSame(222000, 111000 + 100000 + $a['service_refunded'] + $b['service_refunded'] + $a['tax_refunded'] + $b['tax_refunded']);
    }

    // E4: a line without a snapshot follows the product now — the documented limit, pinned.
    public function test_a_line_without_a_snapshot_follows_the_product_as_documented(): void
    {
        $product = $this->product(111000, 'inclusive', 11);
        $sale = $this->legacySale($product, 111000);

        $service = app(ReturnBillShareService::class);
        $line = $sale->details()->with('product')->sole();
        $this->assertFalse($service->isExclusiveLine($sale, $line));

        $product->update(['tax_type' => 'exclusive']);

        $this->assertTrue($service->isExclusiveLine($sale, $line->fresh('product')));
    }

    // E5: a stamped line never takes the legacy fallback, even beside a legacy line whose product changed.
    public function test_a_stamped_line_never_takes_the_legacy_fallback(): void
    {
        $stampedProduct = $this->product(111000, 'inclusive', 11);
        $legacyProduct = $this->product(100000, 'exclusive', 11);
        $sale = $this->legacySale($stampedProduct, 111000, stamp: true);
        $legacyLine = $sale->details()->create([
            'product_id' => $legacyProduct->id, 'qty' => 1, 'conversion_factor' => 1, 'base_unit_price' => 100000,
            'unit_price' => 100000, 'price' => 100000, 'cost_total' => 5000,
        ]);

        $legacyProduct->update(['tax_type' => 'inclusive']);
        // The stamped line's product disagrees with its stamp now: only a reader of the stamp can still say inclusive.
        $stampedProduct->update(['tax_type' => 'exclusive']);

        $service = app(ReturnBillShareService::class);
        $stampedLine = $sale->details()->with('product')->orderBy('id')->firstOrFail();

        $this->assertFalse($service->isExclusiveLine($sale, $stampedLine));
        // The legacy line follows its product now (the documented limit), not the stamp it never had.
        $this->assertFalse($service->isExclusiveLine($sale, $legacyLine->fresh('product')));
    }

    // E10: the form's per-line flag uses the snapshot first, the product only for a legacy line.
    public function test_the_return_form_flags_a_stamped_line_from_its_snapshot(): void
    {
        $this->withoutVite();
        $product = $this->product(111000, 'inclusive', 11);
        $this->cart($product, 1);
        $this->checkout(['cash' => 200000])->assertSessionHasNoErrors();
        $sale = Transaction::sole();

        $product->update(['tax_type' => 'exclusive']);

        $this->actingAs($this->cashier)->get(route('sales-returns.create', $sale))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('transaction.details.0.exclusive', false));
    }

    public function test_the_return_form_flags_a_legacy_line_from_the_product(): void
    {
        $this->withoutVite();
        $product = $this->product(111000, 'inclusive', 11);
        $sale = $this->legacySale($product, 111000);

        $this->actingAs($this->cashier)->get(route('sales-returns.create', $sale))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('transaction.details.0.exclusive', false));
    }

    // TC-6 (#582): both channels weigh the refund by the frozen line. The API return is the one the review found untested.
    public function test_the_api_return_weights_tax_by_the_line_snapshot(): void
    {
        $product = $this->product(111000, 'inclusive', 11);
        $this->cart($product, 1);
        $this->checkout(['cash' => 200000])->assertSessionHasNoErrors();
        $sale = Transaction::sole();
        $product->update(['tax_type' => 'exclusive']);

        Sanctum::actingAs($this->cashier, ['sales-returns-create']);
        $this->postJson('/api/v1/sales-returns', [
            'transaction_id' => $sale->id,
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $sale->details()->sole()->id,
                'qty_return' => 1,
                'return_reason' => 'Rusak',
            ]],
        ])->assertCreated();

        $return = SalesReturn::sole();
        $this->assertSame(0, (int) $return->tax_refunded);
        $this->assertSame(111000, (int) $return->total_return_amount);
    }

    // TC-6: the web return through its own HTTP route, not only the service.
    public function test_the_web_return_weights_tax_by_the_line_snapshot(): void
    {
        $product = $this->product(111000, 'inclusive', 11);
        $this->cart($product, 1);
        $this->checkout(['cash' => 200000])->assertSessionHasNoErrors();
        $sale = Transaction::sole();
        $product->update(['tax_type' => 'exclusive']);

        $this->actingAs($this->cashier)
            ->post(route('sales-returns.store', $sale), [
                'return_type' => 'refund_cash',
                'items' => [[
                    'transaction_detail_id' => $sale->details()->sole()->id,
                    'qty_return' => 1,
                    'return_reason' => 'Rusak',
                ]],
            ])->assertSessionHasNoErrors();

        $return = SalesReturn::sole();
        $this->assertSame(0, (int) $return->tax_refunded);
        $this->assertSame(111000, (int) $return->total_return_amount);
    }

    private function recordCompleted(Transaction $sale, int $itemValue, int $service, int $tax): SalesReturn
    {
        return SalesReturn::create([
            'code' => 'SR-'.Str::upper(Str::random(6)),
            'transaction_id' => $sale->id,
            'status' => 'completed',
            'return_type' => 'refund_cash',
            'refund_amount' => $itemValue + $service + $tax,
            'credited_amount' => 0,
            'service_refunded' => $service,
            'tax_refunded' => $tax,
            'total_return_amount' => $itemValue + $service + $tax,
            'completed_at' => now(),
        ]);
    }

    /** A sale with one line: stamped (#582 code) or legacy (columns NULL), with the #578 bill fields. */
    private function legacySale(Product $product, int $price, bool $stamp = false): Transaction
    {
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id, 'invoice' => 'TRX-'.Str::upper(Str::random(8)),
            'cash' => 200000, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'service_charge' => 0,
            'tax_kind' => 'ppn', 'tax_rate' => 11, 'tax_total' => 22000, 'tax_included' => 11000, 'tax_included_rate' => 11,
            'tax_base' => 201000, 'grand_total' => 222000, 'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $sale->details()->create([
            'product_id' => $product->id, 'qty' => 1, 'conversion_factor' => 1, 'base_unit_price' => $price,
            'unit_price' => $price, 'price' => $price, 'cost_total' => 5000,
        ] + ($stamp ? ['tax_type' => $product->tax_type, 'tax_rate' => $product->tax_rate] : []));

        return $sale;
    }

    private function product(int $sellPrice, string $taxType, float $taxRate): Product
    {
        $category = Category::create(['name' => 'K '.Str::random(5), 'image' => '', 'description' => '']);
        $product = Product::create([
            'title' => 'P '.Str::random(5), 'barcode' => 'SRL-'.Str::upper(Str::random(8)),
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
