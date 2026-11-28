<?php

namespace Tests\Feature\Transactions;

use App\Models\Category;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** #582: the two accessors behind every reader, and what a row without a snapshot reads. */
class TransactionDetailTaxSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_stamped_line_reads_its_own_type_and_rate(): void
    {
        $line = $this->line(['tax_type' => 'inclusive', 'tax_rate' => '11.00'], productType: 'exclusive', productRate: '5.00');

        $this->assertSame('inclusive', $line->chargedTaxType());
        $this->assertSame(11.0, $line->chargedTaxRate());
    }

    public function test_a_line_without_a_snapshot_falls_back_to_the_product(): void
    {
        $line = $this->line([], productType: 'inclusive', productRate: '11.00');

        // MySQL and SQLite both hand the decimal cast back as a string.
        $this->assertNull($line->tax_type);
        $this->assertSame('inclusive', $line->chargedTaxType());
        $this->assertSame(11.0, $line->chargedTaxRate());
    }

    public function test_a_line_without_a_snapshot_or_a_product_reads_exclusive_and_zero(): void
    {
        $sale = Transaction::create([
            'cashier_id' => User::factory()->create()->id, 'invoice' => 'TRX-EMPTY',
            'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => 0,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $line = $sale->details()->create([
            'product_id' => 0, 'qty' => 1, 'conversion_factor' => 1, 'base_unit_price' => 0,
            'unit_price' => 0, 'price' => 0, 'cost_total' => 0,
        ]);

        $this->assertSame('exclusive', $line->chargedTaxType());
        $this->assertSame(0.0, $line->chargedTaxRate());
    }

    private function line(array $snapshot, string $productType, string $productRate): TransactionDetail
    {
        $category = Category::create(['name' => 'Kategori', 'image' => '', 'description' => '']);
        $product = Product::create([
            'title' => 'P', 'barcode' => 'B-'.uniqid(), 'sku' => 'S-'.uniqid(), 'image' => '', 'description' => '',
            'buy_price' => 1000, 'sell_price' => 10000, 'stock' => 10, 'category_id' => $category->id,
            'tax_type' => $productType, 'tax_rate' => $productRate,
        ]);
        $sale = Transaction::create([
            'cashier_id' => User::factory()->create()->id, 'invoice' => 'TRX-'.uniqid(),
            'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => 0,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);

        return $sale->details()->create($snapshot + [
            'product_id' => $product->id, 'qty' => 1, 'conversion_factor' => 1, 'base_unit_price' => 10000,
            'unit_price' => 10000, 'price' => 10000, 'cost_total' => 1000,
        ])->fresh('product');
    }
}
