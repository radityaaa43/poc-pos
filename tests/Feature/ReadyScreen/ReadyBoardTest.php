<?php

namespace Tests\Feature\ReadyScreen;

use App\Models\Category;
use App\Models\KitchenItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ReadyScreen;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\QueueNumberSettingsService;
use App\Services\ReadyBoardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// REQ-012 AC-13 to AC-22, AC-30, AC-31 (#656): which queue numbers an outlet's screen shows, in which column.
class ReadyBoardTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['state', 'outlet', 'clock', 'preparing', 'ready', 'preparing_more', 'ready_more', 'chime'];

    private User $cashier;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private Product $product;

    private int $invoices = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01 10:00:00');
        $this->cashier = User::factory()->create();
        [$this->outlet, $this->warehouse] = $this->outlet('MAL');
        $category = Category::create(['name' => 'Makanan', 'image' => 'c.jpg', 'description' => 'x']);
        $this->product = Product::create([
            'title' => 'Soto Rahasia', 'sku' => 'SKU-SOTO', 'barcode' => 'BC-SOTO', 'buy_price' => 5000, 'sell_price' => 10000,
            'stock' => 500, 'image' => 'p.jpg', 'description' => 'x', 'tax_rate' => 0, 'category_id' => $category->id,
            'needs_preparation' => true,
        ]);
    }

    /** @return array<string, array{list<string>, ?string}> item statuses of one order, and the column it is in */
    public static function statuses(): array
    {
        return [
            'accepted' => [['accepted'], 'preparing'],
            'preparing' => [['preparing'], 'preparing'],
            'one station still making' => [['ready', 'preparing'], 'preparing'],
            'one station not started' => [['ready', 'accepted'], 'preparing'],
            'all ready' => [['ready', 'ready'], 'ready'],
            'partly handed over' => [['served', 'ready'], 'ready'],
            'partly handed over, still making' => [['served', 'preparing'], 'preparing'],
            'all handed over' => [['served', 'served'], null],
            'cancelled beside ready' => [['cancelled', 'ready'], 'ready'],
            'all cancelled' => [['cancelled', 'cancelled'], null],
            'cancelled beside making' => [['cancelled', 'accepted'], 'preparing'],
            'not collected' => [['not_collected', 'not_collected'], null],
            'handed over and cancelled' => [['served', 'cancelled'], null],
        ];
    }

    /** @param list<string> $statuses */
    #[DataProvider('statuses')]
    public function test_the_ready_rule(array $statuses, ?string $column): void
    {
        $this->order('A001', array_map(fn (string $status) => ['status' => $status], $statuses));

        $board = $this->board();

        $this->assertSame($column === 'preparing' ? ['A001'] : [], $board['preparing']);
        $this->assertSame($column === 'ready' ? ['A001'] : [], $board['ready']);
    }

    public function test_a_ready_number_leaves_after_the_timeout_and_the_item_stays_open(): void
    {
        // The last Siap counts, not the first one.
        $sale = $this->order('A001', [
            ['status' => 'ready', 'ready_at' => now()->subMinutes(40)],
            ['status' => 'ready', 'ready_at' => now()->subMinutes(14)->subSeconds(59)],
        ]);

        $this->assertSame(['A001'], $this->board()['ready']);

        $this->travel(2)->seconds();

        $this->assertSame([], $this->board()['ready']);
        $this->assertSame(2, $sale->kitchenItems()->open()->count());
    }

    public function test_the_timeout_is_the_outlets_own(): void
    {
        $this->order('A001', [['status' => 'ready', 'ready_at' => now()->subMinutes(5)->subSecond()]]);
        $this->order('A002', [['status' => 'ready', 'ready_at' => now()->subMinutes(4)]]);
        app(QueueNumberSettingsService::class)->update($this->outlet, ['queue_ready_minutes' => 5]);

        $this->assertSame(['A002'], $this->board()['ready']);
    }

    public function test_a_number_still_in_the_making_after_two_hours_is_hidden(): void
    {
        $this->order('A001', [['status' => 'preparing', 'accepted_at' => now()->subHours(2)->subSecond()]]);
        $this->order('A002', [['status' => 'accepted', 'accepted_at' => now()->subHours(2)]]);
        // The two hours count from the oldest item still being made: an old ready item beside a new one does not hide it.
        $this->order('A003', [
            ['status' => 'ready', 'accepted_at' => now()->subHours(3), 'ready_at' => now()->subHours(3)],
            ['status' => 'accepted', 'accepted_at' => now()],
        ]);

        $this->assertSame(['A003', 'A002'], $this->board()['preparing']);
        $this->assertSame([], $this->board()['ready']);
    }

    public function test_an_add_on_returns_a_ready_number_to_the_making_column(): void
    {
        $this->order('A001', [['status' => 'ready', 'ready_at' => now()->subMinutes(30)]]);
        $this->assertSame([], $this->board()['ready']);

        $addOn = $this->order('A001', [['status' => 'accepted']]);

        $this->assertSame(['A001'], $this->board()['preparing']);

        // Ready again: the timeout starts at the new Siap, so the number is back although the first one is long past.
        $addOn->kitchenItems()->update(['status' => 'ready', 'ready_at' => now()]);

        $this->assertSame(['A001'], $this->board()['ready']);
        $this->assertSame([], $this->board()['preparing']);
    }

    public function test_one_text_on_two_open_orders_is_one_entry(): void
    {
        $this->order('A001', [['status' => 'ready']]);
        $this->order('A001', [['status' => 'preparing']]);

        $this->assertSame(['A001'], $this->board()['preparing']);
        $this->assertSame([], $this->board()['ready']);
    }

    public function test_a_numbered_sale_without_kitchen_items_is_not_listed(): void
    {
        $this->order('A001', [], 'pending');

        $this->assertSame(ReadyBoardService::EMPTY, $this->board());
    }

    public function test_unnumbered_sales_are_never_listed(): void
    {
        $this->order(null, [['status' => 'accepted']]);
        $this->order(null, [['status' => 'ready']]);

        $this->assertSame(ReadyBoardService::EMPTY, $this->board());
    }

    public function test_another_outlets_numbers_never_appear(): void
    {
        [$other, $theirs] = $this->outlet('TKB');
        $this->order('A001', [['status' => 'ready']]);
        $this->order('A001', [['status' => 'preparing']], warehouse: $theirs);
        $this->order('A002', [['status' => 'ready']], warehouse: $theirs);

        $this->assertSame(['A001'], $this->board()['ready']);
        $this->assertSame([], $this->board()['preparing']);
        $this->assertSame(['A002'], app(ReadyBoardService::class)->forOutlet($other, $this->settings($other))['ready']);
    }

    public function test_every_warehouse_of_the_outlet_counts(): void
    {
        $second = Warehouse::create(['code' => 'WH-MAL2', 'name' => 'Gudang 2', 'status' => 'active', 'outlet_id' => $this->outlet->id]);
        $this->order('A001', [['status' => 'accepted']], warehouse: $second);

        $this->assertSame(['A001'], $this->board()['preparing']);
    }

    public function test_the_making_column_is_oldest_first_and_the_ready_column_newest_first(): void
    {
        $this->order('A001', [['status' => 'accepted', 'accepted_at' => now()->subMinutes(1)]]);
        $this->order('A002', [['status' => 'preparing', 'accepted_at' => now()->subMinutes(9)]]);
        $this->order('A003', [['status' => 'ready', 'ready_at' => now()->subMinutes(8)]]);
        $this->order('A004', [['status' => 'ready', 'ready_at' => now()->subMinutes(2)]]);

        $this->assertSame(['A002', 'A001'], $this->board()['preparing']);
        $this->assertSame(['A004', 'A003'], $this->board()['ready']);
    }

    public function test_missing_timestamps_fall_back(): void
    {
        // Release data: no accepted time, so the time the row was made; a ready item without a ready time uses that too.
        $this->order('A001', [['status' => 'accepted', 'accepted_at' => null]]);
        $this->order('A002', [['status' => 'ready', 'accepted_at' => now()->subMinutes(20), 'ready_at' => null]]);
        $this->order('A003', [['status' => 'ready', 'accepted_at' => null, 'ready_at' => null]]);

        $this->assertSame(['A001'], $this->board()['preparing']);
        $this->assertSame(['A003'], $this->board()['ready']);
    }

    public function test_a_number_without_a_prefix_stays_text(): void
    {
        $this->order('100', [['status' => 'accepted']]);
        $this->order('007', [['status' => 'ready']]);

        $this->assertSame(['100'], $this->board()['preparing']);
        $this->assertSame(['007'], $this->board()['ready']);
    }

    public function test_a_column_is_capped_at_thirty_with_a_count(): void
    {
        foreach (range(1, 32) as $i) {
            $this->order(sprintf('A%03d', $i), [['status' => 'accepted', 'accepted_at' => now()->subSeconds(100 - $i)]]);
            $this->order(sprintf('B%03d', $i), [['status' => 'ready', 'ready_at' => now()->subSeconds(100 - $i)]]);
        }

        $board = $this->board();

        $this->assertSame(['A001', 'A030', 30, 2], [$board['preparing'][0], $board['preparing'][29], count($board['preparing']), $board['preparing_more']]);
        $this->assertSame(['B032', 'B003', 30, 2], [$board['ready'][0], $board['ready'][29], count($board['ready']), $board['ready_more']]);
    }

    public function test_the_payload_holds_only_numbers_and_the_fixed_keys(): void
    {
        $token = $this->screen();
        $this->order('A001', [['status' => 'accepted', 'note' => 'Tanpa bawang']], note: 'Meja Budi');
        $this->order('A002', [['status' => 'ready']], 'unpaid');

        $response = $this->poll($token)->assertExactJson([
            'state' => 'active', 'outlet' => 'Outlet MAL', 'clock' => '10:00',
            'preparing' => ['A001'], 'ready' => ['A002'], 'preparing_more' => 0, 'ready_more' => 0, 'chime' => true,
        ]);

        $this->assertSame(self::KEYS, array_keys($response->json()));

        foreach (['Budi', 'bawang', 'Soto', 'TRX', 'unpaid', '10000'] as $private) {
            $response->assertDontSee($private);
        }

        // The page itself carries no number: a revoked link's first paint can never hold one.
        $this->get(route('ready-screen.show', $token))->assertOk()->assertDontSee('A001')->assertDontSee('A002');
    }

    public function test_the_payload_carries_the_chime_setting(): void
    {
        $token = $this->screen();
        $page = fn (bool $chime) => $this->get(route('ready-screen.show', $token))
            ->assertInertia(fn (Assert $page) => $page->where('chime', $chime));

        $this->poll($token)->assertJsonPath('chime', true);
        $page(true);

        app(QueueNumberSettingsService::class)->update($this->outlet, ['queue_chime' => false]);

        $this->poll($token)->assertJsonPath('chime', false);
        $page(false);
    }

    public function test_turning_the_feature_off_and_on(): void
    {
        $token = $this->screen();
        $this->order('A001', [['status' => 'accepted']]);
        $settings = app(QueueNumberSettingsService::class);

        $settings->update($this->outlet, ['queue_enabled' => false]);
        $this->poll($token)->assertJsonPath('state', 'disabled')->assertJsonPath('preparing', []);

        $settings->update($this->outlet, ['queue_enabled' => true, 'queue_prefix' => 'B', 'queue_digits' => 4, 'queue_reset_time' => '05:00']);
        // The stored text stays as printed.
        $this->poll($token)->assertJsonPath('preparing', ['A001']);
    }

    public function test_a_switched_off_screen_does_not_read_the_kitchen(): void
    {
        $token = $this->screen();
        $this->outlet->update(['is_sales_enabled' => false]);

        DB::enableQueryLog();
        $this->poll($token)->assertJsonPath('state', 'disabled');

        $this->assertSame([], array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'kitchen_items')));
    }

    public function test_a_poll_runs_a_bounded_number_of_queries_and_writes_no_order(): void
    {
        $token = $this->screen();
        foreach (range(1, 20) as $i) {
            $this->order(sprintf('A%03d', $i), [['status' => 'accepted'], ['status' => 'ready']]);
        }

        DB::enableQueryLog();
        $this->poll($token)->assertJsonCount(20, 'preparing');
        $queries = array_column(DB::getQueryLog(), 'query');

        $this->assertLessThanOrEqual(6, count($queries));
        $this->assertCount(1, array_filter($queries, fn (string $query) => str_contains($query, 'kitchen_items')));
        // The two writes of a minute's first poll: the screen's last-seen time and the outlet's connected minute.
        $this->assertCount(2, array_filter($queries, fn (string $query) => ! str_starts_with($query, 'select')));

        // A later poll in the same minute records nothing.
        $seen = ReadyScreen::sole()->last_seen_at;
        $this->travel(20)->seconds();
        DB::flushQueryLog();
        $this->poll($token);

        $this->assertSame([], array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query) => str_contains($query, 'ready_screen_minutes')));
        $this->assertEquals($seen, ReadyScreen::sole()->last_seen_at);
    }

    /** @return array{0: Outlet, 1: Warehouse} a selling outlet with its display on */
    private function outlet(string $code): array
    {
        $outlet = Outlet::create(['code' => $code, 'name' => "Outlet {$code}", 'is_active' => true, 'is_sales_enabled' => true]);
        app(QueueNumberSettingsService::class)->update($outlet, ['queue_enabled' => true]);

        return [$outlet, Warehouse::create(['code' => "WH-{$code}", 'name' => "Gudang {$code}", 'status' => 'active', 'outlet_id' => $outlet->id])];
    }

    /**
     * A sale holding the number, with one kitchen item per entry (status and, when it matters, its times).
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function order(?string $number, array $items, string $payment = 'paid', ?Warehouse $warehouse = null, ?string $note = null): Transaction
    {
        $warehouse ??= $this->warehouse;
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'TRX-'.++$this->invoices,
            'cash' => 10000, 'change' => 0, 'discount' => 0, 'grand_total' => 10000, 'note' => $note,
            'payment_method' => 'cash', 'payment_status' => $payment, 'queue_number' => $number,
        ]);

        foreach ($items as $item) {
            $detail = $sale->details()->create(['product_id' => $this->product->id, 'qty' => 1, 'price' => 10000]);
            KitchenItem::create($item + [
                'transaction_id' => $sale->id, 'transaction_detail_id' => $detail->id, 'product_id' => $this->product->id,
                'warehouse_id' => $warehouse->id, 'qty' => 1, 'accepted_at' => now(),
                'ready_at' => $item['status'] === 'ready' ? now() : null,
            ]);
        }

        return $sale;
    }

    private function settings(Outlet $outlet): array
    {
        return app(QueueNumberSettingsService::class)->get($outlet);
    }

    private function board(): array
    {
        return app(ReadyBoardService::class)->forOutlet($this->outlet, $this->settings($this->outlet));
    }

    /** A live screen of the outlet; returns its link token. */
    private function screen(): string
    {
        $token = hash('sha256', 'screen');
        $this->outlet->screens()->create(['name' => 'TV depan', 'language' => 'id', 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    private function poll(string $token): TestResponse
    {
        return $this->getJson(route('ready-screen.state', $token))->assertOk();
    }
}
