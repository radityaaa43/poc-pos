<?php

namespace Tests\Feature\Reports;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\TaxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// #577: the read-only report of sales charged PPN on top of a tax-inclusive price.
class DoublePpnReportTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-05-10';

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $user;

    private Category $category;

    private TaxService $tax;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Permission::firstOrCreate(['name' => 'reports-access', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'profits-access', 'guard_name' => 'web']);
        $this->outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);
        $this->warehouse = $this->warehouse($this->outlet, 'WH-A1');
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('reports-access');
        $this->user->outlets()->attach($this->outlet->id, ['is_default' => true]);
        $this->category = Category::create(['name' => 'Kategori', 'image' => 'categories/t.jpg', 'description' => 'x']);
        $this->tax = app(TaxService::class);
    }

    public function test_a_sale_charged_ppn_twice_is_listed_with_its_overcharge(): void
    {
        // #576's example: a 166,500 inclusive line carries 16,500 PPN inside, and was charged on top: 183,000.
        $sale = $this->sale([['product' => $this->product('Kopi', 'inclusive'), 'price' => 166500]]);

        $props = $this->page();

        $this->assertCount(1, $props['sales']['data']);
        $row = $props['sales']['data'][0];
        $this->assertSame($sale->id, $row['id']);
        $this->assertSame(183000, $row['grand_total']);
        $this->assertSame(166500, $row['should_have_been']);
        $this->assertSame(16500, $row['overcharge']);
        $this->assertFalse($row['needs_checking']);
        $this->assertFalse($row['returned']);
        $this->assertSame(['confirmed' => 1, 'overcharge' => 16500, 'needs_checking' => 0], $props['totals']);
    }

    public function test_a_mixed_bill_counts_only_the_inclusive_line(): void
    {
        // The shipping and service PPN stay on top; only the inclusive line is the overcharge.
        $inclusive = $this->product('Kopi', 'inclusive');
        $exclusive = $this->product('Roti', 'exclusive');
        $this->sale(
            [['product' => $inclusive, 'price' => 111000], ['product' => $exclusive, 'price' => 100000]],
            shipping: 20000,
            service: 10000,
        );

        $row = $this->page()['sales']['data'][0];

        $this->assertSame(25300, (int) Transaction::first()->tax_total);
        $this->assertSame(11000, $row['overcharge']);
        $this->assertSame(266300, $row['grand_total']);
        $this->assertSame(255300, $row['should_have_been']);
    }

    public function test_a_discount_does_not_change_the_overcharge(): void
    {
        // PPN was charged on the line total before the manual discount, so the overcharge is the same.
        $this->sale([['product' => $this->product('Kopi', 'inclusive'), 'price' => 166500]], discount: 5000);

        $row = $this->page()['sales']['data'][0];

        $this->assertSame(16500, $row['overcharge']);
        $this->assertSame(178000, $row['grand_total']);
        $this->assertSame(161500, $row['should_have_been']);
    }

    public function test_sales_that_were_not_charged_twice_are_not_listed(): void
    {
        $inclusive = $this->product('Kopi', 'inclusive');
        $exclusive = $this->product('Roti', 'exclusive');

        $this->sale([['product' => $exclusive, 'price' => 100000]]); // exclusive only
        $this->sale([['product' => $inclusive, 'price' => 111000]], taxKind: 'pb1', rate: 10.0);
        $this->sale([['product' => $this->product('Air', 'exclusive', 0.0), 'price' => 50000]]); // tax_total 0
        $this->sale([['product' => $inclusive, 'price' => 111000]], status: 'unpaid');

        $props = $this->page();

        $this->assertSame([], $props['sales']['data']);
        $this->assertSame([], $props['summary']);
        $this->assertSame(['confirmed' => 0, 'overcharge' => 0, 'needs_checking' => 0], $props['totals']);
    }

    public function test_a_sale_from_the_fixed_code_is_not_listed(): void
    {
        $product = $this->product('Kopi', 'inclusive');
        $old = $this->sale([['product' => $product, 'price' => 166500]], at: '2026-05-01 10:00:00');
        $fixed = $this->sale([['product' => $product, 'price' => 166500]], at: '2026-05-10 10:00:00', fixed: true);

        $this->assertSame(16500, (int) $fixed->tax_included);

        $rows = $this->page()['sales']['data'];

        $this->assertSame([$old->invoice], array_column($rows, 'invoice'));
    }

    public function test_a_sale_from_before_the_bill_rules_is_listed(): void
    {
        // Pre-#489: no tax_kind, no tax_base, no service charge. A NULL tax_kind reads as PPN.
        $sale = $this->sale([['product' => $this->product('Kopi', 'inclusive'), 'price' => 166500]], taxKind: null);

        $this->assertNull($sale->tax_kind);
        $this->assertNull($sale->tax_base);

        $row = $this->page()['sales']['data'][0];

        $this->assertSame(16500, $row['overcharge']);
        $this->assertSame(166500, $row['should_have_been']);
    }

    public function test_a_changed_product_is_flagged_not_counted(): void
    {
        $product = $this->product('Kopi', 'inclusive');
        $this->sale([['product' => $product, 'price' => 166500]]);
        // The product is exclusive today, so its PPN no longer reconciles with the stored 16,500.
        $product->update(['tax_type' => 'exclusive']);

        $props = $this->page();
        $row = $props['sales']['data'][0];

        $this->assertTrue($row['needs_checking']);
        $this->assertNull($row['overcharge']);
        $this->assertNull($row['should_have_been']);
        $this->assertSame(183000, $row['grand_total']);
        $this->assertSame(['confirmed' => 0, 'overcharge' => 0, 'needs_checking' => 1], $props['totals']);
        $this->assertSame([], $props['summary']);
    }

    // TC-9 (#582): the report reads the frozen line, so a product edited after the sale can no longer move its verdict.
    public function test_a_stamped_line_keeps_its_verdict_after_the_product_is_edited(): void
    {
        $product = $this->product('Kopi', 'inclusive');
        $this->sale([['product' => $product, 'price' => 166500]], stamp: true);
        // Exclusive today; the line was charged inclusive, so the stored 16,500 still reconciles.
        $product->update(['tax_type' => 'exclusive', 'tax_rate' => 0]);

        $row = $this->page()['sales']['data'][0];

        $this->assertFalse($row['needs_checking']);
        $this->assertSame(16500, $row['overcharge']);
        $this->assertSame(166500, $row['should_have_been']);
    }

    public function test_a_product_flipped_later_does_not_flag_a_fixed_sale(): void
    {
        // The first fixed sale sets the cutoff; a later exclusive sale stays out even after its product turns inclusive.
        $inclusive = $this->product('Kopi', 'inclusive');
        $this->sale([['product' => $inclusive, 'price' => 166500]], at: '2026-05-10 10:00:00', fixed: true);

        $late = $this->product('Teh', 'exclusive');
        $sale = $this->sale([['product' => $late, 'price' => 100000]], at: '2026-05-11 10:00:00');
        $late->update(['tax_type' => 'inclusive']);

        $this->assertGreaterThan(0, (int) $sale->tax_total);
        $this->assertSame([], $this->page()['sales']['data']);
    }

    public function test_a_returned_sale_is_marked(): void
    {
        $sale = $this->sale([['product' => $this->product('Kopi', 'inclusive'), 'price' => 166500]]);
        SalesReturn::create(['code' => 'RT-1', 'transaction_id' => $sale->id, 'status' => 'completed']);

        $row = $this->page()['sales']['data'][0];

        $this->assertTrue($row['returned']);
        $this->assertSame(16500, $row['overcharge']); // marked, not netted
    }

    public function test_months_follow_the_app_timezone(): void
    {
        $this->useJakarta();
        $product = $this->product('Kopi', 'inclusive');
        $this->sale([['product' => $product, 'price' => 111000]], at: '2026-11-30 23:30:00');
        $this->sale([['product' => $product, 'price' => 111000]], at: '2026-12-01 00:10:00');

        $summary = $this->page()['summary'];

        $this->assertSame(['2026-11', '2026-12'], array_column($summary, 'month'));
        $this->assertSame([1, 1], array_column($summary, 'sales'));
    }

    public function test_totals_per_outlet_and_month_add_up(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $this->user->outlets()->attach($other->id);
        $otherWarehouse = $this->warehouse($other, 'WH-B1');
        $product = $this->product('Kopi', 'inclusive');

        $this->sale([['product' => $product, 'price' => 166500]], at: '2026-05-10 10:00:00'); // 16,500
        $this->sale([['product' => $product, 'price' => 111000]], at: '2026-05-20 10:00:00'); // 11,000
        $this->sale([['product' => $product, 'price' => 222000]], warehouse: $otherWarehouse, at: '2026-06-10 10:00:00'); // 22,000

        $a = $this->page(['outlet_id' => $this->outlet->id]);
        $this->assertSame(['confirmed' => 2, 'overcharge' => 27500, 'needs_checking' => 0], $a['totals']);
        $this->assertSame([['outlet_id' => $this->outlet->id, 'month' => '2026-05', 'sales' => 2, 'overcharge' => 27500]], $a['summary']);
        $this->assertSame(27500, array_sum(array_column($a['sales']['data'], 'overcharge')));

        $b = $this->page(['outlet_id' => $other->id]);
        $this->assertSame([['outlet_id' => $other->id, 'month' => '2026-06', 'sales' => 1, 'overcharge' => 22000]], $b['summary']);
        $this->assertSame(22000, $b['totals']['overcharge']);
    }

    public function test_another_outlets_sales_never_reach_the_page(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $otherWarehouse = $this->warehouse($other, 'WH-B1');
        $customer = Customer::create(['name' => 'Rahasia Outlet B', 'no_telp' => '628123456789', 'address' => 'Jl. B']);
        $this->sale([['product' => $this->product('Kopi', 'inclusive'), 'price' => 166500]], warehouse: $otherWarehouse, customer: $customer);

        $props = $this->page();

        $this->assertSame([], $props['sales']['data']);
        $this->assertSame([], $props['summary']);
        $this->assertSame([$this->outlet->id], array_column($props['outlets'], 'id'));
        $this->assertStringNotContainsString('Rahasia Outlet B', json_encode($props));
    }

    public function test_an_outlet_the_user_cannot_use_is_refused(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);

        $this->actingAs($this->user)
            ->getJson(route('reports.double-ppn.index', ['outlet_id' => $other->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('outlet_id');
    }

    public function test_the_report_needs_reports_access(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('reports.double-ppn.index'))
            ->assertForbidden();

        // profits-access is for cost data and must not open this report on its own.
        $profitUser = User::factory()->create();
        $profitUser->givePermissionTo('profits-access');
        $this->actingAs($profitUser)
            ->get(route('reports.double-ppn.index'))
            ->assertForbidden();
    }

    public function test_the_report_is_read_only(): void
    {
        $sale = $this->sale([['product' => $this->product('Kopi', 'inclusive'), 'price' => 166500]]);
        $auditBefore = AuditLog::count();

        foreach (['post', 'put', 'delete'] as $method) {
            $this->actingAs($this->user)
                ->{$method}(route('reports.double-ppn.index'))
                ->assertStatus(405);
        }

        $this->page();
        $this->assertSame(183000, (int) $sale->fresh()->grand_total);
        $this->assertSame($auditBefore, AuditLog::count());
    }

    public function test_an_empty_period_shows_zero_totals(): void
    {
        $this->sale([['product' => $this->product('Kopi', 'inclusive'), 'price' => 166500]], at: '2026-05-10 10:00:00');

        $props = $this->page(['start_date' => '2026-06-01', 'end_date' => '2026-06-30']);

        $this->assertSame([], $props['sales']['data']);
        $this->assertSame([], $props['summary']);
        $this->assertSame(['confirmed' => 0, 'overcharge' => 0, 'needs_checking' => 0], $props['totals']);
    }

    public function test_a_reversed_period_is_refused(): void
    {
        $this->actingAs($this->user)
            ->getJson(route('reports.double-ppn.index', ['start_date' => '2026-05-10', 'end_date' => '2026-05-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_date');
    }

    public function test_period_filters_by_created_at(): void
    {
        $product = $this->product('Kopi', 'inclusive');
        $this->sale([['product' => $product, 'price' => 111000]], at: '2026-05-10 10:00:00');
        $this->sale([['product' => $product, 'price' => 111000]], at: '2026-05-11 10:00:00');

        $this->assertCount(1, $this->page(['start_date' => '2026-05-10', 'end_date' => '2026-05-10'])['sales']['data']);
        $this->assertCount(2, $this->page(['start_date' => '2026-05-10', 'end_date' => '2026-05-11'])['sales']['data']);
    }

    /** Wall-clock times are stored in the app timezone: make both the config and the PHP default Jakarta (UTC+7). */
    private function useJakarta(): void
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');

        parent::tearDown();
    }

    /** The report as the page receives it. */
    private function page(array $query = []): array
    {
        $props = [];
        $this->actingAs($this->user)
            ->get(route('reports.double-ppn.index', $query))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    private function warehouse(Outlet $outlet, string $code): Warehouse
    {
        return Warehouse::create([
            'outlet_id' => $outlet->id, 'code' => $code, 'name' => $code, 'type' => 'branch', 'is_active' => true, 'sort_order' => 0,
        ]);
    }

    private function product(string $title, string $type = 'inclusive', float $rate = 11.0): Product
    {
        return Product::create([
            'title' => $title, 'sku' => 'SKU-'.uniqid(), 'barcode' => 'BC-'.uniqid(), 'buy_price' => 5000, 'sell_price' => 10000,
            'stock' => 100, 'image' => 'products/t.jpg', 'description' => 'x', 'tax_type' => $type, 'tax_rate' => $rate,
            'category_id' => $this->category->id,
        ]);
    }

    /**
     * A sale written the way CheckoutService wrote it: the stored tax_total is the sum of the lines' PPN plus the
     * shipping and service charge PPN at the effective rate. `fixed` writes the #576 shape (tax_included set, the
     * included part left out of grand_total); the default is the old shape that charged it on top.
     *
     * @param  array<int, array{product: Product, price: int}>  $lines
     */
    private function sale(
        array $lines,
        ?string $taxKind = 'ppn',
        string $status = 'paid',
        string $at = self::DAY.' 10:00:00',
        int $discount = 0,
        int $shipping = 0,
        int $service = 0,
        ?Warehouse $warehouse = null,
        ?Customer $customer = null,
        bool $fixed = false,
        float $rate = 0.0,
        bool $stamp = false,
    ): Transaction {
        $subtotal = array_sum(array_column($lines, 'price'));
        $taxTotal = 0;
        $included = 0;

        if ($taxKind === 'pb1') {
            // PB1 is one rate for the whole bill; the product's PPN is ignored.
            $rate = $rate > 0 ? $rate : 10.0;
            $taxTotal = (int) round(($subtotal - $discount + $service) * $rate / 100);
        } else {
            foreach ($lines as $line) {
                $lineRate = (float) $line['product']->tax_rate;
                if ($lineRate > 0) {
                    $rate = $lineRate;
                }
                $amount = (int) $this->tax->calculateLineItem($line['price'], $line['product']->tax_type, $lineRate)['tax_amount'];
                $taxTotal += $amount;
                if ($line['product']->tax_type === 'inclusive') {
                    $included += $amount;
                }
            }
            $taxTotal += (int) round($shipping * $rate / 100) + (int) round($service * $rate / 100);
        }

        $sale = Transaction::create([
            'cashier_id' => $this->user->id,
            'warehouse_id' => ($warehouse ?? $this->warehouse)->id,
            'customer_id' => $customer?->id,
            'invoice' => 'INV-'.uniqid(),
            'cash' => 0,
            'change' => 0,
            'discount' => $discount,
            'shipping_cost' => $shipping,
            'service_charge' => $service,
            'tax_kind' => $taxKind,
            'tax_rate' => $rate,
            'tax_total' => $taxTotal,
            'tax_included' => $fixed ? $included : 0,
            'grand_total' => $subtotal - $discount + $shipping + $service + $taxTotal - ($fixed ? $included : 0),
            'payment_method' => 'cash',
            'payment_status' => $status,
        ]);
        $sale->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        foreach ($lines as $line) {
            $sale->details()->create([
                'product_id' => $line['product']->id,
                'conversion_factor' => 1,
                'qty' => 1,
                'base_unit_price' => $line['price'],
                'unit_price' => $line['price'],
                'price' => $line['price'],
                'discount_total' => 0,
            ] + ($stamp ? [
                'tax_type' => $line['product']->tax_type,
                'tax_rate' => $line['product']->tax_rate,
            ] : []));
        }

        return $sale->fresh();
    }
}
