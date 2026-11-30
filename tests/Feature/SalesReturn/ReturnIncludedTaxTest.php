<?php

namespace Tests\Feature\SalesReturn;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * #611: a return of a tax-inclusive line gives back the PPN the sale recorded inside its price, in proportion to
 * the units returned, at the rate frozen on the line. The refund amount is unchanged (the customer paid the
 * inclusive price); exclusive lines and PB1 are unchanged; a full return of an inclusive sale nets profit 0 (BR-5).
 */
class ReturnIncludedTaxTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        foreach ([
            'transactions-access',
            'cashier-shifts-access',
            'cashier-shifts-open',
            'cashier-shifts-close',
            'sales-returns-access',
            'sales-returns-create',
            'sales-returns-complete',
        ] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->outlet = Outlet::create([
            'code' => 'RIT-'.Str::upper(Str::random(4)), 'name' => 'Included PPN Return', 'is_active' => true,
        ]);
        $this->warehouse = Warehouse::create([
            'code' => 'WH-RIT', 'name' => 'Gudang', 'status' => 'active', 'outlet_id' => $this->outlet->id,
        ]);
        $this->user = User::factory()->create();
        $this->user->givePermissionTo([
            'transactions-access',
            'cashier-shifts-access',
            'cashier-shifts-open',
            'cashier-shifts-close',
            'sales-returns-access',
            'sales-returns-create',
            'sales-returns-complete',
        ]);
        $this->user->outlets()->attach($this->outlet->id, ['is_default' => true]);

        app(CashierShiftService::class)->openShift($this->user, $this->user, 100000, null, $this->warehouse->id);
    }

    // E1, BR-1: 111.000 inclusive at 11 % gives back the 11.000 PPN inside it; the refund stays 111.000.
    public function test_full_return_gives_back_the_included_ppn(): void
    {
        $sale = $this->checkoutSale($this->product(111000, 'inclusive', 11), 1);

        $return = $this->complete($this->draft($sale, [$this->item($sale->details()->sole(), 1)]));

        $this->assertSame(11000, (int) $return->tax_included_refunded);
        $this->assertSame(0, (int) $return->tax_refunded);
        $this->assertSame(111000, (int) $return->total_return_amount);
        $this->assertSame(111000, (int) $return->refund_amount);
    }

    // E2, TC-3: 3 x 37.000; the running share gives 3.667 + 3.666 + 3.667 = the line's 11.000 PPN, any order.
    public function test_partial_returns_add_up_to_the_lines_ppn(): void
    {
        $sale = $this->checkoutSale($this->product(37000, 'inclusive', 11), 3);
        $detail = $sale->details()->sole();

        $returned = [];
        foreach ([1, 2, 3] as $ignored) {
            $returned[] = (int) $this->complete($this->draft($sale, [$this->item($detail, 1)]))->tax_included_refunded;
        }

        $this->assertSame([3667, 3666, 3667], $returned);
        $this->assertSame(111000, (int) SalesReturn::sum('total_return_amount'));
        $this->assertSame(11000, (int) SalesReturn::sum('tax_included_refunded'));
    }

    // E3, BR-1: the sale charged its PPN before the manual discount, so the return gives that figure back; the
    // refund stays net (111.000 - 11.000 = 100.000).
    public function test_discounted_sale_gives_back_the_ppn_it_recorded(): void
    {
        $sale = $this->checkoutSale($this->product(111000, 'inclusive', 11), 1, ['discount' => 11000]);

        $return = $this->complete($this->draft($sale, [$this->item($sale->details()->sole(), 1)]));

        $this->assertSame(11000, (int) $return->tax_included_refunded);
        $this->assertSame(100000, (int) $return->total_return_amount);
        $this->assertSame(100000, (int) $return->refund_amount);
    }

    // #611, BR-5: a bill-level discount lowers the profit but not the PPN the sale recorded; a full restocked
    // return mirrors both, leaving the sale's ledger at 0 and giving back the PPN the sale recorded.
    public function test_a_discounted_inclusive_sale_returned_in_full_gives_back_the_recorded_ppn(): void
    {
        $product = $this->product(111000, 'inclusive', 11);
        $product->update(['buy_price' => 100000]);

        $sale = $this->checkoutSale($product, 1, ['discount' => 5000]);
        $return = $this->complete($this->draft($sale, [$this->item($sale->details()->sole(), 1)]));

        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
        $this->assertSame((int) $sale->fresh()->tax_included, (int) $return->tax_included_refunded);
    }

    // E4: vouchers and redeemed points lower the refund, never the PPN the sale recorded.
    public function test_points_and_voucher_do_not_move_the_included_ppn(): void
    {
        [$sale, $details] = $this->sale(
            [['price' => 111000, 'qty' => 1, 'product_tax_type' => 'inclusive', 'product_tax_rate' => 11, 'tax_type' => 'inclusive', 'tax_rate' => 11]],
            ['tax_included' => 11000, 'tax_rate' => 11, 'tax_total' => 11000, 'tax_base' => 100000,
                'discount' => 1000, 'loyalty_discount_total' => 2000, 'customer_voucher_discount' => 3000],
        );

        $return = $this->complete($this->draft($sale, [$this->item($details[0], 1)]));

        $this->assertSame(11000, (int) $return->tax_included_refunded);
        $this->assertSame(105000, (int) $return->total_return_amount);
    }

    // E5, BR-4: PB1 takes its tax on top and is not PPN-inclusive; it writes 0, never NULL, and refunds as today.
    public function test_pb1_sale_gives_back_no_included_ppn(): void
    {
        [$sale, $details] = $this->sale(
            [['price' => 111000, 'qty' => 1, 'product_tax_type' => 'inclusive', 'product_tax_rate' => 11, 'tax_type' => 'inclusive', 'tax_rate' => 11]],
            ['tax_kind' => 'pb1', 'tax_rate' => 10, 'tax_total' => 11100],
        );

        $return = $this->complete($this->draft($sale, [$this->item($details[0], 1)]));

        $this->assertSame(0, (int) $return->tax_included_refunded);
        $this->assertSame(11100, (int) $return->tax_refunded);
    }

    // E6, BR-4: an exclusive line refunds its added PPN and writes 0 included PPN.
    public function test_exclusive_return_is_unchanged(): void
    {
        $sale = $this->checkoutSale($this->product(100000, 'exclusive', 11), 1);

        $return = $this->complete($this->draft($sale, [$this->item($sale->details()->sole(), 1)]));

        $this->assertSame(0, (int) $return->tax_included_refunded);
        $this->assertSame(11000, (int) $return->tax_refunded);
        $this->assertSame(111000, (int) $return->total_return_amount);
    }

    // E7: a mixed sale sends the inclusive line's PPN to the new column and the exclusive line's added PPN to
    // `tax_refunded`; together they refund what the bill took.
    public function test_mixed_sale_splits_added_and_included_ppn(): void
    {
        $inclusive = $this->product(111000, 'inclusive', 11);
        $exclusive = $this->product(100000, 'exclusive', 11);
        $this->addToCart($inclusive, 1);
        $this->addToCart($exclusive, 1);
        $sale = $this->checkout();
        [$inclusiveLine, $exclusiveLine] = $sale->details()->orderBy('id')->get()->all();

        $first = $this->complete($this->draft($sale, [$this->item($inclusiveLine, 1)]));
        $second = $this->complete($this->draft($sale, [$this->item($exclusiveLine, 1)]));

        $this->assertSame(11000, (int) $first->tax_included_refunded);
        $this->assertSame(0, (int) $first->tax_refunded);
        $this->assertSame(0, (int) $second->tax_included_refunded);
        $this->assertSame(11000, (int) $second->tax_refunded);
        $this->assertSame(11000, (int) SalesReturn::sum('tax_included_refunded'));
        $this->assertSame(11000, (int) SalesReturn::sum('tax_refunded'));
    }

    // E8: a line from before the snapshot reads the product's rate; while the product is unchanged the figure holds.
    public function test_line_without_snapshot_uses_the_product_rate(): void
    {
        [$sale, $details] = $this->sale(
            [['price' => 111000, 'qty' => 1, 'product_tax_type' => 'inclusive', 'product_tax_rate' => 11]],
            ['tax_included' => 11000, 'tax_rate' => 11, 'tax_total' => 11000, 'tax_base' => 100000],
        );

        $return = $this->complete($this->draft($sale, [$this->item($details[0], 1)]));

        $this->assertSame(11000, (int) $return->tax_included_refunded);
    }

    // E9, TC-4: a legacy line whose product rate was raised after the sale computes more than the sale took; the
    // clamp holds the total at the sale's `tax_included`.
    public function test_clamp_never_exceeds_the_sale_ppn(): void
    {
        [$sale, $details] = $this->sale(
            [['price' => 111000, 'qty' => 1]],
            ['tax_included' => 11000, 'tax_rate' => 11, 'tax_total' => 11000, 'tax_base' => 100000],
        );
        $details[0]->product->update(['tax_type' => 'inclusive', 'tax_rate' => 22]);

        $return = $this->complete($this->draft($sale, [$this->item($details[0], 1)]));

        $this->assertSame(11000, (int) $return->tax_included_refunded);
    }

    // E11, TC-11: an old return keeps its NULL; a new return of the rest of the line gives back only its own units.
    public function test_old_return_is_untouched_and_the_rest_is_netted(): void
    {
        $sale = $this->checkoutSale($this->product(55500, 'inclusive', 11), 2);
        $detail = $sale->details()->sole();

        $legacy = $this->recordCompletedLegacy($sale, $detail, 1, 55500);
        $return = $this->complete($this->draft($sale, [$this->item($detail, 1)]));

        $this->assertNull($legacy->fresh()->tax_included_refunded);
        $this->assertSame(5500, (int) $return->tax_included_refunded);
        $this->assertSame(55500, (int) $return->total_return_amount);
    }

    // E13: an inclusive line at rate 0 has no PPN inside it and gives back 0.
    public function test_zero_rate_inclusive_line_gives_back_zero(): void
    {
        $sale = $this->checkoutSale($this->product(111000, 'inclusive', 0), 1);

        $return = $this->complete($this->draft($sale, [$this->item($sale->details()->sole(), 1)]));

        $this->assertSame(0, $return->tax_included_refunded);
        $this->assertSame(0, $return->tax_refunded);
    }

    // P2, BR-5: the sale recorded 111.000 - 11.000 PPN - 10.000 cost = 90.000; a full restocked return mirrors it,
    // a return that does not restock keeps the cost.
    public function test_full_return_of_an_inclusive_sale_sums_to_zero_profit(): void
    {
        $restocked = $this->checkoutSale($this->product(55500, 'inclusive', 11), 2);
        $this->complete($this->draft($restocked, [$this->item($restocked->details()->sole(), 2)]));

        $notRestocked = $this->checkoutSale($this->product(55500, 'inclusive', 11), 2);
        $this->complete($this->draft($notRestocked, [$this->item($notRestocked->details()->sole(), 2, restock: false)]));

        $this->assertSame(0, (int) $restocked->fresh()->profits()->sum('total'));
        $this->assertSame(-10000, (int) $notRestocked->fresh()->profits()->sum('total'));
    }

    // E18, TC-5: the API completion writes the same figure through the same transaction.
    public function test_api_complete_writes_the_same_figure(): void
    {
        $sale = $this->checkoutSale($this->product(111000, 'inclusive', 11), 1);
        $draft = $this->draft($sale, [$this->item($sale->details()->sole(), 1)]);

        Sanctum::actingAs($this->user, ['*']);
        $this->postJson(route('api.sales-returns.complete', $draft))
            ->assertOk()
            ->assertJsonPath('data.tax_included_refunded', 11000);

        $this->assertSame(11000, (int) $draft->fresh()->tax_included_refunded);
    }

    // E20: whole rupiah at a large line value (3.333.330.000 inclusive gives 330.330.000 PPN), no float drift.
    public function test_the_column_holds_whole_rupiah_at_a_large_amount(): void
    {
        // Large but inside the app's own integer columns: 111.111.111 inclusive gives 11.011.011 PPN exactly.
        [$sale, $details] = $this->sale(
            [['price' => 111111111, 'qty' => 1, 'product_tax_type' => 'inclusive', 'product_tax_rate' => 11, 'tax_type' => 'inclusive', 'tax_rate' => 11]],
            ['tax_included' => 11011011, 'tax_rate' => 11, 'tax_total' => 11011011, 'tax_base' => 100100100],
        );

        $return = $this->complete($this->draft($sale, [$this->item($details[0], 1)]));

        $this->assertSame(11011011, $return->fresh()->tax_included_refunded);
    }

    // --- helpers -----------------------------------------------------------------------------------------

    private function product(int $sellPrice, string $taxType, float $taxRate): Product
    {
        $category = Category::create(['name' => 'K '.Str::random(5), 'image' => '', 'description' => '']);
        $product = Product::create([
            'category_id' => $category->id, 'title' => 'P '.Str::random(5),
            'barcode' => 'RIT-'.Str::upper(Str::random(8)), 'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'image' => '', 'description' => '', 'buy_price' => 5000, 'sell_price' => $sellPrice,
            'stock' => 100, 'tax_type' => $taxType, 'tax_rate' => $taxRate,
            'min_stock' => 0, 'max_stock' => 1000, 'is_composite' => false,
        ]);
        $product->warehouses()->attach($this->warehouse->id, ['stock' => 100]);

        return $product;
    }

    private function addToCart(Product $product, int $qty): void
    {
        Cart::create([
            'cashier_id' => $this->user->id, 'warehouse_id' => $this->warehouse->id,
            'product_id' => $product->id, 'qty' => $qty, 'price' => $product->sell_price * $qty,
        ]);
    }

    private function checkoutSale(Product $product, int $qty, array $body = []): Transaction
    {
        $this->addToCart($product, $qty);

        return $this->checkout($body);
    }

    private function checkout(array $body = []): Transaction
    {
        $this->actingAs($this->user)->post(route('transactions.store'), $body + [
            'discount' => 0, 'shipping_cost' => 0, 'grand_total' => 999999, 'cash' => 1000000,
        ])->assertSessionHasNoErrors();

        return Transaction::latest('id')->firstOrFail();
    }

    /**
     * A sale written directly, for the states checkout cannot arrange (PB1, a legacy line, bill-level discounts).
     *
     * @param  array<int, array{price:int, qty:int, cost?:int, tax_type?:string|null, tax_rate?:float|null, product_tax_type?:string, product_tax_rate?:float}>  $lines
     * @param  array<string, mixed>  $bill
     * @return array{0: Transaction, 1: array<int, TransactionDetail>}
     */
    private function sale(array $lines, array $bill = []): array
    {
        $subtotal = array_sum(array_column($lines, 'price'));
        $transaction = Transaction::create([
            'cashier_id' => $this->user->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-'.Str::upper(Str::random(8)),
            'cash' => 0,
            'change' => 0,
            'discount' => (int) ($bill['discount'] ?? 0),
            'loyalty_discount_total' => (int) ($bill['loyalty_discount_total'] ?? 0),
            'customer_voucher_discount' => (int) ($bill['customer_voucher_discount'] ?? 0),
            'service_charge' => 0,
            'shipping_cost' => 0,
            'tax_kind' => $bill['tax_kind'] ?? 'ppn',
            'tax_rate' => $bill['tax_rate'] ?? 0,
            'tax_total' => $bill['tax_total'] ?? 0,
            'tax_included' => $bill['tax_included'] ?? 0,
            'tax_base' => $bill['tax_base'] ?? 0,
            'grand_total' => $bill['grand_total'] ?? $subtotal,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);

        $details = [];
        foreach ($lines as $line) {
            $product = $this->product(10000, $line['product_tax_type'] ?? 'exclusive', $line['product_tax_rate'] ?? 0);
            $details[] = $transaction->details()->create([
                'product_id' => $product->id,
                'qty' => $line['qty'],
                'conversion_factor' => 1,
                'base_unit_price' => 10000,
                'unit_price' => 10000,
                'price' => $line['price'],
                'cost_total' => $line['cost'] ?? 0,
                'tax_type' => $line['tax_type'] ?? null,
                'tax_rate' => $line['tax_rate'] ?? null,
            ]);
        }

        return [$transaction->fresh('details'), $details];
    }

    /** @return array{transaction_detail_id:int, qty_return:int, return_reason:string, restock_to_inventory:bool} */
    private function item(TransactionDetail $detail, int $qty, bool $restock = true): array
    {
        return [
            'transaction_detail_id' => $detail->id,
            'qty_return' => $qty,
            'return_reason' => 'Kemasan rusak',
            'restock_to_inventory' => $restock,
        ];
    }

    private function draft(Transaction $sale, array $items, string $returnType = 'refund_cash'): SalesReturn
    {
        $this->actingAs($this->user)->post(route('sales-returns.store', $sale), [
            'return_type' => $returnType,
            'items' => $items,
        ])->assertSessionHasNoErrors();

        return SalesReturn::latest('id')->firstOrFail();
    }

    private function complete(SalesReturn $salesReturn): SalesReturn
    {
        $this->actingAs($this->user)->post(route('sales-returns.complete', $salesReturn))->assertSessionHasNoErrors();

        return $salesReturn->fresh();
    }

    /** A return completed before #611: its figures, and its NULL included PPN, stay as recorded. */
    private function recordCompletedLegacy(Transaction $sale, TransactionDetail $detail, int $qty, int $total): SalesReturn
    {
        $salesReturn = SalesReturn::create([
            'code' => 'SR-OLD-'.Str::upper(Str::random(6)),
            'transaction_id' => $sale->id,
            'warehouse_id' => $sale->warehouse_id,
            'status' => 'completed',
            'return_type' => 'refund_cash',
            'refund_amount' => $total,
            'credited_amount' => 0,
            'service_refunded' => 0,
            'tax_refunded' => 0,
            'discount_deducted' => 0,
            'total_return_amount' => $total,
            'completed_at' => now(),
        ]);
        $salesReturn->items()->create([
            'transaction_detail_id' => $detail->id,
            'product_id' => $detail->product_id,
            'qty_sold' => $detail->qty,
            'qty_returned_before' => 0,
            'qty_return' => $qty,
            'unit_price' => (int) round($detail->price / max(1, (int) $detail->qty)),
            'subtotal' => $total,
            'return_reason' => 'Retur lama',
            'restock_to_inventory' => true,
        ]);

        return $salesReturn;
    }
}
