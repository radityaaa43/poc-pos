<?php

namespace Tests\Feature\Reports;

use App\Models\Category;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\QrPaymentReportService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

// REQ-005 success metrics: the QR online-payment figures for one outlet and month.
class QrPaymentReportTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Warehouse $warehouse;

    private Product $food;

    private DiningTable $table;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-05-10 12:00:00');
        $outlet = Outlet::create(['code' => 'OUT', 'name' => 'Outlet', 'is_active' => true]);
        $this->warehouse = Warehouse::create(['code' => 'WH', 'name' => 'Gudang', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0, 'outlet_id' => $outlet->id]);
        $category = Category::create(['name' => 'Kategori', 'image' => 'categories/t.jpg', 'description' => 'x']);
        $this->food = Product::create([
            'title' => 'Rujak', 'sku' => 'SKU-R', 'barcode' => 'BC-R', 'buy_price' => 2000, 'sell_price' => 25000, 'stock' => 50,
            'image' => 'products/t.jpg', 'description' => 'x', 'tax_rate' => 0, 'category_id' => $category->id, 'needs_preparation' => true,
        ]);
        $this->food->warehouses()->attach($this->warehouse->id, ['stock' => 50]);
        $this->table = DiningTable::create(['name' => 'Meja 7', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
        $this->cashier = User::factory()->create();
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An accepted QR bill of the sentinel's month, then forced to the given payment state. */
    private function bill(string $method, string $status, array $extra = []): Transaction
    {
        $order = DineOrder::create([
            'dine_table_id' => $this->table->id, 'cashier_id' => $this->cashier->id, 'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(), 'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 25000, 'item_count' => 1,
        ]);
        $order->items()->create(['product_id' => $this->food->id, 'qty' => 1, 'price' => 25000]);
        app(DineOrderService::class)->accept($order);

        $bill = $order->fresh()->transaction;
        $bill->forceFill(['payment_method' => $method, 'payment_status' => $status, 'is_pay_later' => false] + $extra)->save();

        return $bill->fresh();
    }

    private function summary(): array
    {
        return app(QrPaymentReportService::class)->monthSummary([$this->warehouse->id], Carbon::parse('2026-05-01'));
    }

    public function test_a_guest_gateway_payment_counts_as_online(): void
    {
        $this->bill('qris', 'paid');

        $summary = $this->summary();

        $this->assertSame(1, $summary['paid']);
        $this->assertSame(1, $summary['paid_online']);
        $this->assertSame(100.0, $summary['online_percent']);
    }

    public function test_a_cashier_payment_with_a_tender_is_not_online(): void
    {
        $bill = $this->bill('cash', 'paid');
        $bill->tenders()->create(['method' => 'cash', 'amount' => 25000, 'cash_received' => 25000, 'payment_status' => 'paid']);

        $summary = $this->summary();

        $this->assertSame(1, $summary['paid']);
        $this->assertSame(0, $summary['paid_online']);
        $this->assertSame(0.0, $summary['online_percent']);
    }

    public function test_a_flagged_double_payment_is_counted(): void
    {
        $this->bill('qris', 'paid', ['late_superseded_payment_at' => now()]);

        $this->assertSame(1, $this->summary()['double_paid']);
    }

    public function test_a_month_with_no_bills_has_null_figures(): void
    {
        $summary = app(QrPaymentReportService::class)->monthSummary([$this->warehouse->id], Carbon::parse('2026-01-01'));

        $this->assertSame(0, $summary['paid']);
        $this->assertNull($summary['online_percent']);
        $this->assertNull($summary['median_minutes']);
    }

    public function test_the_page_renders_for_a_month_ahead_and_refuses_a_bad_outlet_or_month(): void
    {
        $this->withoutVite();
        $this->seed(PermissionSeeder::class);
        $manager = User::factory()->create();
        $manager->givePermissionTo('reports-access');

        $this->actingAs($manager)
            ->get(route('reports.qr-payment.index', ['month' => '2026-06']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard/Reports/QrPayment')
                ->where('summary.paid', 0)
                ->where('summary.online_percent', null));

        $this->actingAs($manager)
            ->get(route('reports.qr-payment.index', ['month' => '2026-6']))
            ->assertSessionHasErrors('month');

        $other = Outlet::create(['code' => 'OTH', 'name' => 'Lain', 'is_active' => true]);
        $this->actingAs($manager)
            ->get(route('reports.qr-payment.index', ['outlet_id' => $other->id]))
            ->assertSessionHasErrors('outlet_id');

        $this->actingAs(User::factory()->create())->get(route('reports.qr-payment.index'))->assertForbidden();
    }
}
