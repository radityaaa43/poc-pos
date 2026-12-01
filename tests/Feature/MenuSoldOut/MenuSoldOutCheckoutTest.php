<?php

namespace Tests\Feature\MenuSoldOut;

use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\DineOrder;
use App\Models\PaymentSetting;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Services\MenuSoldOutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\DineIn\Concerns\MakesPosTableOrders;
use Tests\TestCase;

/** REQ-014 AC-07 to AC-09: a marked menu is refused on every POS path before anything is written; offline sales sync. */
class MenuSoldOutCheckoutTest extends TestCase
{
    use MakesPosTableOrders, RefreshDatabase;

    private const REFUSAL = 'Nasi goreng sudah habis hari ini. Hapus dari keranjang untuk melanjutkan.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPosTable();
        // The web answers in the user's language; the test client would otherwise ask for English.
        $this->cashier->update(['locale' => 'id']);
        Setting::setForOutlet('pay_later_enabled', '1', $this->outlet);
        Http::fake();
    }

    private function markSoldOut(): void
    {
        app(MenuSoldOutService::class)->mark($this->outlet, $this->nasi, $this->cashier);
    }

    /** @return array<string, array{string}> */
    public static function methods(): array
    {
        return [
            'cash' => ['cash'], 'bank transfer' => ['transfer'], 'gateway' => ['gateway'], 'split' => ['split'], 'pay later' => ['later'],
        ];
    }

    /** The checkout fields of one payment method, with the settings it needs to get as far as the checkout. */
    private function payment(string $method): array
    {
        $bank = BankAccount::create(['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'Toko', 'is_active' => true]);
        PaymentSetting::create([
            'default_gateway' => 'cash', 'bank_transfer_enabled' => true,
            'midtrans_enabled' => true, 'midtrans_server_key' => 'test-server-key', 'midtrans_client_key' => 'test-client-key',
        ]);

        return match ($method) {
            'cash' => ['cash' => 100000],
            'transfer' => ['payment_gateway' => 'bank_transfer', 'bank_account_id' => $bank->id],
            'gateway' => ['payment_gateway' => 'midtrans'],
            'split' => ['tenders' => [
                ['method' => 'cash', 'amount' => 10000, 'cash_received' => 10000],
                ['method' => 'bank_transfer', 'amount' => 10000, 'bank_account_id' => $bank->id],
            ]],
            'later' => ['pay_later' => '1', 'note' => 'Meja 4'],
        };
    }

    #[DataProvider('methods')]
    public function test_a_menu_marked_after_it_went_into_the_cart_is_refused(string $method): void
    {
        $line = $this->cart();
        $payment = $this->payment($method);
        $this->markSoldOut();

        $this->actingAs($this->cashier)->from(route('transactions.index'))
            ->post(route('transactions.store'), $payment)
            ->assertRedirect(route('transactions.index'))
            ->assertSessionHasErrors(['cart' => self::REFUSAL]);

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, TransactionTender::count());
        $this->assertSame([[$line->id, 2]], Cart::active()->get()->map(fn (Cart $cart) => [$cart->id, (int) $cart->qty])->all());
        $this->assertSame(100, $this->nasi->fresh()->stock);
        Http::assertNothingSent();
    }

    public function test_the_same_cart_sells_when_nothing_is_marked(): void
    {
        $this->cart();

        $this->actingAs($this->cashier)->post(route('transactions.store'), ['cash' => 100000])->assertSessionHasNoErrors();

        $this->assertSame(1, Transaction::count());
    }

    public function test_pos_table_order_refused(): void
    {
        $this->cart();
        $this->markSoldOut();

        $this->send()->assertSessionHasErrors(['cart' => self::REFUSAL]);

        $this->assertSame(0, DineOrder::count());
        $this->assertSame(1, Cart::active()->count());
        $this->assertSame(100, $this->nasi->fresh()->stock);
    }

    public function test_adding_a_marked_menu_to_the_cart_is_refused(): void
    {
        $this->markSoldOut();

        $this->actingAs($this->cashier)->from(route('transactions.index'))
            ->post(route('transactions.addToCart'), ['product_id' => $this->nasi->id, 'qty' => 1])
            ->assertSessionHasErrors(['message' => self::REFUSAL]);

        $this->assertSame(0, Cart::count());
    }

    public function test_offline_sync_accepts_a_marked_menu(): void
    {
        $this->markSoldOut();
        Sanctum::actingAs($this->cashier, ['*']);

        $this->postJson('/api/v1/pos/transactions/sync', ['transactions' => [[
            'client_uuid' => '550e8400-e29b-41d4-a716-446655440695',
            'items' => [['product_id' => $this->nasi->id, 'qty' => 2, 'unit_id' => null]],
            'cash' => 100000,
        ]]])->assertOk()->assertJsonPath('data.results.0.status', 'synced');

        $sale = Transaction::sole();
        $this->assertSame([20000, 100000, 'paid'], [(int) $sale->grand_total, (int) $sale->cash, $sale->payment_status]);
        $this->assertSame(98, $this->nasi->fresh()->stock);
        $this->assertSame(98, $this->nasi->fresh()->stockIn($this->warehouse->id));
    }
}
