<?php

namespace Tests\Feature\Transactions;

use App\Http\Controllers\Apps\DiscountApprovalController;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DiscountApprovalLog;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\LoyaltyService;
use App\Services\TransactionSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * A denied manual discount (#450, BR-4 and BR-6): 2 x Rp 10,000 with 11 % PPN, recomputed from what the sale
 * stored, whatever the outlet's rules say by then.
 */
class DiscountDenialTest extends TestCase
{
    use RefreshDatabase;

    private const PPN_WITH_SERVICE = ['service_charge_rate' => '5'];

    private const PB1_WITH_SERVICE = ['service_charge_rate' => '5', 'tax_kind' => 'pb1', 'pb1_rate' => '10'];

    private Outlet $outlet;

    private Warehouse $warehouse;

    private User $manager;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['transactions-access', 'cashier-shifts-access', 'discounts-approve'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->outlet = Outlet::create(['code' => 'DSC', 'name' => 'Discount']);
        $this->warehouse = Warehouse::create([
            'code' => 'WH-DSC', 'name' => 'Gudang', 'status' => 'active', 'outlet_id' => $this->outlet->id,
        ]);
        $category = Category::create(['name' => 'Kategori', 'image' => '', 'description' => '']);
        $this->product = Product::create([
            'title' => 'Nasi', 'barcode' => 'DSC-001', 'sku' => 'SKU-DSC-001', 'image' => '', 'description' => '',
            'buy_price' => 5000, 'sell_price' => 10000, 'stock' => 50, 'category_id' => $category->id,
            'tax_type' => 'exclusive', 'tax_rate' => 11,
        ]);
        $this->product->warehouses()->attach($this->warehouse->id, ['stock' => 50]);

        $this->manager = User::factory()->create();
        $this->manager->markEmailAsVerified();
        $this->manager->givePermissionTo(['transactions-access', 'cashier-shifts-access', 'discounts-approve']);
        $this->manager->outlets()->attach($this->outlet->id, ['is_default' => true]);

        // Every manual discount waits for approval.
        Setting::set('discount_approval_threshold', '1');
    }

    private function sell(array $rules, array $body = []): Transaction
    {
        foreach ($rules as $key => $value) {
            Setting::setForOutlet($key, $value, $this->outlet);
        }
        app(CashierShiftService::class)->openShift($this->manager, $this->manager, 0, null, $this->warehouse->id);
        Cart::create([
            'cashier_id' => $this->manager->id, 'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id, 'qty' => 2, 'price' => 20000,
        ]);

        $this->actingAs($this->manager)
            ->post(route('transactions.store'), $body + ['order_type' => 'in_store', 'discount' => 5000, 'cash' => 50000])
            ->assertSessionHasNoErrors();

        $sale = Transaction::sole();
        $this->assertSame('pending', $sale->discount_approval_status);

        return $sale;
    }

    private function deny(Transaction $sale): void
    {
        $this->post(route('discount-approvals.deny', $sale))->assertSessionHas('success');
    }

    private function bill(Transaction $sale): array
    {
        $sale->refresh();

        return [$sale->service_charge, $sale->tax_total, $sale->tax_base, $sale->grand_total];
    }

    /** Each bill is [service charge, tax, tax base, grand total], as sold with the discount and after denying it. */
    public static function deniedBills(): array
    {
        $delivery = ['order_type' => 'delivery', 'shipping_cost' => 10000];

        return [
            'PB1 with service charge' => [self::PB1_WITH_SERVICE, [], 5.0, [750, 1575, 15750, 17325], [1000, 2100, 21000, 23100]],
            'PPN with service charge' => [self::PPN_WITH_SERVICE, [], 5.0, [750, 2283, 20750, 18033], [1000, 2310, 21000, 23310]],
            // The stored service charge is 0 here, so only the stored rate can bring it back.
            'discount covering the whole bill' => [self::PB1_WITH_SERVICE, ['discount' => 20000], 5.0, [0, 0, 0, 0], [1000, 2100, 21000, 23100]],
            'PPN delivery with shipping' => [self::PPN_WITH_SERVICE, $delivery, 0.0, [0, 3300, 30000, 28300], [0, 3300, 30000, 33300]],
            'PB1 delivery with shipping' => [self::PB1_WITH_SERVICE, $delivery, 0.0, [0, 1500, 15000, 26500], [0, 2000, 20000, 32000]],
        ];
    }

    #[DataProvider('deniedBills')]
    public function test_denial_recomputes_from_the_rates_the_sale_stored(array $rules, array $body, float $rate, array $sold, array $restored): void
    {
        $sale = $this->sell($rules, $body);
        $this->assertSame($sold, $this->bill($sale));
        $this->assertSame($rate, (float) $sale->service_charge_rate);

        // Today's rules must not reach the sale.
        foreach (['service_charge_rate' => '50', 'tax_kind' => 'ppn', 'pb1_rate' => '25'] as $key => $value) {
            Setting::setForOutlet($key, $value, $this->outlet);
        }
        $this->product->update(['tax_rate' => 5]);

        $this->deny($sale);

        $this->assertSame($restored, $this->bill($sale));
        $this->assertSame(0, $sale->discount);
    }

    public function test_a_sale_from_before_the_bill_rules_only_gets_the_discount_back(): void
    {
        $sale = Transaction::create([
            'cashier_id' => $this->manager->id, 'warehouse_id' => $this->warehouse->id, 'invoice' => 'TRX-OLD',
            'grand_total' => 91000, 'discount' => 20000, 'tax_rate' => 11, 'tax_total' => 11000, 'cash' => 100000,
            'change' => 0, 'payment_method' => 'cash', 'payment_status' => 'pending_approval',
            'discount_approval_status' => 'pending',
        ]);

        $this->actingAs($this->manager);
        $this->deny($sale);

        $this->assertSame([0, 11000, null, 111000], $this->bill($sale));
    }

    public function test_a_second_denial_that_loaded_the_sale_earlier_adds_nothing(): void
    {
        $stale = $this->sell(self::PPN_WITH_SERVICE);
        $this->deny(Transaction::sole());

        // The second request passed the first check before the first one committed.
        try {
            app(DiscountApprovalController::class)->deny(request(), $stale);
            $this->fail('The second denial must be refused under the lock.');
        } catch (NotFoundHttpException) {
            $this->assertSame([1000, 2310, 21000, 23310], $this->bill(Transaction::sole()));
        }
    }

    public function test_the_receivable_of_a_pay_later_sale_follows_the_new_total(): void
    {
        Setting::setForOutlet('pay_later_enabled', '1', $this->outlet);
        $customer = Customer::create(['name' => 'Budi', 'no_telp' => '62811', 'address' => 'Jl. Satu']);
        $customer->forceFill(['may_buy_on_credit' => true])->save();
        $sale = $this->sell(self::PPN_WITH_SERVICE, [
            'pay_later' => '1', 'customer_id' => $customer->id, 'due_date' => now()->addWeek()->toDateString(), 'cash' => 0,
        ]);
        // Paid in full while the discount still waited.
        Receivable::sole()->update(['paid' => 18033, 'status' => 'paid']);

        $this->deny($sale);

        $receivable = Receivable::sole();
        $this->assertSame([23310.0, 5277.0, 'partial'], [$receivable->total, $receivable->remaining, $receivable->status]);
    }

    /** A denial touches the customer too, so it locks the shift, then the customer, before the sale (#494, #508). */
    public function test_denial_locks_the_shift_then_the_customer_before_the_sale(): void
    {
        Setting::set('loyalty_earn_rate_amount', '1000');
        $customer = Customer::create(['name' => 'Budi', 'no_telp' => '62812', 'address' => 'Jl. Satu']);
        $customer->forceFill(['is_loyalty_member' => true, 'loyalty_points' => 0, 'loyalty_total_spent' => 0])->save();
        $sale = $this->sell(self::PPN_WITH_SERVICE, ['customer_id' => $customer->id]);

        $this->actingAs($this->manager);
        $order = [];
        DB::listen(function ($query) use (&$order) {
            // Inside the denial's own transaction only (the test's outer transaction is level 1). `->value('id')` locks
            // run `select "id" from …`; SQLite compiles lockForUpdate to nothing, so match the id- and *-selects.
            if (DB::transactionLevel() > 1 && preg_match('/^select (\*|"id"|`id`) from ["`]?(cashier_shifts|customers|transactions)["`]?/i', $query->sql, $match)) {
                $order[] = strtolower($match[2]);
            }
        });

        $this->deny($sale);

        $first = [];
        foreach ($order as $index => $table) {
            $first[$table] ??= $index;
        }
        $this->assertArrayHasKey('cashier_shifts', $first);
        $this->assertArrayHasKey('customers', $first);
        $this->assertArrayHasKey('transactions', $first);
        $this->assertLessThan($first['customers'], $first['cashier_shifts'], 'shift before customer');
        $this->assertLessThan($first['transactions'], $first['customers'], 'customer before sale');
    }

    public function test_denial_recomputes_loyalty_points_and_total_spent(): void
    {
        Setting::set('loyalty_earn_rate_amount', '1000');
        $customer = Customer::create(['name' => 'Budi', 'no_telp' => '62812', 'address' => 'Jl. Satu']);
        $customer->forceFill([
            'is_loyalty_member' => true, 'loyalty_points' => 0, 'loyalty_total_spent' => 0,
        ])->save();

        $sale = $this->sell(self::PPN_WITH_SERVICE, ['customer_id' => $customer->id]);
        $oldTotal = (int) $sale->grand_total;
        $before = $customer->fresh();

        $this->deny($sale);

        $diff = (int) $sale->fresh()->grand_total - $oldTotal;
        $after = $customer->fresh();

        // Points and total spent follow the recomputed total: the difference's worth is added.
        $this->assertGreaterThan(0, $diff);
        $this->assertSame((int) $before->loyalty_total_spent + $diff, (int) $after->loyalty_total_spent);
        $this->assertSame(intdiv($diff, 1000), (int) $after->loyalty_points - (int) $before->loyalty_points);
        $this->assertDatabaseHas('loyalty_point_histories', ['customer_id' => $customer->id, 'transaction_id' => $sale->id]);
    }

    /** The earn rule is floored on the whole total, so a difference that crosses a rate still earns its point. */
    public function test_points_follow_the_full_total_across_an_earn_rate_boundary(): void
    {
        Setting::set('loyalty_earn_rate_amount', '10000');
        $customer = Customer::create(['name' => 'Budi', 'no_telp' => '62812', 'address' => 'Jl. Satu']);
        $customer->forceFill(['is_loyalty_member' => true, 'loyalty_points' => 0, 'loyalty_total_spent' => 0])->save();
        $sale = $this->sell(self::PPN_WITH_SERVICE, ['customer_id' => $customer->id]);
        $before = $customer->fresh();

        app(LoyaltyService::class)->awardAfterDenial($sale, 95000, 100000);

        $after = $customer->fresh();
        $this->assertSame(1, (int) $after->loyalty_points - (int) $before->loyalty_points);
        $this->assertSame(5000, (int) $after->loyalty_total_spent - (int) $before->loyalty_total_spent);
    }

    public function test_the_api_denial_recomputes_and_keeps_the_notes(): void
    {
        $sale = $this->sell(self::PPN_WITH_SERVICE);
        Sanctum::actingAs($this->manager, ['*']);

        $this->postJson('/api/v1/discount-approvals/'.$sale->id.'/deny', ['notes' => 'Terlalu besar'])->assertOk();

        $this->assertSame([1000, 2310, 21000, 23310], $this->bill($sale));
        $this->assertSame('Terlalu besar', DiscountApprovalLog::sole()->notes);
    }

    /** BR-1, TC-1: the cash taken stays in the sale's own shift, counted as a paid tender. */
    public function test_a_denied_cash_sale_keeps_the_cash_taken_in_its_shift_recap(): void
    {
        $sale = $this->sell(self::PPN_WITH_SERVICE);
        $received = (int) $sale->grand_total;
        $this->assertSame(18033, $received);

        $this->deny($sale);

        $sale->refresh();
        $this->assertSame(['split', 'unpaid'], [$sale->payment_method, $sale->payment_status]);

        $tender = $sale->tenders()->sole();
        $this->assertSame([TransactionTender::METHOD_CASH, TransactionTender::STATUS_PAID, $received], [
            $tender->method, $tender->payment_status, (int) $tender->amount,
        ]);
        $this->assertSame($sale->cashier_shift_id, $tender->cashier_shift_id);

        $summary = app(CashierShiftService::class)->calculateSummary($sale->cashierShift);
        $this->assertSame($received, $summary['cash_sales_total']);
        $this->assertSame($received, $summary['expected_cash']);
        $this->assertSame(0, $summary['non_cash_sales_total']);
    }

    // REQ-010 (#452 finding 1): a rounded cash sale denied afterwards keeps its rounding in the drawer, and a later
    // collect-rest does not drop it (the sale's cash_rounding is rebuilt from every tender's rounding).
    public function test_a_denied_rounded_cash_sale_keeps_its_rounding_in_the_recap(): void
    {
        Setting::setForOutlet('cash_rounding_unit', '100', $this->outlet);
        $sale = $this->sell(self::PPN_WITH_SERVICE);
        $this->assertSame(-33, (int) $sale->cash_rounding); // 18.033 -> the 18.000 the cashier took

        $this->deny($sale);

        $sale->refresh();
        $tender = $sale->tenders()->sole();
        $this->assertSame([18033, -33], [(int) $tender->amount, (int) $tender->rounding]);

        $summary = app(CashierShiftService::class)->calculateSummary($sale->cashierShift);
        $this->assertSame(-33, $summary['cash_rounding_total']);
        $this->assertSame(18000, $summary['expected_cash']); // the drawer holds the 18.000 the cashier took
    }

    // REQ-010: a rounding UP is in the drawer too — the tender holds the sale value and the +250 apart.
    public function test_a_denied_rounded_up_cash_sale_keeps_the_full_drawer_amount(): void
    {
        Setting::setForOutlet('cash_rounding_unit', '500', $this->outlet);
        $shift = app(CashierShiftService::class)->openShift($this->manager, $this->manager, 0, null, $this->warehouse->id);
        $sale = Transaction::create([
            'cashier_id' => $this->manager->id, 'cashier_shift_id' => $shift->id, 'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-RND-UP', 'cash' => 47500, 'change' => 0, 'discount' => 5000, 'cash_rounding' => 250,
            'grand_total' => 47250, 'payment_method' => 'cash', 'payment_status' => 'pending_approval',
            'discount_approval_status' => 'pending',
        ]);
        DiscountApprovalLog::create([
            'transaction_id' => $sale->id, 'cashier_id' => $this->manager->id, 'requested_discount' => 5000, 'status' => 'pending',
        ]);

        $this->actingAs($this->manager);
        $this->deny($sale);

        $sale->refresh();
        $tender = $sale->tenders()->sole();
        $this->assertSame([47250, 250], [(int) $tender->amount, (int) $tender->rounding]);

        $summary = app(CashierShiftService::class)->calculateSummary($shift);
        $this->assertSame(250, $summary['cash_rounding_total']);
        $this->assertSame(47500, $summary['expected_cash']); // the 47.500 handed over
    }

    public function test_collecting_the_rest_of_a_denied_rounded_sale_keeps_the_rounding(): void
    {
        Setting::setForOutlet('cash_rounding_unit', '100', $this->outlet);
        $sale = $this->sell(self::PPN_WITH_SERVICE);
        $this->deny($sale);

        $sale->refresh();
        $this->assertSame(5277, (int) $sale->unpaidAmount());
        $this->actingAs($this->manager);
        $settled = app(TransactionSettlementService::class)->collectRest($sale, $this->manager, [
            'payment_method' => 'cash', 'cash_amount' => 5300, // the rest rounds up to 5.300
        ]);

        $this->assertSame('paid', $settled->refresh()->payment_status);
        $this->assertSame(-10, (int) $settled->cash_rounding); // the kept -33 and the rest's +23
        $this->assertSame((int) $settled->tenders()->sum('rounding'), (int) $settled->cash_rounding);

        $summary = app(CashierShiftService::class)->calculateSummary($settled->cashierShift);
        $this->assertSame(-10, $summary['cash_rounding_total']);
        $this->assertSame(23300, $summary['expected_cash']); // 18.000 + 5.300 taken, less the 10 rounded off
    }

    /** @return array<string, array{string}> */
    public static function nonCashMethods(): array
    {
        return ['bank transfer' => ['bank_transfer'], 'gateway' => ['qris']];
    }

    /** BR-2: the rule covers every method — a paid non-cash sale keeps its money in the non-cash bucket. */
    #[DataProvider('nonCashMethods')]
    public function test_a_denied_non_cash_sale_keeps_the_money_under_its_own_method(string $method): void
    {
        $shift = app(CashierShiftService::class)->openShift($this->manager, $this->manager, 0, null, $this->warehouse->id);
        $sale = Transaction::create([
            'cashier_id' => $this->manager->id, 'cashier_shift_id' => $shift->id, 'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-'.Str::upper(Str::random(8)), 'cash' => 0, 'change' => 0, 'discount' => 5000,
            'grand_total' => 15000, 'payment_method' => $method, 'payment_status' => 'paid',
            'discount_approval_status' => 'pending',
        ]);
        $sale->tenders()->create([
            'method' => $method, 'amount' => 15000, 'payment_status' => TransactionTender::STATUS_PAID,
            'cashier_shift_id' => $shift->id,
        ]);
        DiscountApprovalLog::create([
            'transaction_id' => $sale->id, 'cashier_id' => $this->manager->id, 'requested_discount' => 5000, 'status' => 'pending',
        ]);

        $this->actingAs($this->manager);
        $this->deny($sale);

        $sale->refresh();
        $this->assertSame('split', $sale->payment_method);
        // The tender already there is kept, not duplicated.
        $this->assertSame(1, $sale->tenders()->count());

        $summary = app(CashierShiftService::class)->calculateSummary($shift);
        $this->assertSame(15000, $summary['non_cash_sales_total']);
        $this->assertSame(0, $summary['cash_sales_total']);
        $this->assertSame(0, $summary['expected_cash']);
    }

    /** Finding 1 (verifier, 2026-11-29): money taken at the till is not counted again as arriving after the close. */
    public function test_a_denial_after_the_shift_closed_counts_only_the_rest_as_paid_after_close(): void
    {
        $sale = $this->sell(self::PPN_WITH_SERVICE);
        $shift = $sale->cashierShift;
        $taken = (int) $sale->grand_total;

        // The cash was taken at the till but the shift closes with the discount still pending (#542 force close).
        app(CashierShiftService::class)->closeShift($shift, $this->manager, $taken, 'Tutup paksa', forceClose: true);

        $this->deny($sale);

        $payer = User::factory()->create();
        $payer->markEmailAsVerified();
        $payer->outlets()->attach($this->outlet->id, ['is_default' => true]);
        app(CashierShiftService::class)->openShift($payer, $payer, 0, null, $this->warehouse->id);
        $sale->refresh();
        $rest = $sale->unpaidAmount();
        $paid = app(TransactionSettlementService::class)->collectRest($sale, $payer, [
            'payment_method' => 'cash', 'cash_amount' => $rest,
        ]);

        // Only the rest arrived after the close; the cash from checkout keeps its own shift's recap (#531).
        $this->assertSame('paid', $paid->payment_status);
        $this->assertNotNull($sale->fresh()->paid_after_close_at);
        $this->assertSame($rest, (int) $sale->fresh()->paid_after_close_amount);
    }

    /** TC-2: Bayar selisih collects the rest through collectRest, and it counts in the shift that takes it. */
    public function test_the_denied_difference_is_collected_in_the_paying_shift(): void
    {
        $sale = $this->sell(self::PPN_WITH_SERVICE);
        $received = (int) $sale->grand_total;
        $this->deny($sale);

        $payer = User::factory()->create();
        $payer->markEmailAsVerified();
        $payer->outlets()->attach($this->outlet->id, ['is_default' => true]);
        $payingShift = app(CashierShiftService::class)->openShift($payer, $payer, 0, null, $this->warehouse->id);

        $paid = app(TransactionSettlementService::class)->collectRest($sale->fresh(), $payer, [
            'payment_method' => 'cash', 'cash_amount' => 5277,
        ]);

        $this->assertSame('paid', $paid->payment_status);
        $rest = $paid->tenders()->where('cashier_shift_id', $payingShift->id)->sole();
        $this->assertSame([TransactionTender::METHOD_CASH, 5277], [$rest->method, (int) $rest->amount]);

        // The shift that took the rest counts only the rest; the sale's own shift keeps what it already took.
        $this->assertSame(5277, app(CashierShiftService::class)->calculateSummary($payingShift)['cash_sales_total']);
        $this->assertSame($received, app(CashierShiftService::class)->calculateSummary($sale->cashierShift)['cash_sales_total']);
    }
}
