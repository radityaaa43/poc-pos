<?php

namespace Tests\Feature\Reports;

use App\Models\Cart;
use App\Models\Category;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\KitchenItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\QueueNumberMetricService;
use App\Services\QueueNumberSettingsService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * #719: the queue number figures on the kitchen speed report (REQ-012 success metrics).
 */
class QueueNumberMetricTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private Product $nasi;

    private Product $es;

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->travelTo('2027-01-02 10:00:00');

        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->cashier->markEmailAsVerified();
        $this->cashier->givePermissionTo('reports-access');
        [$this->outlet, $this->warehouse] = $this->outlet('A');
        $this->cashier->outlets()->attach($this->outlet->id, ['is_default' => true]);
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 0, null, $this->warehouse->id);
        $category = Category::create(['name' => 'Kategori', 'image' => 'categories/t.jpg', 'description' => 'x']);
        $this->nasi = $this->product('Nasi goreng', $category, true);
        $this->es = $this->product('Es teh', $category, false);
        Setting::setForOutlet('queue_enabled', '1', $this->outlet);
    }

    /** TC-1: a sale counts as eligible exactly when the checkout gave it a number of its own. */
    public function test_eligibility_matches_the_numbering_rules(): void
    {
        $check = function (string $kind, int $expected): void {
            $assigned = Transaction::whereNotNull('queue_seq')->count();
            $coverage = $this->figures()['coverage'];
            $this->assertSame([$expected, $expected, $expected], [$assigned, $coverage['eligible'], $coverage['numbered']], $kind);
        };

        $first = $this->sell();
        $check('dine here with kitchen food', 1);
        $this->sell(['order_type' => 'takeaway']);
        $check('takeaway', 2);
        $this->sell(['order_type' => 'delivery']);
        $check('delivery', 2);
        $this->sell(product: $this->es);
        $check('nothing for the kitchen', 2);
        $this->sell(['add_on_to' => $first->invoice]);
        $check('add-on', 2);
        Setting::setForOutlet('pay_later_enabled', '1', $this->outlet);
        $later = $this->sell(['pay_later' => true, 'note' => 'Bapak Andi', 'cash' => 0]);
        $this->assertTrue($later->is_pay_later);
        $check('pay later, not paid yet', 3);

        $bill = $this->tableBill();
        $this->assertSame([$this->warehouse->id, 'in_store', null], [$bill->warehouse_id, $bill->order_type, $bill->queue_number]);
        $check('table bill, paid', 3);

        $settings = app(QueueNumberSettingsService::class);
        $this->travelTo('2027-01-02 10:10:00');
        $settings->update($this->outlet, ['queue_enabled' => false]);
        $this->travelTo('2027-01-02 10:20:00');
        $this->sell();
        $check('feature off', 3);
        $this->travelTo('2027-01-02 10:30:00');
        $settings->update($this->outlet, ['queue_enabled' => true]);

        Sanctum::actingAs($this->cashier, ['*']);
        $this->postJson('/api/v1/pos/transactions/sync', ['transactions' => [[
            'client_uuid' => '550e8400-e29b-41d4-a716-446655440000', 'order_type' => 'in_store', 'cash' => 100000,
            'items' => [['product_id' => $this->nasi->id, 'qty' => 1, 'unit_id' => null]],
        ]]])->assertOk();
        $this->assertSame('paid', Transaction::whereNotNull('client_uuid')->sole()->payment_status);
        $check('offline sale sent later', 3);
    }

    public function test_a_sale_without_a_free_number_counts_against_coverage(): void
    {
        // One digit: nine numbers, all still open when the tenth sale comes.
        Setting::setForOutlet('queue_digits', '1', $this->outlet);
        foreach (range(1, 10) as $ignored) {
            $this->sell();
        }

        $this->assertSame(['numbered' => 9, 'eligible' => 10, 'percent' => 90], $this->figures()['coverage']);
    }

    public function test_an_add_on_counts_once_with_the_original(): void
    {
        $root = $this->order([['served', 10, 14]]);
        $this->order([['served', 20, 30]], ['parent_transaction_id' => $root->id]);

        $figures = $this->figures();

        $this->assertSame(['numbered' => 1, 'eligible' => 1, 'percent' => 100], $figures['coverage']);
        // Last ready 09:20, last served 09:30: one order, ten minutes.
        $this->assertSame(10.0, $figures['median_handover']);
        $this->assertSame(1, $figures['time_limit']['reached']);
    }

    public function test_a_cancelled_unpaid_sale_is_not_eligible(): void
    {
        $this->order();
        // A cancelled sale is stored as "failed".
        foreach (['expired', 'failed', 'pending'] as $status) {
            $this->order(sale: ['payment_status' => $status, 'queue_number' => null]);
        }
        $this->order(sale: ['payment_status' => 'unpaid', 'is_pay_later' => true, 'queue_number' => null]);

        $this->assertSame(['numbered' => 1, 'eligible' => 2, 'percent' => 50], $this->figures()['coverage']);
    }

    public function test_only_sales_while_the_feature_was_on_are_eligible(): void
    {
        $settings = app(QueueNumberSettingsService::class);
        $unnumbered = ['queue_number' => null];
        Setting::setForOutlet('queue_enabled', '0', $this->outlet);

        $this->travelTo('2027-01-02 08:00:00');
        $this->order(sale: $unnumbered); // off
        $this->travelTo('2027-01-02 09:00:00');
        $settings->update($this->outlet, ['queue_enabled' => true]);
        $this->travelTo('2027-01-02 09:10:00');
        $this->order(sale: $unnumbered); // on, before the outlet's first numbered sale
        $this->travelTo('2027-01-02 09:20:00');
        $this->order();
        $this->travelTo('2027-01-02 09:30:00');
        $this->order(sale: $unnumbered); // counted
        $this->travelTo('2027-01-02 09:40:00');
        $settings->update($this->outlet, ['queue_enabled' => false]);
        $this->travelTo('2027-01-02 09:50:00');
        $this->order(sale: $unnumbered); // off again
        $this->travelTo('2027-01-02 10:00:00');
        $settings->update($this->outlet, ['queue_enabled' => true]);
        $this->travelTo('2027-01-02 10:10:00');
        $this->order(sale: $unnumbered); // counted

        $this->assertSame(['numbered' => 1, 'eligible' => 3, 'percent' => 33], $this->figures()['coverage']);
    }

    public function test_median_ready_to_handed_over(): void
    {
        $this->assertNull($this->figures()['median_handover']);

        $this->order([['served', 0, 4]]);
        $this->order([['served', 0, 18]]);
        $this->order([['served', 0, 7]]);
        // Each of these would move the median if it counted.
        $this->order([['served', 0, 40], ['cancelled', null, null]]);
        $this->order([['served', 0, 40], ['not_collected', 0, null]]);
        $this->order([['served', 0, 40], ['ready', 0, null]]);

        $this->assertSame(7.0, $this->figures()['median_handover']);
    }

    /** BR-3: a handed-over order with a completed sales return is left out; a draft return changes nothing. */
    public function test_a_returned_order_is_left_out_of_the_median_and_a_draft_return_is_not(): void
    {
        $this->order([['served', 0, 4]]);
        $returned = $this->order([['served', 0, 40]]);
        $return = SalesReturn::create(['code' => 'RTR-1', 'transaction_id' => $returned->id, 'status' => 'draft']);
        $return->items()->create([
            'transaction_detail_id' => $returned->details()->value('id'), 'product_id' => $this->nasi->id,
            'qty_sold' => 1, 'qty_return' => 1, 'unit_price' => 10000, 'subtotal' => 10000, 'return_reason' => 'salah menu',
        ]);

        $this->assertSame(22.0, $this->figures()['median_handover']);

        $return->update(['status' => 'completed']);

        $this->assertSame(4.0, $this->figures()['median_handover']);
    }

    public function test_left_by_the_time_limit(): void
    {
        $none = ['left' => 0, 'reached' => 0, 'percent' => null, 'minutes' => 15];
        $this->assertSame($none, $this->figures()['time_limit']);

        $this->order([['served', 0, 14]]);
        $this->order([['served', 0, 15]]); // on the limit
        $this->order([['served', 0, 16]]); // left
        $this->order([['ready', 20, null]]); // left: 09:35 has passed
        $this->order([['ready', 50, null]]); // 09:65 has not
        $this->order([['served', 0, 5], ['cancelled', null, null]]);
        $this->order([['preparing', null, null]]); // never reached "Siap diambil"
        $this->order([['cancelled', null, null]]);

        $this->assertSame(['left' => 2, 'reached' => 6, 'percent' => 33, 'minutes' => 15], $this->figures()['time_limit']);

        // The current limit is used for the whole period.
        Setting::setForOutlet('queue_ready_minutes', '20', $this->outlet);
        $this->assertSame(['left' => 1, 'reached' => 6, 'percent' => 17, 'minutes' => 20], $this->figures()['time_limit']);
    }

    public function test_the_section_shows_only_when_queue_numbers_apply(): void
    {
        $this->assertSame(['numbered' => 0, 'eligible' => 0, 'percent' => null], $this->figures()['coverage']);
        $this->page()->assertInertia(fn (Assert $page) => $page->where('queue.coverage.eligible', 0));

        Setting::setForOutlet('queue_enabled', '0', $this->outlet);
        $this->assertNull($this->figures());
        $this->page()->assertInertia(fn (Assert $page) => $page->where('queue', null));

        $this->order();
        $this->assertNotNull($this->figures());

        // No single outlet: a user attached to none of them.
        Setting::setForOutlet('queue_enabled', '1', $this->outlet);
        $auditor = User::factory()->create();
        $auditor->givePermissionTo('reports-access');
        $this->actingAs($auditor)->get(route('reports.kitchen-speed.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('queue', null));
    }

    /** A long range holds more ids than MySQL takes as placeholders (65,535), so the id lists are not bound. */
    public function test_the_reads_bind_no_value_per_order(): void
    {
        $bound = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->figures();
            DB::disableQueryLog();

            return array_sum(array_map(fn (array $query) => count($query['bindings']), DB::getQueryLog()));
        };
        $this->order([['served', 0, 4]]);
        $bound(); // warm the settings reads
        $one = $bound();
        $this->order([['served', 0, 4]]);
        $this->order([['served', 0, 4]]);

        $this->assertSame($one, $bound());
    }

    public function test_the_range_uses_the_report_day_bounds(): void
    {
        $default = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');

        try {
            $this->travelTo(Carbon::parse('2027-01-02 23:30:00', 'Asia/Jakarta'));
            $this->order();
            $this->travelTo(Carbon::parse('2027-01-03 00:10:00', 'Asia/Jakarta'));
            $this->order();

            $this->page(['start_date' => '2027-01-02', 'end_date' => '2027-01-02'])
                ->assertInertia(fn (Assert $page) => $page->where('queue.coverage.eligible', 1));
        } finally {
            date_default_timezone_set($default);
        }
    }

    public function test_another_outlet_is_never_counted(): void
    {
        [$other, $warehouse] = $this->outlet('B');
        $this->order([['served', 0, 40]])->forceFill(['warehouse_id' => $warehouse->id, 'queue_outlet_id' => $other->id])->save();
        $this->order([['served', 0, 4]]);

        $figures = $this->figures();

        $this->assertSame(1, $figures['coverage']['eligible']);
        $this->assertSame(4.0, $figures['median_handover']);
        $this->assertSame(1, $figures['time_limit']['reached']);
    }

    /** @return ?array<string, mixed> the figures of today */
    private function figures(): ?array
    {
        return app(QueueNumberMetricService::class)->build($this->outlet, [$this->warehouse->id], now()->startOfDay(), now()->endOfDay());
    }

    /** @param  array<string, string>  $query */
    private function page(array $query = [])
    {
        return $this->actingAs($this->cashier)
            ->get(route('reports.kitchen-speed.index', $query + ['outlet_id' => $this->outlet->id]))
            ->assertOk();
    }

    /** @return array{0: Outlet, 1: Warehouse} */
    private function outlet(string $code): array
    {
        $outlet = Outlet::create(['code' => "OUT-{$code}", 'name' => "Outlet {$code}", 'is_active' => true]);

        return [$outlet, Warehouse::create(['code' => "WH-{$code}", 'name' => "Gudang {$code}", 'status' => 'active', 'outlet_id' => $outlet->id])];
    }

    private function product(string $title, Category $category, bool $needsPreparation): Product
    {
        $product = Product::create([
            'title' => $title, 'sku' => 'SKU-'.uniqid(), 'barcode' => 'BC-'.uniqid(), 'buy_price' => 5000, 'sell_price' => 10000,
            'stock' => 100, 'image' => 'products/t.jpg', 'description' => 'x', 'tax_rate' => 0,
            'category_id' => $category->id, 'needs_preparation' => $needsPreparation,
        ]);
        $product->warehouses()->attach($this->warehouse->id, ['stock' => 100]);

        return $product;
    }

    /** A real POS checkout by the cashier. @param  array<string, mixed>  $payload */
    private function sell(array $payload = [], ?Product $product = null): Transaction
    {
        Cart::create(['cashier_id' => $this->cashier->id, 'product_id' => ($product ?? $this->nasi)->id, 'qty' => 1, 'price' => 10000]);
        $this->actingAs($this->cashier)
            ->post(route('transactions.store'), $payload + ['cash' => 100000, 'order_type' => 'in_store'])
            ->assertSessionHasNoErrors();

        return Transaction::latest('id')->firstOrFail();
    }

    /** A guest's table order the cashier accepts, then paid. */
    private function tableBill(): Transaction
    {
        $table = DiningTable::create(['name' => 'Meja 7', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
        $order = DineOrder::create([
            'dine_table_id' => $table->id, 'cashier_id' => $this->cashier->id, 'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(), 'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 10000, 'item_count' => 1,
        ]);
        $order->items()->create(['product_id' => $this->nasi->id, 'qty' => 1, 'price' => 10000]);
        app(DineOrderService::class)->accept($order);

        $bill = Transaction::findOrFail($order->fresh()->transaction_id);
        $bill->forceFill(['payment_status' => 'paid'])->saveQuietly();

        return $bill;
    }

    /**
     * A paid, numbered counter sale made now, written directly.
     *
     * @param  array<int, array{0: string, 1: ?int, 2: ?int}>  $items  status, ready and served as minutes after 09:00
     * @param  array<string, mixed>  $sale
     */
    private function order(array $items = [], array $sale = []): Transaction
    {
        $transaction = Transaction::create($sale + [
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id, 'invoice' => 'TRX-M-'.++$this->made,
            'cash' => 10000, 'change' => 0, 'discount' => 0, 'grand_total' => 10000, 'payment_method' => 'cash',
            'payment_status' => 'paid', 'order_type' => 'in_store', 'queue_number' => 'A001',
        ]);

        if ($transaction->queue_number !== null && $transaction->parent_transaction_id === null) {
            $transaction->forceFill(['queue_outlet_id' => $this->outlet->id])->save();
        }

        $at = fn (?int $minutes) => $minutes === null ? null : now()->startOfDay()->addHours(9)->addMinutes($minutes);

        // A sale without items still sends one line to the kitchen; its kitchen item is what the items list adds.
        foreach ($items === [] ? [null] : $items as $item) {
            $detail = $transaction->details()->create(['product_id' => $this->nasi->id, 'qty' => 1, 'price' => 10000]);

            if ($item !== null) {
                [$status, $ready, $served] = $item;
                KitchenItem::create([
                    'transaction_id' => $transaction->id, 'transaction_detail_id' => $detail->id, 'product_id' => $this->nasi->id,
                    'warehouse_id' => $this->warehouse->id, 'qty' => 1, 'status' => $status,
                ])->forceFill(['ready_at' => $at($ready), 'served_at' => $at($served)])->save();
            }
        }

        return $transaction;
    }
}
