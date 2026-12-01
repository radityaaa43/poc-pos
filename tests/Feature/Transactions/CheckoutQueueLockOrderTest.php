<?php

namespace Tests\Feature\Transactions;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\KitchenIntakeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesCreditData;
use Tests\TestCase;

/** #670 TC-2: the queue counter is the last row a checkout locks, and an unnumbered sale never touches it. */
class CheckoutQueueLockOrderTest extends TestCase
{
    use MakesCreditData, RefreshDatabase;

    private User $cashier;

    private Warehouse $warehouse;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        // It runs after the checkout commits, in a transaction of its own: its locks are not the sale's.
        $this->mock(KitchenIntakeService::class)->shouldIgnoreMissing();

        $outlet = Outlet::create(['code' => 'OUT-1', 'name' => 'Outlet 1', 'is_active' => true]);
        $this->warehouse = Warehouse::create(['code' => 'WH-1', 'name' => 'Gudang 1', 'status' => 'active', 'outlet_id' => $outlet->id]);
        $this->product = Product::create([
            'title' => 'Produk Kasir', 'barcode' => 'QL-001', 'sku' => 'SKU-QL-001', 'image' => '', 'description' => '',
            'buy_price' => 5000, 'sell_price' => 10000, 'stock' => 200, 'tax_type' => 'exclusive', 'tax_rate' => 0,
            'needs_preparation' => true,
            'category_id' => Category::create(['name' => 'Kategori', 'image' => '', 'description' => ''])->id,
        ]);
        $this->product->warehouses()->attach($this->warehouse->id, ['stock' => 200]);

        $this->cashier = $this->userWith('transactions-access', 'cashier-shifts-access');
        $this->cashier->markEmailAsVerified();
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        Setting::setForOutlet('queue_enabled', '1', $outlet);
    }

    public function test_the_counter_is_locked_after_the_stock_rows(): void
    {
        // Twice: the outlet's first numbered sale creates the counter, the second only locks it.
        foreach (['first', 'second'] as $sale) {
            [$steps, $queries] = $this->checkoutSteps('in_store');
            $names = array_column($steps, 0);
            $stock = array_keys($names, 'stock', true);
            $counter = array_keys($names, 'queue_counter', true);

            $this->assertNotEmpty($stock, "{$sale}: stock rows are read");
            $this->assertNotEmpty($counter, "{$sale}: the counter is read");
            $this->assertSame('shift', $names[0], "{$sale}: the shift stays first");
            $this->assertLessThan($counter[0], max($stock), "{$sale}: no stock row after the counter");

            if (DB::getDriverName() === 'mysql') {
                $locking = array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'for update')));
                $this->assertStringContainsString('queue_counters', end($locking), "{$sale}: nothing is locked after the counter");
            }
        }
    }

    public function test_an_unnumbered_sale_takes_no_counter_step(): void
    {
        [$steps, $queries] = $this->checkoutSteps('delivery');

        $this->assertNotEmpty($steps);
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'queue_counters'))));
    }

    /** @return array{0: list<array{0: string, 1: string}>, 1: list<string>} the lock steps and every query inside the checkout transaction */
    private function checkoutSteps(string $orderType): array
    {
        Cart::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id, 'qty' => 1, 'price' => 10000,
        ]);

        $steps = $queries = [];
        $inside = DB::transactionLevel() + 1;
        $listening = true;
        DB::listen(function ($query) use (&$steps, &$queries, &$listening, $inside) {
            if (! $listening || DB::transactionLevel() < $inside) {
                return;
            }
            $queries[] = strtolower($query->sql);
            // Anchored at the start: the request also runs summary subqueries that mention these tables.
            $patterns = [
                'shift' => '/^select \* from [`"]cashier_shifts[`"]/i',
                'stock' => '/^select \* from [`"](product_warehouse|products|product_batches)[`"]/i',
                'queue_counter' => '/^select \* from [`"]queue_counters[`"]/i',
            ];
            foreach ($patterns as $step => $pattern) {
                if (preg_match($pattern, $query->sql)) {
                    $steps[] = [$step, $query->sql];
                }
            }
        });

        $this->actingAs($this->cashier)
            ->from(route('transactions.index'))
            ->post(route('transactions.store'), ['cash' => 10000, 'discount' => 0, 'order_type' => $orderType])
            ->assertSessionHasNoErrors();
        $listening = false;

        return [$steps, $queries];
    }
}
