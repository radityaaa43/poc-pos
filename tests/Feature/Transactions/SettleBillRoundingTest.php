<?php

namespace Tests\Feature\Transactions;

use App\Models\Category;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\TransactionSettlementService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** REQ-010 AC-09: settling a bill in cash rounds what it asks, after a partial return too. */
class SettleBillRoundingTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private Product $food;

    private Product $plain;

    private DiningTable $table;

    private int $shiftId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);

        $this->cashier = User::factory()->create();
        $this->cashier->markEmailAsVerified();
        $this->cashier->givePermissionTo([
            'transactions-access', 'cashier-shifts-access', 'dine-orders-process',
            'sales-returns-access', 'sales-returns-create', 'sales-returns-complete',
        ]);

        $this->outlet = Outlet::create(['code' => 'MAL', 'name' => 'Outlet Mall', 'is_sales_enabled' => true]);
        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
            'outlet_id' => $this->outlet->id,
        ]);

        $category = Category::create(['name' => 'Dine', 'image' => '', 'description' => '']);
        $this->food = $this->product('Sate', 'SATE', 12125, $category);
        $this->plain = $this->product('Air', 'AIR', 5000, $category);
        $this->table = DiningTable::create(['name' => 'Meja 7', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);

        $this->shiftId = app(CashierShiftService::class)
            ->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id)->id;

        $this->actingAs($this->cashier);
    }

    private function product(string $title, string $code, int $price, Category $category): Product
    {
        $product = Product::create([
            'title' => $title, 'sku' => 'SKU-'.$code, 'barcode' => 'BC-'.$code, 'buy_price' => 2000,
            'sell_price' => $price, 'stock' => 20, 'image' => 'products/t.jpg', 'description' => 'x',
            'tax_rate' => 0, 'category_id' => $category->id,
        ]);
        $this->warehouse->products()->attach($product->id, ['stock' => 20]);

        return $product;
    }

    private function rounding(int $unit): void
    {
        Setting::setForOutlet('cash_rounding_unit', (string) $unit, $this->outlet);
    }

    public function test_settle(): void
    {
        $this->rounding(100);

        $bill = Transaction::create([
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $this->shiftId,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-SETTLE-RND',
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 25150,
            'payment_method' => 'pay_later',
            'payment_status' => 'unpaid',
            'is_pay_later' => true,
        ]);

        $settled = app(TransactionSettlementService::class)->settle($bill, $this->cashier, [
            ['method' => 'cash', 'amount' => 25150, 'cash_received' => 25200],
        ]);

        // 25.150 at unit 100 asks 25.200: +50, kept apart from the bill.
        $this->assertSame(25150, (int) $settled->grand_total);
        $this->assertSame(50, (int) $settled->cash_rounding);
        $this->assertSame(25200, (int) $settled->cash);
        $this->assertSame(0, (int) $settled->change);
        $this->assertSame('paid', $settled->payment_status);
        $this->assertSame(50, (int) $settled->tenders()->sole()->rounding);
    }

    public function test_dine_pay_after_return(): void
    {
        $this->rounding(500);

        // A 29.250 bill (2 x 12.125 + 5.000); the counter pays what it still owes after a 5.000 line is returned.
        $order = DineOrder::create([
            'dine_table_id' => $this->table->id, 'cashier_id' => $this->cashier->id,
            'status' => DineOrder::STATUS_SUBMITTED, 'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 29250, 'item_count' => 3,
        ]);
        $order->items()->create(['product_id' => $this->food->id, 'qty' => 2, 'price' => 12125]);
        $order->items()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => 5000]);
        app(DineOrderService::class)->accept($order);

        $bill = Transaction::findOrFail($order->fresh()->transaction_id);
        $this->returnLine($bill, $this->plain);

        // Remaining 24.250 at unit 500 asks 24.500: +250 on the paying shift's sale.
        $this->post(route('dine-orders.pay', $order->id), [
            'tenders' => [['method' => 'cash', 'amount' => 24250, 'cash_received' => 24500]],
        ])->assertSessionHasNoErrors();

        $bill->refresh();
        $this->assertSame('paid', $bill->payment_status);
        $this->assertSame(29250, (int) $bill->grand_total);
        $this->assertSame(250, (int) $bill->cash_rounding);
        $this->assertSame(24500, (int) $bill->cash);
        $this->assertSame(0, (int) $bill->change);
        $this->assertSame(250, (int) $bill->tenders()->sole()->rounding);
        $this->assertSame(24250, (int) $bill->tenders()->sole()->amount);
    }

    private function returnLine(Transaction $bill, Product $product): void
    {
        $this->actingAs($this->cashier)->post(route('sales-returns.store', $bill), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $bill->details()->where('product_id', $product->id)->sole()->id,
                'qty_return' => 1, 'return_reason' => 'Batal', 'restock_to_inventory' => false,
            ]],
        ])->assertSessionHasNoErrors();

        $return = SalesReturn::latest('id')->firstOrFail();
        $this->actingAs($this->cashier)->post(route('sales-returns.complete', $return))->assertSessionHasNoErrors();
        $this->assertSame('completed', $return->fresh()->status);
    }
}
