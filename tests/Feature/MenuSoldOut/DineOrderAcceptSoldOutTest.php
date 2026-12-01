<?php

namespace Tests\Feature\MenuSoldOut;

use App\Models\DineOrder;
use App\Services\DineOrderService;
use App\Services\MenuSoldOutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\DineIn\Concerns\MakesPosTableOrders;
use Tests\TestCase;

/** REQ-014 AC-13, BR-2, BR-3: staff cannot accept a QR order holding a marked menu; nothing moves. */
class DineOrderAcceptSoldOutTest extends TestCase
{
    use MakesPosTableOrders, RefreshDatabase;

    private const REFUSAL = 'Pesanan ini berisi Nasi goreng yang habis hari ini. Tolak pesanan atau minta tamu mengganti menu.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPosTable();
        // The web answers in the user's language; the test client would otherwise ask for English.
        $this->cashier->update(['locale' => 'id']);
    }

    private function markSoldOut(): void
    {
        app(MenuSoldOutService::class)->mark($this->outlet, $this->nasi, $this->cashier);
    }

    /** A guest's order of 2 x Nasi goreng, waiting for staff. */
    private function qrOrder(): DineOrder
    {
        $this->post(route('dine-order.store', $this->table->token), [
            'items' => [['product_id' => $this->nasi->id, 'qty' => 2]],
            'payment_option' => DineOrder::PAY_AT_COUNTER,
        ])->assertSessionHasNoErrors();

        return DineOrder::latest('id')->firstOrFail();
    }

    private function assertNothingMoved(DineOrder $order): void
    {
        $this->assertSame(DineOrder::STATUS_SUBMITTED, $order->fresh()->status);
        $this->assertSame(100, (int) $this->nasi->fresh()->stock);
        $this->assertSame(100, (int) $this->warehouse->products()->find($this->nasi->id)->pivot->stock);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('stock_mutations', 0);
        $this->assertDatabaseCount('kitchen_items', 0);
    }

    public function test_accept_refused_stock_unchanged(): void
    {
        $order = $this->qrOrder();
        $this->markSoldOut();

        $this->actingAs($this->cashier)->from(route('dine-orders.index'))
            ->post(route('dine-orders.accept', $order))
            ->assertSessionHasErrors(['order' => self::REFUSAL]);

        $this->assertNothingMoved($order);
    }

    public function test_api_accept_refused(): void
    {
        $order = $this->qrOrder();
        $this->markSoldOut();
        Sanctum::actingAs($this->cashier, ['*']);
        app()->setLocale('id'); // the API has no locale middleware: it answers in the app's language

        $this->postJson("/api/v1/dine-orders/{$order->id}/accept")
            ->assertUnprocessable()
            ->assertJsonPath('errors.order.0', self::REFUSAL);

        $this->assertNothingMoved($order);
    }

    public function test_accept_refusal_reads_in_english(): void
    {
        $order = $this->qrOrder();
        $this->markSoldOut();
        $this->cashier->update(['locale' => 'en']);

        $this->actingAs($this->cashier)->from(route('dine-orders.index'))
            ->post(route('dine-orders.accept', $order))
            ->assertSessionHasErrors(['order' => 'This order has Nasi goreng, which is sold out today. Reject the order or ask the guest to change it.']);
    }

    public function test_accept_after_clear(): void
    {
        $order = $this->qrOrder();
        $this->markSoldOut();
        app(MenuSoldOutService::class)->clear($this->outlet, $this->nasi);

        $this->actingAs($this->cashier)->post(route('dine-orders.accept', $order))->assertSessionHasNoErrors();

        $this->assertSame(DineOrder::STATUS_ACCEPTED, $order->fresh()->status);
        $this->assertSame(98, (int) $this->nasi->fresh()->stock);
    }

    public function test_accepted_order_unchanged_by_mark(): void
    {
        $order = $this->qrOrder();
        $this->actingAs($this->cashier)->post(route('dine-orders.accept', $order))->assertSessionHasNoErrors();
        $sale = $order->fresh()->transaction;
        $before = [$order->fresh()->status, $sale->grand_total, $sale->details()->count(), DB::table('kitchen_items')->get()->toArray()];

        $this->markSoldOut();

        $after = [$order->fresh()->status, $sale->fresh()->grand_total, $sale->details()->count(), DB::table('kitchen_items')->get()->toArray()];
        $this->assertEquals($before, $after);
        $this->actingAs($this->cashier)
            ->post(route('dine-orders.pay', $order), ['tenders' => [['method' => 'cash', 'amount' => 20000, 'cash_received' => 20000]]])
            ->assertSessionHasNoErrors();
        $this->assertSame('paid', $sale->fresh()->payment_status);
    }

    // BR-3, TC-2: one plain read, ahead of the stock lock and of every write.
    public function test_accept_takes_no_new_lock(): void
    {
        $order = $this->qrOrder();
        $this->actingAs($this->cashier);
        DB::enableQueryLog();

        // The service alone: no middleware query in the log.
        app(DineOrderService::class)->accept($order);

        $queries = collect(DB::getQueryLog())->pluck('query')->values();
        DB::disableQueryLog();
        $reads = $queries->filter(fn (string $query) => str_contains($query, 'menu_sold_outs'));
        $this->assertCount(1, $reads);
        $this->assertStringNotContainsString('for update', $reads->first()); // SQLite renders no lock clause; MySQL does
        $this->assertStringNotContainsString('share', $reads->first());
        $earlier = $queries->take($reads->keys()->first());
        $this->assertCount(0, $earlier->filter(fn (string $query) => preg_match('/^(insert|update|delete)|product_warehouse/i', $query) === 1));
    }
}
