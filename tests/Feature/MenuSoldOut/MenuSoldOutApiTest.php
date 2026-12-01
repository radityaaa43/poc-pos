<?php

namespace Tests\Feature\MenuSoldOut;

use App\Models\Cart;
use App\Models\Transaction;
use App\Services\MenuSoldOutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\DineIn\Concerns\MakesPosTableOrders;
use Tests\TestCase;

/** REQ-014 AC-10: the mobile API reports a marked menu as sold out and refuses to sell it. */
class MenuSoldOutApiTest extends TestCase
{
    use MakesPosTableOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPosTable();
        Sanctum::actingAs($this->cashier, ['*']);
    }

    private function markSoldOut(): void
    {
        app(MenuSoldOutService::class)->mark($this->outlet, $this->nasi, $this->cashier);
    }

    private function refusal(): string
    {
        // The API answers in the app's default language, which the environment sets.
        return __('messages.menu_sold_out.refused', ['menu' => 'Nasi goreng']);
    }

    public function test_products_report_sold_out_for_a_marked_menu(): void
    {
        $this->product('Es teh', 5000);

        $this->getJson('/api/v1/pos/products?search=Nasi')->assertOk()->assertJsonPath('data.0.sold_out', false);

        $this->markSoldOut();

        $this->getJson('/api/v1/pos/products?search=Nasi')->assertOk()->assertJsonPath('data.0.sold_out', true);
        $this->getJson('/api/v1/pos/products?search=Es')->assertOk()->assertJsonPath('data.0.sold_out', false);
    }

    public function test_adding_a_marked_menu_is_refused(): void
    {
        $this->markSoldOut();

        $this->postJson('/api/v1/pos/cart', ['product_id' => $this->nasi->id, 'qty' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('message', $this->refusal());

        $this->assertSame(0, Cart::count());
    }

    public function test_api_checkout_refused(): void
    {
        $this->cart();
        $this->markSoldOut();

        $this->postJson('/api/v1/pos/checkout', ['cash' => 100000])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cart.0', $this->refusal());

        $this->assertSame(0, Transaction::count());
        $this->assertSame(1, Cart::active()->count());
    }

    public function test_api_checkout_with_only_cart_ids_still_refused(): void
    {
        $line = $this->cart();
        $this->markSoldOut();

        // Neither field a client can send makes this an offline sync.
        $this->postJson('/api/v1/pos/checkout', ['cash' => 100000, 'only_cart_ids' => [$line->id], 'offline_sync' => true])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cart.0', $this->refusal());

        $this->assertSame(0, Transaction::count());
    }
}
