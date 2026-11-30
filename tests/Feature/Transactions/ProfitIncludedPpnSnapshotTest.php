<?php

namespace Tests\Feature\Transactions;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ProfitLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #582: an inclusive line's included PPN comes from the stamp the line carries, not from a product edited after the
 * sale. Only a line from before the snapshot falls back to the product (the documented limit).
 */
class ProfitIncludedPpnSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_stamped_line_keeps_its_included_ppn_after_the_product_is_edited(): void
    {
        $outlet = $this->outletAndWarehouse();
        $product = $this->product('inclusive', 11);
        $sale = $this->sale($outlet);
        $line = $this->line($sale, $product, stamped: true);

        $product->update(['tax_type' => 'exclusive', 'tax_rate' => 0]);

        // The stamp still says inclusive 11, so the line keeps the 11.000 inside its 111.000 price.
        $this->assertSame(11000, app(ProfitLedgerService::class)->includedPpn($product->fresh(), 111000, $outlet, 'ppn', $line));
        // A line written before the snapshot has none: it follows the product now, the documented limit.
        $legacy = $this->line($sale, $product, stamped: false);
        $this->assertSame(0, app(ProfitLedgerService::class)->includedPpn($product->fresh(), 111000, $outlet, 'ppn', $legacy));
    }

    private function outletAndWarehouse(): Outlet
    {
        $outlet = Outlet::create(['code' => 'PIS', 'name' => 'Profit Snapshot', 'is_active' => true]);
        Warehouse::create(['code' => 'WH-PIS', 'name' => 'Gudang', 'status' => 'active', 'outlet_id' => $outlet->id]);

        return $outlet;
    }

    private function product(string $taxType, float $rate): Product
    {
        $category = Category::create(['name' => 'K '.Str::random(5), 'image' => '', 'description' => '']);

        return Product::create([
            'title' => 'P '.Str::random(5), 'barcode' => 'PIS-'.Str::upper(Str::random(8)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)), 'image' => '', 'description' => '',
            'buy_price' => 5000, 'sell_price' => 111000, 'stock' => 10, 'category_id' => $category->id,
            'tax_type' => $taxType, 'tax_rate' => $rate,
        ]);
    }

    private function sale(Outlet $outlet): Transaction
    {
        return Transaction::create([
            'cashier_id' => User::factory()->create()->id,
            'warehouse_id' => Warehouse::where('outlet_id', $outlet->id)->value('id'),
            'invoice' => 'TRX-'.Str::upper(Str::random(8)), 'cash' => 0, 'change' => 0, 'discount' => 0,
            'grand_total' => 111000, 'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
    }

    private function line(Transaction $sale, Product $product, bool $stamped): TransactionDetail
    {
        return $sale->details()->create([
            'product_id' => $product->id, 'qty' => 1, 'conversion_factor' => 1, 'base_unit_price' => 111000,
            'unit_price' => 111000, 'price' => 111000, 'cost_total' => 5000,
        ] + ($stamped ? ['tax_type' => 'inclusive', 'tax_rate' => 11] : []));
    }
}
