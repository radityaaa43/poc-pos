<?php

namespace Tests\Feature\Transactions;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** REQ-010 AC-08: a cash sale is rounded at the till; the sale, its tax and the non-cash paths never move. */
class CashRoundingCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Warehouse $warehouse;

    private Outlet $outlet;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->cashier = User::where('email', 'cashier@gmail.com')->first();
        $this->cashier->markEmailAsVerified();

        $this->outlet = Outlet::create(['code' => 'MAL', 'name' => 'Outlet Mall', 'is_sales_enabled' => true]);
        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
            'outlet_id' => $this->outlet->id,
        ]);

        $category = Category::create(['name' => 'Kategori Test', 'image' => 'categories/test.jpg', 'description' => 'Kategori untuk test']);
        $this->product = Product::create([
            'title' => 'Produk Test',
            'sku' => 'SKU-CO-'.uniqid(),
            'buy_price' => 5000,
            'sell_price' => 47250,
            'stock' => 100,
            'image' => 'products/test.jpg',
            'barcode' => 'BC-CO-'.uniqid(),
            'description' => 'Deskripsi produk test',
            'tax_rate' => 0,
            'category_id' => $category->id,
        ]);
        $this->warehouse->products()->attach($this->product->id, ['stock' => 100]);

        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 0, null, $this->warehouse->id);

        $this->actingAs($this->cashier);
    }

    private function rounding(int $unit): void
    {
        Setting::setForOutlet('cash_rounding_unit', (string) $unit, $this->outlet);
    }

    private function addLine(int $price = 47250): void
    {
        // The cart prices the line from the product (addToCart takes no price), so the sale's total is set here.
        if ((int) $this->product->sell_price !== $price) {
            $this->product->update(['sell_price' => $price]);
        }

        $this->post(route('transactions.addToCart'), [
            'product_id' => $this->product->id,
            'qty' => 1,
        ]);
    }

    private function cashContext(int $cashAmount, bool $payLater = false, ?string $gateway = null): CheckoutContext
    {
        return new CheckoutContext(
            userId: $this->cashier->id,
            customer: null,
            voucher: null,
            manualDiscount: 0,
            shippingCost: 0,
            requestedRedeemPoints: 0,
            isPayLater: $payLater,
            dueDate: null,
            orderType: null,
            note: $payLater ? 'Tamu' : null,
            customerNpwp: null,
            isCashPayment: ! $payLater && $gateway === null,
            cashAmount: $cashAmount,
            paymentGateway: $gateway,
            useTenders: false,
            tenderInput: [],
            outlet: $this->outlet,
            bankAccountId: null,
        );
    }

    public function test_cash_sale_rounds_up_and_records_apart(): void
    {
        $this->rounding(500);
        $this->addLine(47250);

        $result = app(CheckoutService::class)->execute($this->cashContext(47500));
        $sale = $result->transaction->fresh();

        // AC-08: the sale and its tax stay 47.250; only the cash handed over is rounded.
        $this->assertSame(47250, (int) $sale->grand_total);
        $this->assertSame(0, (int) $sale->tax_total);
        $this->assertSame(250, (int) $sale->cash_rounding);
        $this->assertSame(47500, (int) $sale->cash);
        $this->assertSame(0, (int) $sale->change);
    }

    public function test_rounds_down_is_negative(): void
    {
        $this->rounding(500);
        $this->addLine(47240);

        $sale = app(CheckoutService::class)->execute($this->cashContext(47000))->transaction->fresh();

        $this->assertSame(47240, (int) $sale->grand_total);
        $this->assertSame(-240, (int) $sale->cash_rounding);
        $this->assertSame(47000, (int) $sale->cash);
        $this->assertSame(0, (int) $sale->change);
    }

    public function test_exact_multiple_has_no_rounding(): void
    {
        $this->rounding(500);
        $this->addLine(47000);

        $sale = app(CheckoutService::class)->execute($this->cashContext(47000))->transaction->fresh();

        $this->assertSame(0, (int) $sale->cash_rounding);
        $this->assertSame(0, (int) $sale->change);
    }

    public function test_cash_below_the_due_is_refused(): void
    {
        $this->rounding(500);
        $this->addLine(47250);

        // The exact total is below the rounded due: refused with the existing message.
        try {
            app(CheckoutService::class)->execute($this->cashContext(47250));
            $this->fail('Expected the cash at the grand total to be refused at a rounding outlet.');
        } catch (ValidationException $e) {
            $this->assertSame(['Uang tunai kurang dari total belanja.'], $e->errors()['cash']);
        }
        $this->assertSame(0, Transaction::count());

        // The due is accepted, and more gives the right change.
        $sale = app(CheckoutService::class)->execute($this->cashContext(50000))->transaction->fresh();
        $this->assertSame(250, (int) $sale->cash_rounding);
        $this->assertSame(2500, (int) $sale->change);
    }

    public function test_non_cash_is_never_rounded(): void
    {
        $this->rounding(500);

        // Pay later: nothing is handed over now.
        $this->addLine(47250);
        $payLater = app(CheckoutService::class)->execute($this->cashContext(0, payLater: true))->transaction->fresh();
        $this->assertSame('pay_later', $payLater->payment_method);
        $this->assertSame(0, (int) $payLater->cash_rounding);

        // A gateway sale is settled elsewhere: no cash, no rounding.
        $this->addLine(47250);
        $gateway = app(CheckoutService::class)->execute($this->cashContext(0, gateway: 'qris'))->transaction->fresh();
        $this->assertSame('qris', $gateway->payment_method);
        $this->assertSame(0, (int) $gateway->cash_rounding);
    }

    public function test_client_cannot_set_rounding(): void
    {
        $this->rounding(500);
        $this->addLine(47250);

        $this->post(route('transactions.store'), [
            'cash' => 47500,
            'rounding' => 999999,
            'cash_rounding' => 999999,
        ])->assertSessionHasNoErrors();

        $this->assertSame(250, (int) Transaction::latest('id')->first()->cash_rounding);
    }

    public function test_unit_zero_behaves_as_today(): void
    {
        // Default: no stored unit means rounding is off.
        $this->addLine(47250);

        $sale = app(CheckoutService::class)->execute($this->cashContext(47250))->transaction->fresh();

        $this->assertSame(0, (int) $sale->cash_rounding);
        $this->assertSame(0, (int) $sale->change);
    }

    public function test_setting_changed_after_preview_is_recomputed(): void
    {
        // A page loaded before rounding was turned on still sends the exact total; the server recomputes the due.
        $this->addLine(47250);
        $this->rounding(500);

        try {
            app(CheckoutService::class)->execute($this->cashContext(47250));
            $this->fail('Expected the server to recompute the due with the current setting.');
        } catch (ValidationException $e) {
            $this->assertSame(['Uang tunai kurang dari total belanja.'], $e->errors()['cash']);
        }
        $this->assertSame(0, Transaction::count());
    }
}
