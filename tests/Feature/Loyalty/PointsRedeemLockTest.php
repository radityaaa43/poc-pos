<?php

namespace Tests\Feature\Loyalty;

use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\Category;
use App\Models\CreditApprovalRequest;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\LoyaltyPointHistory;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Support\Checkout\CheckoutContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * #612: a redemption is checked against the balance read under the customer lock, inside the checkout
 * transaction. A1 fixes three modes: POS web refuses, the API caps, an offline sync caps and audits.
 */
class PointsRedeemLockTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private Product $product;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outlet = Outlet::create(['code' => 'OUT-1', 'name' => 'Outlet 1', 'is_active' => true]);
        $this->warehouse = Warehouse::create(['code' => 'WH-1', 'name' => 'Gudang 1', 'status' => 'active', 'outlet_id' => $this->outlet->id]);
        $this->product = Product::create([
            'title' => 'Produk Poin',
            'barcode' => 'PR-612',
            'sku' => 'SKU-PR-612',
            'image' => '',
            'description' => '',
            'buy_price' => 5000,
            'sell_price' => 30000,
            'stock' => 500,
            'category_id' => Category::create(['name' => 'Kategori', 'image' => '', 'description' => ''])->id,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
        ]);
        $this->product->warehouses()->attach($this->warehouse->id, ['stock' => 500]);

        $this->cashier = $this->staff('transactions-access', 'cashier-shifts-access');
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        Setting::setForOutlet('pay_later_enabled', '1', $this->outlet);
        // Direct service calls skip SetLocale; the web and the API both answer in id here.
        app()->setLocale('id');
    }

    // --------------------------------------------------------------------- P1: web refusal

    /** P1 / BR-1, BR-2: the web refuses and books nothing at all. */
    public function test_web_refuses_points_the_locked_balance_no_longer_holds(): void
    {
        $member = $this->member(50);
        $voucher = CustomerVoucher::create([
            'customer_id' => $member->id,
            'code' => 'VCR-612',
            'name' => 'Voucher 612',
            'discount_type' => CustomerVoucher::TYPE_FIXED_AMOUNT,
            'discount_value' => 1000,
            'minimum_order' => 0,
            'is_active' => true,
        ]);
        $this->cart();
        $stockBefore = [(int) $this->product->fresh()->stock, (int) $this->product->warehouses()->firstOrFail()->pivot->stock];

        // The balance drops between the controller's find() (model keeps 50) and the lock inside the checkout.
        $this->dropBalanceOnFirstRetrieval($member->id, 10);

        $response = $this->from(route('transactions.index'))->actingAs($this->cashier)->post(route('transactions.store'), [
            'customer_id' => $member->id,
            'customer_voucher_id' => $voucher->id,
            'redeem_points' => 40,
            'discount' => 0,
            'shipping_cost' => 0,
            'cash' => 100000,
        ]);

        $response->assertSessionHasErrors(['redeem_points' => $this->wording(10)]);

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, DB::table('transaction_details')->count());
        $this->assertSame(0, DB::table('transaction_tenders')->count());
        $this->assertSame(0, LoyaltyPointHistory::count());
        $this->assertSame(0, DB::table('receivables')->count());

        $this->assertFalse((bool) $voucher->fresh()->is_used, 'the voucher is not used');
        $this->assertSame(1, Cart::where('cashier_id', $this->cashier->id)->active()->count(), 'the cart stays');
        $this->assertSame(10, (int) $member->fresh()->loyalty_points);
        $this->assertSame($stockBefore, [(int) $this->product->fresh()->stock, (int) $this->product->warehouses()->firstOrFail()->pivot->stock]);
    }

    /** A2 / BR-5: the page sends the points its preview applied; a balance another sale spent before submit refuses. */
    public function test_web_refuses_when_the_previewed_points_were_spent_before_submit(): void
    {
        $member = $this->member(50);
        $this->cart();

        // The preview showed 30 points (Rp 27.000); another sale redeems 40 before this till submits.
        $member->decrement('loyalty_points', 40);

        $response = $this->from(route('transactions.index'))->actingAs($this->cashier)->post(route('transactions.store'), [
            'customer_id' => $member->id,
            'redeem_points' => 30,
            'discount' => 0,
            'shipping_cost' => 0,
            'cash' => 100000,
        ]);

        $response->assertSessionHasErrors(['redeem_points' => $this->wording(10)]);
        $this->assertSame(0, Transaction::count());
        $this->assertSame(10, (int) $member->fresh()->loyalty_points);
    }

    /** P1 variant: a pay-later sale redeeming points refuses the same way, before any receivable or credit guard. */
    public function test_a_pay_later_sale_refuses_the_same_way(): void
    {
        Setting::setForOutlet('pay_later_enabled', '1', $this->outlet);
        $member = $this->member(50);
        $this->cart();
        // Another sale spends 40 of the 50 before this till submits the pay-later sale.
        $member->decrement('loyalty_points', 40);

        $response = $this->from(route('transactions.index'))->actingAs($this->cashier)->post(route('transactions.store'), [
            'customer_id' => $member->id,
            'redeem_points' => 40,
            'pay_later' => true,
            'due_date' => now()->addDays(7)->toDateString(),
            'discount' => 0,
            'shipping_cost' => 0,
            'cash' => 0,
        ]);

        $response->assertSessionHasErrors(['redeem_points' => $this->wording(10)]);
        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, DB::table('receivables')->count());
        $this->assertSame(10, (int) $member->fresh()->loyalty_points);
    }

    // --------------------------------------------------------------------- P2: race

    /** P2 / BR-3, TC-4: two checkouts from one stale model book one sale, and the balance never goes below 0. */
    public function test_two_checkouts_from_one_stale_balance_book_one_sale_and_never_go_negative(): void
    {
        $member = $this->member(50);

        $this->cart();
        app(CheckoutService::class)->execute($this->context($member, 40));

        $this->cart();
        try {
            app(CheckoutService::class)->execute($this->context($member, 40));
            $this->fail('the second sale must be refused, not capped');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('redeem_points', $e->errors());
            $this->assertSame($this->wording(12), $e->errors()['redeem_points'][0]);
        }

        $this->assertSame(1, Transaction::count());
        $member->refresh();
        $this->assertSame(12, (int) $member->loyalty_points, '50 - 40 redeemed + 2 earned');
        $this->assertGreaterThanOrEqual(0, (int) $member->loyalty_points);
    }

    // --------------------------------------------------------------------- P3: negatives

    /** P3 / TC-3: redeeming exactly the balance is allowed. */
    public function test_redeem_equal_to_the_balance_passes(): void
    {
        $member = $this->member(10);
        $this->cart();

        $result = app(CheckoutService::class)->execute($this->context($member, 10));

        $this->assertSame(10, (int) $result->transaction->loyalty_points_redeemed);
        $this->assertSame(2, (int) $member->fresh()->loyalty_points, '10 - 10 redeemed + 2 earned');
    }

    /** P3 / TC-3: a guest, a non-member and a zero request are never refused. */
    public function test_guest_non_member_and_zero_are_never_refused(): void
    {
        // Guest: no customer at all.
        $this->cart();
        app(CheckoutService::class)->execute($this->context(null, 0));

        // Non-member with no points: the preview applies 0, so the page sends 0 and nothing can be short.
        $nonMember = Customer::create(['name' => 'Bukan Member', 'no_telp' => '628100', 'address' => 'Jl. Uji', 'is_loyalty_member' => false, 'loyalty_points' => 0]);
        $this->cart();
        app(CheckoutService::class)->execute($this->context($nonMember, 0)); // the preview applies 0

        // Member asking for nothing.
        $member = $this->member(50);
        $this->cart();
        app(CheckoutService::class)->execute($this->context($member, 0));

        $this->assertSame(3, Transaction::count());
    }

    /** P3 / TC-3: typing more than the balance is capped by the preview, so the page sends the applied 10 and the sale goes. */
    public function test_typing_more_than_the_balance_still_caps_without_refusing(): void
    {
        $member = $this->member(10);
        $this->cart();

        // The preview answered "Maks 10 poin" and the page sends that 10 (#612 A2), not the typed 500.
        $result = app(CheckoutService::class)->execute($this->context($member, 10));

        $this->assertSame(10, (int) $result->transaction->loyalty_points_redeemed);
        $this->assertSame(2, (int) $member->fresh()->loyalty_points);
    }

    // --------------------------------------------------------------------- P4: API caps

    /** P4 / BR-4: the token API records the capped redemption and answers without an error. */
    public function test_api_caps_the_redemption_to_the_locked_balance(): void
    {
        $member = $this->member(50);
        $this->cart();
        $this->dropBalanceOnFirstRetrieval($member->id, 10);
        Sanctum::actingAs($this->cashier, ['*']);

        $response = $this->postJson('/api/v1/pos/checkout', [
            'customer_id' => $member->id,
            'redeem_points' => 40,
            'cash' => 100000,
        ]);

        $response->assertSuccessful();
        $this->assertNull(data_get($response->json(), 'errors'));
        $this->assertArrayNotHasKey('redeem_points', (array) data_get($response->json(), 'errors', []));

        $transaction = Transaction::latest('id')->firstOrFail();
        $this->assertSame(10, (int) $transaction->loyalty_points_redeemed);
        $this->assertSame(1000, (int) $transaction->loyalty_discount_total);
        $this->assertSame(2, (int) $member->fresh()->loyalty_points, '10 - 10 + 2, never below 0');
    }

    // --------------------------------------------------------------------- P5: offline sync caps + audit

    /** P5 / BR-4: the offline sync caps, audits exactly once and leaves no cart. */
    public function test_offline_sync_caps_and_writes_one_audit_row(): void
    {
        $member = $this->member(50);
        $this->dropBalanceOnFirstRetrieval($member->id, 10);
        Sanctum::actingAs($this->cashier, ['*']);

        $response = $this->postJson('/api/v1/pos/transactions/sync', [
            'transactions' => [[
                'client_uuid' => '550e8400-e29b-41d4-a716-446655440612',
                'customer_id' => $member->id,
                'redeem_points' => 40,
                'cash' => 100000,
                'items' => [['product_id' => $this->product->id, 'qty' => 1]],
            ]],
        ]);

        $response->assertOk()->assertJsonPath('data.results.0.status', 'synced');

        $transaction = Transaction::latest('id')->firstOrFail();
        $this->assertSame(10, (int) $transaction->loyalty_points_redeemed);
        $this->assertSame(0, Cart::count(), 'the queued carts are consumed, none left behind');
        $this->assertSame(2, (int) $member->fresh()->loyalty_points);

        $audits = AuditLog::where('event', 'loyalty.redeem_short_on_sync')->get();
        $this->assertCount(1, $audits);
        $this->assertEquals(['asked' => 40, 'applied' => 10, 'balance' => 10], $audits->first()->meta);
    }

    // --------------------------------------------------------------------- P6: credit approval passes the locked row

    /** P6 / TC-9: an approved credit exception gets no points refusal, because the locked row is passed in. */
    public function test_credit_exception_approval_gets_no_points_refusal(): void
    {
        $budi = $this->member(50);
        $budi->forceFill(['may_buy_on_credit' => true, 'credit_limit' => 200000])->save();
        // A Rp 210.000 sale (7 x Rp 30.000) over a Rp 200.000 limit, with 10 points redeemed (Rp 1.000 off).
        $this->cart(7, 210000);

        $this->from(route('transactions.index'))->actingAs($this->cashier)->post(route('transactions.store'), [
            'pay_later' => '1',
            'customer_id' => $budi->id,
            'redeem_points' => 10,
            'discount' => 0,
            'due_date' => today()->addDays(7)->toDateString(),
            'note' => 'Meja 4',
            'credit_exception' => true,
        ])->assertSessionHasNoErrors();

        $request = CreditApprovalRequest::latest('id')->firstOrFail();

        $approver = $this->staff('customers-credit-approve');
        $this->from(route('discount-approvals.pending'))->actingAs($approver)
            ->post(route('credit-approvals.approve', $request), ['reason' => 'Pelanggan lama'])
            ->assertSessionHasNoErrors();

        $transaction = Transaction::latest('id')->firstOrFail();
        $this->assertSame(10, (int) $transaction->loyalty_points_redeemed);
        $this->assertSame(60, (int) $budi->fresh()->loyalty_points, '50 - 10 redeemed + 20 earned');
    }

    // --------------------------------------------------------------------- P7: wording

    /** P7 / TC-7: both sentences are exactly as the issue sets them, key for key. */
    public function test_the_wording_is_exact_in_both_languages(): void
    {
        $this->assertTrue(Lang::has('messages.loyalty.points_short', 'id'));
        $this->assertTrue(Lang::has('messages.loyalty.points_short', 'en'));

        $this->assertSame(
            'Poin pelanggan tidak cukup lagi (tersisa 7). Ulangi tanpa penukaran poin atau dengan poin lebih sedikit.',
            __('messages.loyalty.points_short', ['n' => 7], 'id'),
        );
        $this->assertSame(
            "The customer's points are no longer enough (7 left). Try again without redeeming points, or with fewer points.",
            __('messages.loyalty.points_short', ['n' => 7], 'en'),
        );
    }

    // --------------------------------------------------------------------- P8: query order

    /** P8 / TC-2, TC-10: a refused sale starts shift -> customer, has one customer select and no sale insert. */
    public function test_a_refused_sale_reads_the_shift_then_one_customer_and_writes_no_sale(): void
    {
        $member = $this->member(50);
        $this->cart();
        $this->dropBalanceOnFirstRetrieval($member->id, 10);

        $response = $this->captureCheckoutSteps(function () use ($member) {
            return $this->from(route('transactions.index'))->actingAs($this->cashier)->post(route('transactions.store'), [
                'customer_id' => $member->id,
                'redeem_points' => 40,
                'discount' => 0,
                'cash' => 100000,
            ]);
        }, $steps);

        $response->assertSessionHasErrors('redeem_points');
        $this->assertSame(['shift', 'customer'], array_slice($steps, 0, 2), 'the lock order is kept');
        $this->assertSame(1, count(array_filter($steps, fn (string $step) => $step === 'customer')), 'exactly one customer select');
        $this->assertNotContains('insert', $steps, 'a refused sale writes no transactions row');
    }

    /** P8 / TC-2: an accepted sale keeps the same shift -> customer prefix. */
    public function test_an_accepted_sale_keeps_the_shift_then_customer_prefix(): void
    {
        $member = $this->member(50);
        $this->cart();

        $response = $this->captureCheckoutSteps(function () use ($member) {
            return $this->from(route('transactions.index'))->actingAs($this->cashier)->post(route('transactions.store'), [
                'customer_id' => $member->id,
                'redeem_points' => 10,
                'discount' => 0,
                'cash' => 100000,
            ]);
        }, $steps);

        $response->assertSessionHasNoErrors();
        $this->assertSame(['shift', 'customer'], array_slice($steps, 0, 2));
        $this->assertContains('insert', $steps);
    }

    // --------------------------------------------------------------------- P9: previews keep the silent cap

    /** P9 / TC-8: both preview endpoints cap silently and still answer 200. */
    public function test_preview_endpoints_keep_the_silent_cap_and_answer_200(): void
    {
        $member = $this->member(50);
        $this->cart();

        $web = $this->actingAs($this->cashier)->postJson(route('transactions.pricing-preview'), [
            'customer_id' => $member->id,
            'redeem_points' => 500,
        ]);
        $web->assertOk();
        $this->assertSame(50, (int) data_get($web->json(), 'data.summary.applied_redeem_points'));

        Sanctum::actingAs($this->cashier, ['*']);
        $api = $this->getJson(route('api.transactions.pricing-preview', [
            'customer_id' => $member->id,
            'redeem_points' => 500,
        ]));
        $api->assertOk();
        $this->assertSame(50, (int) data_get($api->json(), 'data.summary.applied_redeem_points'));

        $this->assertSame(0, Transaction::count(), 'a preview never writes');
    }

    // --------------------------------------------------------------------- helpers

    private function member(int $points): Customer
    {
        return Customer::create([
            'name' => 'Member '.$points,
            'no_telp' => '628'.random_int(100000000, 999999999),
            'address' => 'Jl. Uji',
            'is_loyalty_member' => true,
            'member_code' => 'MEM-'.Str::upper(Str::random(6)),
            'loyalty_tier' => 'regular',
            'loyalty_points' => $points,
            'loyalty_member_since' => now()->subMonth(),
        ]);
    }

    private function staff(string ...$permissions): User
    {
        foreach ($permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $user = User::factory()->create();
        $user->givePermissionTo($permissions);
        // The web answers in the user's language; the default is id.
        $user->forceFill(['locale' => 'id', 'email_verified_at' => now()])->save();

        return $user;
    }

    private function cart(int $qty = 1, int $price = 30000): Cart
    {
        return Cart::create([
            'cashier_id' => $this->cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'qty' => $qty,
            'price' => $price,
        ]);
    }

    private function context(?Customer $customer, int $redeem, array $overrides = []): CheckoutContext
    {
        return new CheckoutContext(...[
            'userId' => $this->cashier->id,
            'customer' => $customer,
            'voucher' => null,
            'manualDiscount' => 0,
            'shippingCost' => 0,
            'requestedRedeemPoints' => $redeem,
            'isPayLater' => false,
            'dueDate' => null,
            'orderType' => null,
            'note' => null,
            'customerNpwp' => null,
            'isCashPayment' => true,
            'cashAmount' => 1000000,
            'paymentGateway' => null,
            'useTenders' => false,
            'tenderInput' => [],
            'outlet' => $this->outlet,
            'bankAccountId' => null,
        ] + $overrides);
    }

    private function wording(int $left, string $locale = 'id'): string
    {
        return __('messages.loyalty.points_short', ['n' => $left], $locale);
    }

    /** The model keeps the pre-lock value while the row drops, exactly the window between find() and the lock. */
    private function dropBalanceOnFirstRetrieval(int $customerId, int $to): void
    {
        $fired = false;
        Event::listen('eloquent.retrieved: '.Customer::class, function (Customer $customer) use ($customerId, $to, &$fired): void {
            if ($fired || (int) $customer->id !== $customerId) {
                return;
            }

            $fired = true;
            DB::table('customers')->where('id', $customerId)->update(['loyalty_points' => $to]);
        });
    }

    /** Runs the checkout and records the anchored lock/insert steps taken inside its own transaction. */
    private function captureCheckoutSteps(callable $checkout, ?array &$steps = null)
    {
        $steps = [];
        $outer = DB::transactionLevel();
        DB::listen(function ($query) use (&$steps, $outer): void {
            $patterns = [
                'shift' => '/^select \* from [`"]cashier_shifts[`"]/i',
                'customer' => '/^select \* from [`"]customers[`"]/i',
                'stock' => '/^select (\*|[`"]id[`"]) from [`"]product_warehouse[`"]/i',
                'insert' => '/^insert into [`"]transactions[`"]/i',
            ];

            foreach ($patterns as $step => $pattern) {
                if (DB::transactionLevel() === $outer + 1 && preg_match($pattern, $query->sql)) {
                    $steps[] = $step;
                }
            }
        });

        return $checkout();
    }
}
