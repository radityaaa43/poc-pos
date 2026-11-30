<?php

namespace Tests\Feature\Reports;

use App\Models\Category;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\KitchenItem;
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

    private function summary(string $month = '2026-05-01'): array
    {
        return app(QrPaymentReportService::class)->monthSummary([$this->warehouse->id], Carbon::parse($month, config('app.timezone')));
    }

    /** Sets the bill's kitchen line intake time to `minutes` after the order was accepted (`null` = an untimed release row). */
    private function kitchen(Transaction $bill, ?int $minutes): void
    {
        KitchenItem::where('transaction_id', $bill->id)->firstOrFail()->update([
            'status' => KitchenItem::STATUS_ACCEPTED,
            'accepted_at' => $minutes === null ? null : Carbon::parse($bill->dineOrder->accepted_at)->addMinutes($minutes),
        ]);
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

    public function test_median_of_odd_and_even_samples(): void
    {
        foreach ([5, 10, 15] as $minutes) {
            $this->kitchen($this->bill('qris', 'paid'), $minutes);
        }

        // Odd sample (3): the middle value.
        $odd = $this->summary();
        $this->assertSame(3, $odd['timed']);
        $this->assertSame(10.0, $odd['median_minutes']);

        $this->kitchen($this->bill('qris', 'paid'), 20);

        // Even sample (4): mean of the two middle values (10 and 15).
        $even = $this->summary();
        $this->assertSame(4, $even['timed']);
        $this->assertSame(12.5, $even['median_minutes']);
    }

    public function test_pay_later_bill_is_not_timed(): void
    {
        $bill = $this->bill('qris', 'paid');
        $bill->forceFill(['is_pay_later' => true])->save();
        $this->kitchen($bill, 10);

        $summary = $this->summary();

        $this->assertSame(1, $summary['paid']);
        $this->assertSame(1, $summary['paid_online']);
        $this->assertSame(0, $summary['timed']);
        $this->assertNull($summary['median_minutes']);
    }

    public function test_bill_without_kitchen_item_is_not_timed(): void
    {
        $bill = $this->bill('qris', 'paid');
        KitchenItem::where('transaction_id', $bill->id)->delete(); // a drinks-only bill has no kitchen line

        $summary = $this->summary();

        $this->assertSame(1, $summary['paid']);
        $this->assertSame(1, $summary['paid_online']);
        $this->assertSame(0, $summary['timed']);
        $this->assertNull($summary['median_minutes']);
    }

    public function test_kitchen_row_without_accepted_at_is_not_timed(): void
    {
        $this->kitchen($this->bill('qris', 'paid'), null);

        $summary = $this->summary();

        $this->assertSame(1, $summary['paid']);
        $this->assertSame(0, $summary['timed']);
        $this->assertNull($summary['median_minutes']);
    }

    public function test_month_boundary_follows_the_app_timezone(): void
    {
        $timezone = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-11-30 23:59:00', $timezone));
        $this->kitchen($this->bill('qris', 'paid'), 5);
        Carbon::setTestNow(Carbon::parse('2026-12-01 00:00:00', $timezone));
        $this->kitchen($this->bill('qris', 'paid'), 5);

        $service = app(QrPaymentReportService::class);
        $november = $service->monthSummary([$this->warehouse->id], Carbon::parse('2026-11-01', $timezone));
        $december = $service->monthSummary([$this->warehouse->id], Carbon::parse('2026-12-01', $timezone));

        $this->assertSame(1, $november['paid']);
        $this->assertSame(1, $december['paid']);
    }

    public function test_a_bill_counts_in_the_month_its_order_was_accepted(): void
    {
        $bill = $this->bill('qris', 'paid');
        // The sale row is written later (a December created_at) but the order was accepted in May.
        $bill->forceFill(['created_at' => Carbon::parse('2026-12-05 09:00:00')])->save();

        $service = app(QrPaymentReportService::class);

        $this->assertSame(1, $service->monthSummary([$this->warehouse->id], Carbon::parse('2026-05-01'))['paid']);
        $this->assertSame(0, $service->monthSummary([$this->warehouse->id], Carbon::parse('2026-12-01'))['paid']);
    }

    public function test_other_outlet_is_never_counted(): void
    {
        $this->bill('qris', 'paid');

        $otherOutlet = Outlet::create(['code' => 'OUT2', 'name' => 'Outlet Lain', 'is_active' => true]);
        $otherWarehouse = Warehouse::create(['code' => 'WH2', 'name' => 'Gudang Lain', 'type' => 'branch', 'is_active' => true, 'sort_order' => 1, 'outlet_id' => $otherOutlet->id]);

        $this->assertSame(1, $this->summary()['paid']);
        $this->assertSame(0, app(QrPaymentReportService::class)->monthSummary([$otherWarehouse->id], Carbon::parse('2026-05-01'))['paid']);
    }

    public function test_failed_guest_charge_then_cash_is_not_online(): void
    {
        $bill = $this->bill('cash', 'paid', ['payment_failure_reason' => 'expired']);
        $bill->tenders()->create(['method' => 'cash', 'amount' => 25000, 'cash_received' => 25000, 'payment_status' => 'paid']);

        $summary = $this->summary();

        $this->assertSame(1, $summary['paid']);
        $this->assertSame(0, $summary['paid_online']);
    }

    public function test_a_cashier_gateway_charge_with_a_tender_is_not_online(): void
    {
        // The cashier charged the gateway itself (qris) and wrote a tender row: a gateway method alone is not online.
        $bill = $this->bill('qris', 'paid');
        $bill->tenders()->create(['method' => 'qris', 'amount' => 25000, 'payment_status' => 'paid']);

        $summary = $this->summary();

        $this->assertSame(1, $summary['paid']);
        $this->assertSame(0, $summary['paid_online']);
        $this->assertSame(0.0, $summary['online_percent']);
    }

    public function test_unpaid_bills_are_not_counted_as_paid(): void
    {
        $this->bill('qris', 'pending');

        $summary = $this->summary();

        $this->assertSame(0, $summary['paid']);
        $this->assertSame(0, $summary['paid_online']);
        $this->assertNull($summary['online_percent']);
    }

    public function test_cleared_flag_is_not_counted(): void
    {
        $bill = $this->bill('qris', 'paid', ['late_superseded_payment_at' => now()]);
        $this->assertSame(1, $this->summary()['double_paid']);

        // A booked recheck clears the flag: the figure counts bills flagged now.
        $bill->forceFill(['late_superseded_payment_at' => null])->save();
        $this->assertSame(0, $this->summary()['double_paid']);
    }

    public function test_only_bills_with_a_dine_order_count(): void
    {
        // A direct POS sale (no dine order) is never a QR bill.
        Transaction::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id, 'invoice' => 'INV-DIRECT',
            'cash' => 0, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'grand_total' => 25000,
            'payment_method' => 'qris', 'payment_status' => 'paid',
        ]);

        $summary = $this->summary();

        $this->assertSame(0, $summary['paid']);
        $this->assertSame(0, $summary['paid_online']);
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
