<?php

namespace Tests\Feature\Transactions;

use App\Models\Cart;
use App\Models\Category;
use App\Models\KitchenItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\QueueCounter;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * REQ-012 AC-04 to AC-09: which counter and takeaway sales get a queue number, and which number.
 */
class QueueNumberCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const WARNING = 'Nomor antrean habis, pilih format dengan lebih banyak digit';

    private User $cashier;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private Category $category;

    private Product $nasi;

    private int $held = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->travelTo('2027-01-02 10:00:00');

        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->cashier->markEmailAsVerified();
        $this->cashier->update(['locale' => 'id']);
        [$this->outlet, $this->warehouse] = $this->outletWithShift('A', $this->cashier);
        $this->category = Category::create(['name' => 'Kategori', 'image' => 'categories/t.jpg', 'description' => 'x']);
        $this->nasi = $this->product('Nasi goreng', $this->warehouse);
        $this->enable($this->outlet);
    }

    public function test_sales_get_consecutive_numbers_shown_on_their_page(): void
    {
        $sales = [$this->sell(), $this->sell(['order_type' => 'takeaway']), $this->sell()];

        $this->assertSame(['A001', 'A002', 'A003'], array_map(fn (Transaction $sale) => $sale->queue_number, $sales));
        $this->assertSame(
            [$this->outlet->id, '2027-01-02', 3],
            [$sales[2]->queue_outlet_id, substr((string) $sales[2]->queue_day, 0, 10), $sales[2]->queue_seq],
        );
        $this->assertSame(3, QueueCounter::sole()->last_seq);
        $this->actingAs($this->cashier)->get(route('transactions.print', $sales[1]->invoice))
            ->assertInertia(fn (Assert $page) => $page->where('transaction.queue_number', 'A002'));
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('unnumbered')]
    public function test_who_gets_no_number(array $payload, bool $flagged, bool $enabled): void
    {
        Setting::setForOutlet('queue_enabled', $enabled ? '1' : '0', $this->outlet);

        $sale = $this->sell($payload, $this->product('Menu', $this->warehouse, $flagged));

        $this->assertNull($sale->queue_number);
        $this->assertNull($sale->queue_seq);
        $this->assertSame(0, QueueCounter::count());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool, 2: bool}> */
    public static function unnumbered(): array
    {
        return [
            'delivery' => [['order_type' => 'delivery'], true, true],
            'no order type' => [['order_type' => null], true, true],
            'nothing for the kitchen' => [[], false, true],
            'feature off' => [[], true, false],
        ];
    }

    public function test_numbering_is_independent_per_outlet(): void
    {
        $other = User::factory()->create();
        $other->assignRole('cashier');
        $other->markEmailAsVerified();
        [$outletB, $warehouseB] = $this->outletWithShift('B', $other);
        $this->enable($outletB, 'B');
        $this->sell();
        $this->sell();

        $sale = $this->sell(product: $this->product('Menu B', $warehouseB), by: $other);

        $this->assertSame(['B001', $outletB->id], [$sale->queue_number, $sale->queue_outlet_id]);
        $this->assertSame(2, QueueCounter::where('outlet_id', $this->outlet->id)->sole()->last_seq);
    }

    #[DataProvider('holding')]
    public function test_a_number_is_held_only_while_its_order_is_open(string $status, ?string $item, int $hoursOld, string $next): void
    {
        $this->openOrder('A001', $status, $item, $hoursOld);

        $this->assertSame($next, $this->sell()->queue_number);
    }

    /** @return array<string, array{0: string, 1: ?string, 2: int, 3: string}> payment, kitchen item, age, the next sale's number */
    public static function holding(): array
    {
        return [
            'awaiting payment' => ['pending', null, 0, 'A002'],
            'awaiting discount approval' => ['pending_approval', null, 0, 'A002'],
            'pay later before intake' => ['unpaid', null, 0, 'A002'],
            'accepted' => ['paid', 'accepted', 0, 'A002'],
            'preparing' => ['paid', 'preparing', 0, 'A002'],
            'ready' => ['paid', 'ready', 0, 'A002'],
            'pay later served, money owed' => ['unpaid', 'served', 0, 'A001'],
            'served' => ['paid', 'served', 0, 'A001'],
            'cancelled' => ['paid', 'cancelled', 0, 'A001'],
            'not collected' => ['paid', 'not_collected', 0, 'A001'],
            'failed payment' => ['failed', null, 0, 'A001'],
            'expired payment' => ['expired', null, 0, 'A001'],
            'open for over 48 hours' => ['pending', null, 49, 'A001'],
        ];
    }

    public function test_a_failed_sale_releases_its_text_but_not_its_seq(): void
    {
        $first = $this->sell();
        $first->update(['payment_status' => 'failed']);
        KitchenItem::query()->delete();

        $next = $this->sell();

        $this->assertSame(['A002', 2], [$next->queue_number, $next->queue_seq]);
    }

    public function test_after_the_highest_number_the_printed_number_wraps(): void
    {
        Setting::setForOutlet('queue_digits', '2', $this->outlet);
        QueueCounter::create(['outlet_id' => $this->outlet->id, 'queue_day' => '2027-01-02', 'last_seq' => 99]);

        $sale = $this->sell();

        $this->assertSame(['A01', 100], [$sale->queue_number, $sale->queue_seq]);
    }

    public function test_when_every_number_is_held_the_sale_has_none_and_the_cashier_is_told(): void
    {
        Setting::setForOutlet('queue_digits', '2', $this->outlet);
        foreach (range(1, 99) as $number) {
            $this->openOrder(sprintf('A%02d', $number), 'pending');
        }
        Log::spy();

        $response = $this->submit();

        $response->assertSessionHasNoErrors()->assertSessionHas('queueWarning', self::WARNING);
        $sale = Transaction::latest('id')->firstOrFail();
        $this->assertSame(['paid', null, null], [$sale->payment_status, $sale->queue_number, $sale->queue_seq]);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => $message === 'queue_number.exhausted')->once();
    }

    public function test_the_counter_restarts_at_the_reset_time(): void
    {
        Setting::setForOutlet('queue_reset_time', '04:00', $this->outlet);
        QueueCounter::create(['outlet_id' => $this->outlet->id, 'queue_day' => '2027-01-01', 'last_seq' => 7]);

        $this->travelTo('2027-01-02 03:59:00');
        $this->assertSame('A008', $this->sell()->queue_number);

        $this->travelTo('2027-01-02 04:00:00');
        $this->assertSame('A001', $this->sell()->queue_number);
    }

    public function test_the_day_never_moves_backwards(): void
    {
        QueueCounter::create(['outlet_id' => $this->outlet->id, 'queue_day' => '2027-01-03', 'last_seq' => 7]);

        $sale = $this->sell();

        $this->assertSame(['A008', 8], [$sale->queue_number, $sale->queue_seq]);
        $this->assertSame('2027-01-03', substr((string) QueueCounter::sole()->queue_day, 0, 10));
    }

    public function test_a_missing_counter_row_starts_after_the_days_numbers(): void
    {
        $this->openOrder('A005', 'paid')->forceFill(['queue_outlet_id' => $this->outlet->id, 'queue_day' => '2027-01-02', 'queue_seq' => 5])->save();

        $this->assertSame(6, $this->sell()->queue_seq);
    }

    public function test_changing_the_format_mid_day_keeps_old_numbers(): void
    {
        $first = $this->sell();
        Setting::setForOutlet('queue_prefix', 'B', $this->outlet);

        $second = $this->sell();

        $this->assertSame(['A001', 'B002'], [$first->fresh()->queue_number, $second->queue_number]);
    }

    public function test_a_refused_checkout_consumes_no_number(): void
    {
        $this->sell();
        DB::table('product_warehouse')->where('product_id', $this->nasi->id)->update(['stock' => 0]);

        $this->submit()->assertSessionHasErrors();

        $this->assertSame(1, Transaction::count());
        $this->assertSame(1, QueueCounter::sole()->last_seq);
    }

    public function test_a_second_web_submit_takes_no_number(): void
    {
        $this->sell();

        // The first request emptied the cart.
        $this->actingAs($this->cashier)->post(route('transactions.store'), ['cash' => 100000, 'order_type' => 'in_store'])->assertStatus(422);

        $this->assertSame(1, QueueCounter::sole()->last_seq);
    }

    public function test_an_add_on_carries_the_number_of_its_order_without_taking_one(): void
    {
        $original = $this->sell();

        $addOn = $this->sell(['add_on_to' => $original->invoice]);
        $second = $this->sell(['add_on_to' => $addOn->invoice]);

        $this->assertSame(['A001', 'A001'], [$addOn->queue_number, $second->queue_number]);
        $this->assertSame([null, null, null], [$addOn->queue_seq, $addOn->queue_day, $addOn->queue_outlet_id]);
        $this->assertSame(1, QueueCounter::sole()->last_seq);
    }

    public function test_an_add_on_of_an_unnumbered_order_has_none(): void
    {
        $original = $this->sell(['order_type' => 'delivery']);

        $this->assertNull($this->sell(['add_on_to' => $original->invoice])->queue_number);
        $this->assertSame(0, QueueCounter::count());
    }

    public function test_the_sales_search_finds_a_queue_number(): void
    {
        $this->sell();
        $second = $this->sell();

        $this->actingAs($this->cashier)->get(route('transactions.history', ['invoice' => 'A002']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('transactions.data', 1)
                ->where('transactions.data.0.invoice', $second->invoice)
                ->where('transactions.data.0.queue_number', 'A002'));
    }

    public function test_the_api_sale_gets_a_number(): void
    {
        $this->apiCheckout()->assertCreated()->assertJsonPath('data.queue_number', 'A001')->assertJsonMissingPath('meta');
    }

    public function test_the_api_says_when_every_number_is_held(): void
    {
        Setting::setForOutlet('queue_digits', '2', $this->outlet);
        foreach (range(1, 99) as $number) {
            $this->openOrder(sprintf('A%02d', $number), 'pending');
        }
        app()->setLocale('id');

        $this->apiCheckout()->assertCreated()
            ->assertJsonPath('data.queue_number', null)
            ->assertJsonPath('meta.queue_warning', self::WARNING);
    }

    private function apiCheckout(): TestResponse
    {
        Sanctum::actingAs($this->cashier, ['*']);
        $this->cartFor($this->cashier, $this->nasi);

        return $this->postJson('/api/v1/pos/checkout', ['payment_method' => 'cash', 'cash' => 100000, 'order_type' => 'in_store']);
    }

    /** @return array{0: Outlet, 1: Warehouse} */
    private function outletWithShift(string $code, User $cashier): array
    {
        $outlet = Outlet::create(['code' => "OUT-{$code}", 'name' => "Outlet {$code}", 'is_active' => true]);
        $warehouse = Warehouse::create(['code' => "WH-{$code}", 'name' => "Gudang {$code}", 'status' => 'active', 'outlet_id' => $outlet->id]);
        $cashier->outlets()->attach($outlet->id, ['is_default' => true]);
        app(CashierShiftService::class)->openShift($cashier, $cashier, 0, null, $warehouse->id);

        return [$outlet, $warehouse];
    }

    private function enable(Outlet $outlet, string $prefix = 'A'): void
    {
        Setting::setForOutlet('queue_enabled', '1', $outlet);
        Setting::setForOutlet('queue_prefix', $prefix, $outlet);
    }

    private function product(string $title, Warehouse $warehouse, bool $flagged = true): Product
    {
        $product = Product::create([
            'title' => $title, 'sku' => 'SKU-'.uniqid(), 'barcode' => 'BC-'.uniqid(), 'buy_price' => 5000, 'sell_price' => 10000,
            'stock' => 500, 'image' => 'products/t.jpg', 'description' => 'x', 'tax_rate' => 0,
            'category_id' => $this->category->id, 'needs_preparation' => $flagged,
        ]);
        $product->warehouses()->attach($warehouse->id, ['stock' => 500]);

        return $product;
    }

    private function cartFor(User $user, Product $product): void
    {
        Cart::create(['cashier_id' => $user->id, 'product_id' => $product->id, 'qty' => 1, 'price' => 10000]);
    }

    /** @param  array<string, mixed>  $payload */
    private function submit(array $payload = [], ?Product $product = null, ?User $by = null): TestResponse
    {
        $by ??= $this->cashier;
        $this->cartFor($by, $product ?? $this->nasi);

        return $this->actingAs($by)->post(route('transactions.store'), $payload + ['cash' => 100000, 'order_type' => 'in_store']);
    }

    /** @param  array<string, mixed>  $payload */
    private function sell(array $payload = [], ?Product $product = null, ?User $by = null): Transaction
    {
        $this->submit($payload, $product, $by)->assertSessionHasNoErrors();

        return Transaction::latest('id')->firstOrFail();
    }

    /** An earlier numbered sale of the outlet, with at most one kitchen item in the given status. */
    private function openOrder(string $number, string $status, ?string $item = null, int $hoursOld = 0): Transaction
    {
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id, 'invoice' => 'TRX-HELD-'.++$this->held,
            'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => 10000,
            'payment_method' => 'cash', 'payment_status' => $status, 'queue_number' => $number,
        ]);
        $sale->forceFill(['created_at' => now()->subHours($hoursOld)])->saveQuietly();

        if ($item) {
            $detail = $sale->details()->create(['product_id' => $this->nasi->id, 'qty' => 1, 'price' => 10000]);
            KitchenItem::create([
                'transaction_id' => $sale->id, 'transaction_detail_id' => $detail->id, 'product_id' => $this->nasi->id,
                'warehouse_id' => $this->warehouse->id, 'qty' => 1, 'status' => $item,
            ]);
        }

        return $sale;
    }
}
