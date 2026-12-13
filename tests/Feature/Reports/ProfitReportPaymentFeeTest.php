<?php

namespace Tests\Feature\Reports;

use App\Models\BankAccount;
use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\PaymentFeeRate;
use App\Models\Profit;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\ProfitCost\PaymentFeeCostLine;
use App\Services\ProfitCost\ProfitCostScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * REQ-013, #690: Biaya transaksi pembayaran on the profit report. The fee is worked out on every payment received, at
 * the rate in force at that outlet on the day it arrived.
 */
class ProfitReportPaymentFeeTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    private const DAY = '2026-05-10';

    private const NEXT = '2026-05-11';

    private Outlet $outlet;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Permission::firstOrCreate(['name' => 'profits-access', 'guard_name' => 'web']);
        $this->setUpDineBill();
        $this->outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->warehouse->update(['outlet_id' => $this->outlet->id]);
        $this->cashier->outlets()->attach($this->outlet->id, ['is_default' => true]);
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('profits-access');
        $this->user->outlets()->attach($this->outlet->id, ['is_default' => true]);
        $this->travelToDay(self::DAY);
    }

    public function test_single_sale_counts_on_the_day_it_became_paid(): void
    {
        $this->rate('qris', 0.7);
        $sale = $this->sale('qris', 100000, 'pending');
        $this->travelToDay(self::NEXT);

        $sale->update(['payment_status' => 'paid']);

        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertSame(700, $this->fee(self::NEXT));
    }

    public function test_late_booked_payment_counts_the_day_received(): void
    {
        $this->rate('qris', 0.7);
        $sale = $this->sale('qris', 100000, 'failed');
        $this->travelToDay(self::NEXT);

        $sale->update(['payment_status' => 'paid']);

        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertSame(700, $this->fee(self::NEXT));
    }

    public function test_flagged_duplicate_is_not_counted(): void
    {
        $this->useGateway('midtrans');
        $this->rate('cash', 1);
        $this->rate('midtrans', 5);
        // Settled in cash at the till after its QR expired: the gateway money that arrives later is flagged for refund.
        $sale = $this->sale('cash', self::TOTAL);
        $this->tender($sale, 'cash', self::TOTAL);

        $this->notify('midtrans', $sale->invoice, 'paid')->assertOk();

        $this->assertNotNull($sale->fresh()->late_superseded_payment_at);
        $this->assertSame(250, $this->fee(self::DAY));
        $this->assertSame([['method' => 'cash', 'payments' => 1, 'received' => self::TOTAL, 'fee' => 250]], $this->detail(self::DAY)['methods']);
    }

    /** @return array<string, array{string, string}> */
    public static function unreceived(): array
    {
        return [
            'pending' => ['qris', 'pending'],
            'failed' => ['qris', 'failed'],
            'expired' => ['qris', 'expired'],
            'unpaid pay later' => ['pay_later', 'unpaid'],
            'waiting for a discount approval' => ['cash', 'pending_approval'],
            // Their money is in the dine-in ledger or the tenders, never in the sale's own total.
            'a bill split by items' => [Transaction::METHOD_BILL_SPLIT, 'paid'],
            'an open bill' => [Transaction::METHOD_OPEN_BILL, 'paid'],
        ];
    }

    #[DataProvider('unreceived')]
    public function test_unreceived_states_have_no_fee(string $method, string $status): void
    {
        $this->rate('qris', 1);
        $this->rate('cash', 1);
        $this->sale($method, 100000, $status);

        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertSame([], $this->detail(self::DAY)['methods']);
        $this->assertSame(['payments' => 0, 'received' => 0], $this->detail(self::DAY)['other']);
    }

    public function test_unpaid_parts_of_a_split_have_no_fee(): void
    {
        $this->rate('qris', 1);
        $sale = $this->sale('split', 100000, 'pending');
        $this->tender($sale, 'qris', 60000, 'pending');
        $this->tender($sale, 'qris', 40000, 'failed');

        $this->assertSame(0, $this->fee(self::DAY));
    }

    public function test_fee_stays_after_a_return(): void
    {
        $this->cashier->givePermissionTo(array_map(
            fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']),
            ['sales-returns-access', 'sales-returns-create', 'sales-returns-complete', 'transactions-access'],
        ));
        $this->rate('cash', 1);
        $order = $this->acceptedOrder();
        $this->cashierPays($order);

        $this->returnFromBill($this->bill($order), $this->plain);

        $this->assertSame(250, $this->fee(self::DAY));
    }

    public function test_split_uses_each_methods_rate(): void
    {
        $this->rate('qris', 0.7);
        $this->rate('bank_transfer', 0, 1000);
        $sale = $this->sale('split', 150000);
        $this->tender($sale, 'cash', 40000);
        $this->tender($sale, 'qris', 60000);
        $this->tender($sale, 'bank_transfer', 50000);

        $this->assertSame(1420, $this->fee(self::DAY));
        $this->assertSame([
            ['method' => 'cash', 'payments' => 1, 'received' => 40000, 'fee' => null],
            ['method' => 'bank_transfer', 'payments' => 1, 'received' => 50000, 'fee' => 1000],
            ['method' => 'qris', 'payments' => 1, 'received' => 60000, 'fee' => 420],
        ], $this->detail(self::DAY)['methods']);
    }

    public function test_collected_rest_counts_on_its_day(): void
    {
        $this->rate('qris', 1);
        $this->rate('cash', 2);
        $sale = $this->sale('split', 100000, 'failed');
        $this->tender($sale, 'qris', 60000, 'paid', now()->toDateTimeString());
        $this->travelToDay(self::NEXT);
        $this->tender($sale, 'cash', 40000, 'paid', now()->toDateTimeString());
        $sale->update(['payment_status' => 'paid']);

        $this->assertSame(600, $this->fee(self::DAY));
        $this->assertSame(800, $this->fee(self::NEXT));
    }

    public function test_short_transfer_counts_the_received_amount(): void
    {
        $this->rate('bank_transfer', 1);
        $this->sale('bank_transfer', 100000)->forceFill(['transfer_received_amount' => 90000])->save();

        $this->assertSame(900, $this->fee(self::DAY));
    }

    public function test_pay_later_settled_later_counts_on_settlement_day(): void
    {
        $this->rate('cash', 1);
        $sale = $this->sale('pay_later', 100000, 'unpaid');
        $this->travelToDay(self::NEXT);
        $this->tender($sale, 'cash', 100000, 'paid', now()->toDateTimeString());
        $sale->update(['payment_method' => 'cash', 'payment_status' => 'paid']);

        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertSame(1000, $this->fee(self::NEXT));
    }

    public function test_null_paid_at_tender_uses_the_sale_date(): void
    {
        $this->rate('cash', 1);
        $sale = $this->sale('split', 100000);
        $this->travelToDay(self::NEXT);
        $this->tender($sale, 'cash', 100000);

        $this->assertSame(1000, $this->fee(self::DAY));
        $this->assertSame(0, $this->fee(self::NEXT));
    }

    /** Sales from before the column have no `paid_at`: nothing is back-filled, they keep their sale date. */
    public function test_a_sale_from_before_the_column_uses_the_sale_date(): void
    {
        $this->rate('cash', 1);
        $this->sale('cash', 100000)->forceFill(['paid_at' => null])->save();

        $this->assertSame(1000, $this->fee(self::DAY));
    }

    public function test_rate_change_does_not_rewrite_past_fees(): void
    {
        $this->rate('qris', 0.7);
        $this->sale('qris', 100000);
        $this->travelToDay(self::NEXT);
        $this->rate('qris', 1, 0, self::NEXT);
        $this->sale('qris', 100000);

        $this->assertSame(700, $this->fee(self::DAY));
        $this->assertSame(1700, $this->fee(self::DAY, self::NEXT));
    }

    public function test_no_rate_means_zero_and_not_configured(): void
    {
        Profit::create(['transaction_id' => $this->sale('qris', 100000)->id, 'total' => 30000]);

        $summary = $this->page()['summary'];

        $this->assertSame(0, $this->feeLine($summary)['amount']);
        $this->assertFalse($this->feeLine($summary)['detail']['configured']);
        $this->assertNull($this->feeLine($summary)['detail']['methods'][0]['fee']);
        $this->assertSame($summary['profit_after_waste'], $summary['net_profit']);
    }

    /** #690 BR-1: a method without a rate has no figure, a saved 0 % rate is a figure. */
    public function test_a_saved_zero_rate_is_zero_and_a_missing_rate_is_no_figure(): void
    {
        $this->rate('cash', 0);
        $this->sale('cash', 50000);
        $this->sale('qris', 100000);

        $this->assertSame([0, null], array_column($this->detail(self::DAY)['methods'], 'fee'));
        $this->assertSame(0, $this->fee(self::DAY));
    }

    public function test_net_profit_takes_the_fee_off_and_can_be_negative(): void
    {
        $this->rate('qris', 1);
        Profit::create(['transaction_id' => $this->sale('qris', 100000)->id, 'total' => 400]);

        $summary = $this->page()['summary'];

        $this->assertSame(1000, $this->feeLine($summary)['amount']);
        $this->assertSame(-600, $summary['net_profit']);
    }

    /** A gateway's own name for the method has no rate of its own: its money is listed apart, without a fee. */
    public function test_unrated_gateway_method_goes_to_other(): void
    {
        $this->rate('midtrans', 5);
        $this->sale('gopay', 100000);

        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertSame([], $this->detail(self::DAY)['methods']);
        $this->assertSame(['payments' => 1, 'received' => 100000], $this->detail(self::DAY)['other']);
    }

    public function test_per_payment_rounding_is_not_rounding_of_the_total(): void
    {
        // 0,7 % of 1.050 is 7,35 and rounds to 7; of the two together (14,7) it would be 15.
        $this->rate('qris', 0.7);
        $this->sale('qris', 1050);
        $this->sale('qris', 1050);

        $this->assertSame(14, $this->fee(self::DAY));
    }

    public function test_open_period(): void
    {
        $this->rate('cash', 1, 0, '2025-01-01');
        $this->travelToDay('2025-01-02');
        $this->sale('cash', 100000);
        $this->travelToDay(self::DAY);
        $this->sale('cash', 200000);

        $this->assertSame(3000, $this->fee(null, null));
        $this->assertSame(3000, $this->fee(null, self::DAY));
        $this->assertSame(2000, $this->fee(self::DAY, null));
        $this->assertSame(1000, $this->fee(null, '2025-01-02'));
    }

    public function test_other_outlet_is_invisible(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $warehouse = Warehouse::create(['outlet_id' => $other->id, 'code' => 'WH-B', 'name' => 'WH-B', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
        PaymentFeeRate::create(['outlet_id' => $other->id, 'method' => 'cash', 'rate_percent' => 5, 'fixed_amount' => 0, 'effective_from' => self::DAY]);
        $this->sale('cash', 100000, 'paid', $warehouse);
        $this->creditPayment('cash', 5000, self::DAY, $warehouse);
        $this->sale('cash', 100000);

        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertFalse($this->detail(self::DAY)['configured']);
        $this->assertSame(100000, $this->detail(self::DAY)['methods'][0]['received']);
    }

    /** Asked of the line itself: a date that is not one must not widen the period, or reach the database. */
    public function test_garbage_date_is_empty(): void
    {
        $this->rate('cash', 1);
        $this->sale('cash', 100000);

        $this->assertSame(0, app(PaymentFeeCostLine::class)->amount($this->scope('abc', null)));
    }

    /** @return array<string, array{array<string, int|string>}> */
    public static function saleFilters(): array
    {
        return [
            'invoice' => [['invoice' => 'INV']],
            'cashier' => [['cashier_id' => 1]],
            'customer' => [['customer_id' => 1]],
            'warehouse' => [['warehouse_id' => 'own']],
        ];
    }

    #[DataProvider('saleFilters')]
    public function test_sale_filters_hide_the_fee_and_net_profit(array $filter): void
    {
        $this->rate('cash', 1);
        $this->sale('cash', 100000);
        // The shop's warehouse is made in setUp, after the provider has run.
        if (isset($filter['warehouse_id'])) {
            $filter['warehouse_id'] = $this->warehouse->id;
        }

        $summary = $this->page($filter)['summary'];

        $this->assertSame(['key' => 'payment_fee', 'amount' => null, 'failed' => false], $this->feeLine($summary));
        $this->assertNull($summary['net_profit']);
    }

    public function test_synced_offline_sale_counts_on_sync(): void
    {
        $this->rate('cash', 1);
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        $this->travelToDay(self::NEXT);
        Sanctum::actingAs($this->cashier, ['*']);

        $this->postJson('/api/v1/pos/transactions/sync', ['transactions' => [[
            'client_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'items' => [['product_id' => $this->plain->id, 'qty' => 2, 'unit_id' => null]],
            'cash' => 100000,
        ]]])->assertOk()->assertJsonPath('data.results.0.status', 'synced');

        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertSame(100, $this->fee(self::NEXT));
    }

    public function test_provider_failure_does_not_break_the_report(): void
    {
        Exceptions::fake();
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'payment_fee_rates')) {
                throw new RuntimeException('rates unreadable');
            }
        });

        $summary = $this->page()['summary'];

        $this->assertSame(['key' => 'payment_fee', 'amount' => null, 'failed' => true], $this->feeLine($summary));
        $this->assertNull($summary['net_profit']);
        $this->assertSame(0, $summary['profit_after_waste']);
        Exceptions::assertReported(RuntimeException::class);
    }

    /** The fee is on the money the shift recap says was received: same sales, same totals. */
    public function test_received_money_matches_the_shift_recap(): void
    {
        $shift = app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        $account = BankAccount::create(['bank_name' => 'BCA', 'account_number' => '123', 'account_name' => 'Toko', 'is_active' => true, 'sort_order' => 0]);
        $this->sale('cash', 25000, 'paid', null, $shift);
        $this->sale('qris', 40000, 'paid', null, $shift);
        $this->sale('qris', 99000, 'pending', null, $shift);
        $this->sale('bank_transfer', 15000, 'paid', null, $shift)->update(['bank_account_id' => $account->id]);
        $split = $this->sale('split', 30000, 'paid', null, $shift);
        $this->tender($split, 'cash', 10000);
        $this->tender($split, 'bank_transfer', 20000);
        // A pay-later bill after its settlement at the till: it takes the method it was paid with.
        $settled = $this->sale('cash', 12000, 'paid', null, $shift);
        $settled->update(['is_pay_later' => true]);
        $this->tender($settled, 'cash', 12000, 'paid', now()->toDateTimeString());
        // Two tables paid in one go: the money is a ledger row, not either bill's total.
        $this->payTwoTables(['method' => 'cash', 'cash_received' => 35000]);

        $recap = app(CashierShiftService::class)->calculateSummary($shift->fresh());
        $received = collect($this->detail(self::DAY)['methods'])->pluck('received', 'method');

        $this->assertSame($recap['cash_sales_total'], $received['cash']);
        $this->assertSame($recap['non_cash_sales_total'], $received->except('cash')->sum());
    }

    public function test_the_number_of_queries_does_not_grow_with_the_sales(): void
    {
        $this->rate('cash', 1);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(PaymentFeeCostLine::class)->amount($this->scope(self::DAY, self::DAY));
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        foreach (range(1, 3) as $i) {
            $this->sale('cash', 1000 * $i);
        }
        $few = $count();
        foreach (range(4, 40) as $i) {
            $this->sale('cash', 1000 * $i);
        }

        $this->assertSame($few, $count());
    }

    public function test_the_api_returns_the_same_lines_and_net_profit(): void
    {
        $this->rate('qris', 1);
        $this->sale('qris', 100000);
        $web = $this->page()['summary'];
        Sanctum::actingAs($this->user, ['profits-access']);

        $this->getJson(route('api.reports.profits', ['start_date' => self::DAY, 'end_date' => self::DAY]))
            ->assertOk()
            ->assertJsonPath('data.summary.cost_lines', $web['cost_lines'])
            ->assertJsonPath('data.summary.net_profit', $web['net_profit']);
    }

    public function test_pay_together_counts_once(): void
    {
        $this->rate('cash', 1, 1000);

        $this->payTwoTables(['method' => 'cash', 'cash_received' => 35000]);

        // One payment over two bills: one fixed fee.
        $this->assertSame([['method' => 'cash', 'payments' => 1, 'received' => 35000, 'fee' => 1350]], $this->detail(self::DAY)['methods']);
    }

    public function test_bill_split_sale_is_not_counted_twice(): void
    {
        $this->rate('cash', 1, 100);
        $this->allowBills();
        $this->acceptedOrder();
        $this->actingAs($this->cashier, 'web')
            ->post(route('dine.table-bill.split', $this->table), ['type' => BillSplit::TYPE_EQUAL, 'parts' => 2])
            ->assertSessionHasNoErrors();
        $split = BillSplit::sole();

        foreach ($split->parts as $part) {
            $this->post(route('dine.table-bill.pay-part', ['split' => $split->id, 'part' => $part->id]), [
                'tenders' => [['method' => 'cash', 'amount' => 12500, 'cash_received' => 12500]],
            ])->assertSessionHasNoErrors();
        }

        $this->assertSame('paid', Transaction::where('payment_method', Transaction::METHOD_BILL_SPLIT)->sole()->payment_status);
        $this->assertSame([['method' => 'cash', 'payments' => 2, 'received' => self::TOTAL, 'fee' => 450]], $this->detail(self::DAY)['methods']);
    }

    public function test_pending_ledger_transfer_counts_on_the_day_it_is_confirmed(): void
    {
        $this->rate('bank_transfer', 1);
        $account = BankAccount::create(['bank_name' => 'BCA', 'account_number' => '123', 'account_name' => 'Toko', 'is_active' => true, 'sort_order' => 0]);
        $this->payTwoTables(['method' => 'bank_transfer', 'bank_account_id' => $account->id]);
        $this->assertSame([], $this->detail(self::DAY)['methods']);
        $this->travelToDay(self::NEXT);
        $this->flushSession(); // a new day, a new login: a session older than 12 hours is ended (EnforceAbsoluteSessionLifetime)

        $this->actingAs($this->cashier, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('dine.table-bill.confirm-together', BillPayment::sole()))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertSame(350, $this->fee(self::NEXT));
    }

    public function test_ledger_money_belongs_to_the_outlet_of_the_shift_that_took_it(): void
    {
        $this->rate('cash', 1);
        $this->payTwoTables(['method' => 'cash', 'cash_received' => 35000]);
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $warehouse = Warehouse::create(['outlet_id' => $other->id, 'code' => 'WH-B', 'name' => 'WH-B', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);

        CashierShift::query()->update(['warehouse_id' => $warehouse->id]);

        $this->assertSame([], $this->detail(self::DAY)['methods']);
    }

    public function test_receivable_payments_count_by_their_method_in_whole_rupiah(): void
    {
        $this->rate('cash', 1);
        $this->rate('midtrans', 2);
        $this->creditPayment('Cash ', 50000.40);
        $this->creditPayment('midtrans', 100000);
        $this->creditPayment('giro', 10000);

        $detail = $this->detail(self::DAY);

        $this->assertSame([
            ['method' => 'cash', 'payments' => 1, 'received' => 50000, 'fee' => 500],
            ['method' => 'midtrans', 'payments' => 1, 'received' => 100000, 'fee' => 2000],
        ], $detail['methods']);
        $this->assertSame(['payments' => 1, 'received' => 10000], $detail['other']);
    }

    public function test_a_receivable_payment_counts_on_its_typed_day_and_a_future_day_waits(): void
    {
        $this->rate('cash', 1);
        $this->creditPayment('cash', 10000, '2026-05-09'); // typed today for yesterday
        $this->creditPayment('cash', 20000, self::NEXT);   // typed today for tomorrow

        $this->assertSame(100, $this->fee('2026-05-09'));
        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertSame(0, $this->fee(self::NEXT));
        $this->assertSame(100, $this->fee('2026-05-09', '2026-05-31'));
        $this->assertSame(100, $this->fee(null, null));

        $this->travelToDay(self::NEXT);
        $this->flushSession(); // a new day, a new login: a session older than 12 hours is ended (EnforceAbsoluteSessionLifetime)

        $this->assertSame(200, $this->fee(self::NEXT));
    }

    public function test_a_payment_of_nothing_pays_no_fixed_fee(): void
    {
        $this->rate('cash', 0, 1000);
        $this->sale('cash', 0);
        $this->creditPayment('cash', 0.40);

        $this->assertSame(0, $this->fee(self::DAY));
        $this->assertSame([], $this->detail(self::DAY)['methods']);
    }

    /** AC-30: one outlet, never a total across outlets; without one there is nothing to cost. */
    public function test_without_an_active_outlet_the_cost_lines_are_hidden(): void
    {
        $this->sale('cash', 100000);
        $this->user->outlets()->detach();

        $summary = $this->page()['summary'];

        $this->assertNotEmpty($summary['cost_lines']);
        foreach ($summary['cost_lines'] as $line) {
            $this->assertNull($line['amount'], $line['key']);
        }
        $this->assertNull($summary['net_profit']);
    }

    public function test_a_user_of_two_outlets_gets_the_active_outlets_fee_never_a_total(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $warehouse = Warehouse::create(['outlet_id' => $other->id, 'code' => 'WH-B', 'name' => 'WH-B', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
        $this->user->outlets()->attach($other->id, ['is_default' => false]);
        $this->rate('cash', 1);
        PaymentFeeRate::create(['outlet_id' => $other->id, 'method' => 'cash', 'rate_percent' => 5, 'fixed_amount' => 0, 'effective_from' => '2026-01-01']);
        $this->sale('cash', 100000);
        $this->sale('cash', 100000, 'paid', $warehouse);
        $this->creditPayment('cash', 20000, self::DAY, $warehouse);

        $this->assertSame(1000, $this->fee(self::DAY));
    }

    public function test_the_ledger_and_receivable_reads_are_indexed(): void
    {
        $this->assertContains('bill_payments_status_paid_at_index', array_column(Schema::getIndexes('bill_payments'), 'name'));
        $this->assertContains('receivable_payments_paid_at_index', array_column(Schema::getIndexes('receivable_payments'), 'name'));
    }

    private function allowBills(): void
    {
        foreach (['dine-orders-process', 'transactions-confirm-payment'] as $name) {
            $this->cashier->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }
    }

    /**
     * Rp 25.000 on Meja 7 and Rp 10.000 on Meja 8 in one payment, through the cashier's screen.
     *
     * @param  array<string, int|string>  $tender
     */
    private function payTwoTables(array $tender): void
    {
        $this->allowBills();
        $this->acceptedOrder();
        $second = DiningTable::create(['name' => 'Meja 8', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
        $order = DineOrder::create([
            'dine_table_id' => $second->id, 'cashier_id' => $this->cashier->id, 'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(), 'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 10000, 'item_count' => 1,
        ]);
        $order->items()->create(['product_id' => $this->flagged->id, 'qty' => 1, 'price' => 10000]);
        app(DineOrderService::class)->accept($order);

        $this->actingAs($this->cashier, 'web')->post(route('dine.table-bill.pay-together', $this->table), [
            'with' => [$second->id], 'expected_total' => 35000, 'tenders' => [$tender + ['amount' => 35000]],
        ])->assertSessionHasNoErrors();
    }

    /** A credit sale and one payment on its receivable, dated as typed. */
    private function creditPayment(string $method, float $amount, string $day = self::DAY, ?Warehouse $warehouse = null): void
    {
        $sale = $this->sale('pay_later', 200000, 'unpaid', $warehouse);
        Receivable::create(['transaction_id' => $sale->id, 'invoice' => $sale->invoice, 'total' => 200000])
            ->payments()->create(['paid_at' => $day, 'amount' => $amount, 'method' => $method]);
    }

    /** Noon keeps the day clear of any midnight edge. */
    private function travelToDay(string $day): void
    {
        Carbon::setTestNow("{$day} 12:00:00");
    }

    private function rate(string $method, float $percent, int $fixed = 0, string $from = '2026-01-01'): void
    {
        PaymentFeeRate::create([
            'outlet_id' => $this->outlet->id, 'method' => $method, 'rate_percent' => $percent, 'fixed_amount' => $fixed,
            'effective_from' => $from,
        ]);
    }

    /** A sale made now. A paid one is stamped `paid_at` by the model, as in the app. */
    private function sale(string $method, int $total, string $status = 'paid', ?Warehouse $warehouse = null, ?CashierShift $shift = null): Transaction
    {
        return Transaction::create([
            'cashier_id' => $this->cashier->id, 'cashier_shift_id' => $shift?->id, 'warehouse_id' => ($warehouse ?? $this->warehouse)->id,
            'invoice' => 'TRX-FEE-'.uniqid(), 'cash' => 0, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'grand_total' => $total,
            'payment_method' => $method, 'payment_status' => $status,
        ]);
    }

    /** A tender taken at checkout has no `paid_at` of its own. */
    private function tender(Transaction $sale, string $method, int $amount, string $status = 'paid', ?string $paidAt = null): void
    {
        $sale->tenders()->create(['method' => $method, 'amount' => $amount, 'payment_status' => $status, 'paid_at' => $paidAt]);
    }

    private function scope(?string $start, ?string $end): ProfitCostScope
    {
        return new ProfitCostScope([$this->outlet->id], $start, $end, true, collect());
    }

    /** The report as the page receives it, for one day unless the query says otherwise. */
    private function page(array $query = []): array
    {
        $query += ['start_date' => self::DAY, 'end_date' => self::DAY];
        $props = [];
        $this->actingAs($this->user, 'web')
            ->get(route('reports.profits.index', $query))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    /** The payment-fee line of a period; one date means that day only, an explicit null leaves that end open. */
    private function line(?string ...$period): array
    {
        $end = array_key_exists(1, $period) ? $period[1] : $period[0];

        return $this->feeLine($this->page(['start_date' => $period[0], 'end_date' => $end])['summary']);
    }

    /** By key, so the order of the providers does not matter. */
    private function feeLine(array $summary): array
    {
        return collect($summary['cost_lines'])->firstWhere('key', 'payment_fee');
    }

    private function fee(?string ...$period): int
    {
        return $this->line(...$period)['amount'];
    }

    private function detail(?string ...$period): array
    {
        return $this->line(...$period)['detail'];
    }
}
