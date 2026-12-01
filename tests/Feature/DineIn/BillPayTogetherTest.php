<?php

namespace Tests\Feature\DineIn;

use App\Models\BillPayment;
use App\Models\BillPaymentAllocation;
use App\Models\BillSplit;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillPaymentService;
use App\Services\BillSplitService;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/** #430 (REQ-009 AC-14): pay several tables' bills in one payment, or split the union. */
class BillPayTogetherTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['dine-orders-access', 'dine-orders-process']);
    }

    private function secondTable(string $name = 'Meja 8'): DiningTable
    {
        return DiningTable::create(['name' => $name, 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
    }

    private function billOn(DiningTable $table, int $amount = 10000): DineOrder
    {
        $order = DineOrder::create([
            'dine_table_id' => $table->id,
            'cashier_id' => $this->cashier->id,
            'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER,
            'subtotal' => $amount,
            'item_count' => 1,
        ]);
        $order->items()->create(['product_id' => $this->flagged->id, 'qty' => 1, 'price' => $amount]);
        app(DineOrderService::class)->accept($order);

        return $order->fresh();
    }

    /** @return array{0: DineOrder, 1: DineOrder} the fixture bill on table 7 and a 10000 bill on Meja 8 */
    private function twoTables(): array
    {
        $first = $this->acceptedOrder();
        $second = $this->billOn($this->secondTable());

        return [$first, $second];
    }

    private function cash(int $amount): array
    {
        return [['method' => 'cash', 'amount' => $amount, 'cash_received' => $amount]];
    }

    private function payTogether(DiningTable $anchor, array $with, int $expected, array $tenders, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->cashier)->post(route('dine.table-bill.pay-together', $anchor), [
            'with' => array_map(fn (DiningTable $table) => $table->id, $with),
            'expected_total' => $expected,
            'tenders' => $tenders,
        ]);
    }

    public function test_pay_together_takes_one_payment_for_two_tables(): void
    {
        $first = $this->acceptedOrder();
        $secondTable = $this->secondTable();
        $second = $this->billOn($secondTable);

        $this->payTogether($this->table, [$secondTable], 35000, $this->cash(35000))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, BillPayment::count());
        $payment = BillPayment::sole();
        $this->assertSame(35000, $payment->amount);
        $this->assertSame(2, BillPaymentAllocation::where('bill_payment_id', $payment->id)->count());

        foreach ([$first, $second] as $order) {
            $bill = $this->bill($order);
            $this->assertSame('paid', $bill->fresh()->payment_status);
            $this->assertSame(Transaction::METHOD_BILL_SPLIT, $bill->fresh()->payment_method);
        }

        // Order records stay per table.
        $this->assertSame($this->table->id, $first->fresh()->dine_table_id);
        $this->assertSame($secondTable->id, $second->fresh()->dine_table_id);
    }

    public function test_a_second_payment_for_the_same_bill_is_refused(): void
    {
        [$first, $second] = $this->twoTables();
        $secondTable = $second->table;

        $this->payTogether($this->table, [$secondTable], 35000, $this->cash(35000))->assertSessionHasNoErrors();
        $allocations = BillPaymentAllocation::count();

        $this->payTogether($this->table, [$secondTable], 35000, $this->cash(35000))->assertSessionHasErrors();
        $this->assertSame($allocations, BillPaymentAllocation::count());

        // The existing single-bill path refuses a paid bill too.
        $this->actingAs($this->cashier)
            ->post(route('dine-orders.pay', $first), ['tenders' => $this->cash(25000)])
            ->assertSessionHasErrors('order');
    }

    public function test_pay_together_is_refused_when_the_total_changed(): void
    {
        [$first, $second] = $this->twoTables();

        $this->payTogether($this->table, [$second->table], 30000, $this->cash(30000))
            ->assertSessionHasErrors('expected_total');

        $this->assertSame(0, BillPayment::count());
    }

    public function test_pay_together_needs_two_tables_with_payable_bills(): void
    {
        $this->acceptedOrder();

        $this->payTogether($this->table, [], 25000, $this->cash(25000))->assertSessionHasErrors('bill');
        $this->assertSame(0, BillPayment::count());
    }

    public function test_pay_together_is_refused_while_a_guest_payment_waits(): void
    {
        [$first, $second] = $this->twoTables();
        $this->bill($second)->update(['payment_status' => 'pending', 'payment_attempt' => 1]);

        $this->payTogether($this->table, [$second->table], 35000, $this->cash(35000))
            ->assertSessionHasErrors('bill');

        $this->assertSame(0, BillPayment::count());
    }

    public function test_pay_together_is_refused_while_a_ledger_payment_waits(): void
    {
        [$first, $second] = $this->twoTables();
        $bill = $this->bill($second);

        $pending = BillPayment::create([
            'outlet_id' => null,
            'cashier_shift_id' => $bill->cashier_shift_id,
            'cashier_id' => $this->cashier->id,
            'amount' => 10000,
            'method' => 'bank_transfer',
            'status' => BillPayment::STATUS_PENDING,
        ]);
        $pending->allocations()->create(['transaction_id' => $bill->id, 'amount' => 10000]);

        $this->payTogether($this->table, [$second->table], 35000, $this->cash(35000))
            ->assertSessionHasErrors('bill');

        // Nothing new written: only the pending ledger payment remains.
        $this->assertSame([$pending->id], BillPayment::pluck('id')->all());
        $this->assertSame(0, BillPaymentAllocation::where('bill_payment_id', '!=', $pending->id)->count());
    }

    public function test_pay_together_is_refused_for_a_bill_in_an_open_split(): void
    {
        [$first, $second] = $this->twoTables();
        app(BillSplitService::class)->create($second->table, 2, $this->cashier);

        $this->payTogether($this->table, [$second->table], 35000, $this->cash(35000))
            ->assertSessionHasErrors('bill');
    }

    public function test_pay_together_takes_one_cash_tender_only(): void
    {
        [$first, $second] = $this->twoTables();

        $this->payTogether($this->table, [$second->table], 35000, [
            ['method' => 'cash', 'amount' => 20000, 'cash_received' => 20000],
            ['method' => 'cash', 'amount' => 15000, 'cash_received' => 15000],
        ])->assertSessionHasErrors('tenders');

        $this->payTogether($this->table, [$second->table], 35000, [
            ['method' => 'qris', 'amount' => 35000],
        ])->assertSessionHasErrors('tenders');

        // Pay together is cash only until transfer arrives in #429: the transfer is refused and nothing is written.
        $this->payTogether($this->table, [$second->table], 35000, [
            ['method' => 'bank_transfer', 'amount' => 35000],
        ])->assertSessionHasErrors('tenders');

        $this->assertSame(0, BillPayment::count());
        $this->assertSame('unpaid', $this->bill($first)->fresh()->payment_status);
    }

    public function test_pay_together_charges_only_what_is_owed(): void
    {
        [$first, $second] = $this->twoTables();

        // Pay one part of the first table's 25000 bill, then cancel: 12500 is already paid.
        $split = app(BillSplitService::class)->create($this->table, 2, $this->cashier);
        $part = $split->parts()->where('position', 1)->firstOrFail();
        app(BillPaymentService::class)->payPart($part, $this->cash(12500), $this->cashier);
        app(BillSplitService::class)->cancel($split, $this->cashier);

        $this->assertSame(12500, $this->bill($first)->fresh()->owedTotal());

        // 12500 owed on table 7 + 10000 on table 8.
        $this->payTogether($this->table, [$second->table], 22500, $this->cash(22500))
            ->assertSessionHasNoErrors();

        $this->assertSame('paid', $this->bill($first)->fresh()->payment_status);
        $this->assertSame(10000, (int) BillPaymentAllocation::where('transaction_id', $this->bill($second)->id)->sum('amount'));
    }

    public function test_pay_together_includes_add_on_bills(): void
    {
        $root = $this->acceptedOrder();
        $secondTable = $this->secondTable();
        $second = $this->billOn($secondTable);

        $addOn = DineOrder::create([
            'dine_table_id' => $this->table->id, 'cashier_id' => $this->cashier->id,
            'status' => DineOrder::STATUS_SUBMITTED, 'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 5000, 'item_count' => 1,
            'add_on_to_dine_order_id' => $root->id,
        ]);
        $addOn->items()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => 5000]);
        app(DineOrderService::class)->accept($addOn);

        $this->payTogether($this->table, [$secondTable], 40000, $this->cash(40000))
            ->assertSessionHasNoErrors();

        // The root, its add-on and the second table: three bills, one payment.
        $this->assertSame(3, BillPaymentAllocation::count());
    }

    public function test_pay_together_counts_in_the_shift_that_took_it(): void
    {
        [$first, $second] = $this->twoTables();
        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();

        $this->payTogether($this->table, [$second->table], 35000, $this->cash(35000))->assertSessionHasNoErrors();

        $this->assertSame($shift->id, BillPayment::sole()->cashier_shift_id);
        $this->assertSame(35000, app(CashierShiftService::class)->calculateSummary($shift->fresh())['cash_sales_total']);
    }

    // REQ-010 AC-08: one cash payment for several tables rounds at the till, and the drawer holds amount + rounding.
    public function test_a_cash_pay_together_rounds_at_a_100_unit_outlet(): void
    {
        $outlet = Outlet::create(['code' => 'RND', 'name' => 'Outlet Bulat', 'is_active' => true]);
        $this->warehouse->update(['outlet_id' => $outlet->id]);
        Setting::setForOutlet('cash_rounding_unit', '100', $outlet);
        $this->acceptedOrder();
        $second = $this->billOn($this->secondTable(), 10065); // 35.065 together, 35.100 due in cash

        $this->payTogether($this->table, [$second->table], 35065, [['method' => 'cash', 'amount' => 35065, 'cash_received' => 35100]])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('togetherReceipt', fn (string $receipt) => str_contains($receipt, __('pdf/labels.receipt.cash_rounding'))
                && str_contains($receipt, '35.100'));

        $payment = BillPayment::sole();
        $this->assertSame([35065, 35, 35100, 0], [(int) $payment->amount, (int) $payment->rounding, (int) $payment->cash_received, (int) $payment->change]);

        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();
        $summary = app(CashierShiftService::class)->calculateSummary($shift);
        $this->assertSame(35, $summary['cash_rounding_total']);
        $this->assertSame(100000 + 35100, $summary['expected_cash']);
    }

    public function test_pay_together_is_scoped_to_the_shift_outlet_and_permission(): void
    {
        [$first, $second] = $this->twoTables();

        $noPermission = User::factory()->create();
        $this->payTogether($this->table, [$second->table], 35000, $this->cash(35000), $noPermission)
            ->assertForbidden();

        // A cashier with no open shift is refused by the service.
        $noShift = User::factory()->create();
        $noShift->givePermissionTo('dine-orders-process');
        $this->expectException(ValidationException::class);
        app(BillPaymentService::class)->payBills(collect([$this->table, $second->table]), 35000, $this->cash(35000), $noShift);
    }

    /** #638 A2: only() and keyBy() must hold when an order's id never equals its sale's id. */
    public function test_pay_together_when_order_ids_and_sale_ids_differ(): void
    {
        foreach (range(1, 3) as $n) {
            Transaction::create([
                'cashier_id' => $this->cashier->id, 'invoice' => "TRX-OTHER-{$n}", 'cash' => 0, 'change' => 0,
                'discount' => 0, 'grand_total' => 1000, 'payment_method' => 'cash', 'payment_status' => 'paid',
            ]);
        }
        [$first, $second] = $this->twoTables();
        $this->assertNotSame($first->id, $first->transaction_id);

        $this->payTogether($this->table, [$second->table], 35000, $this->cash(35000))->assertSessionHasNoErrors();

        foreach ([$first, $second] as $order) {
            $this->assertSame('paid', $this->bill($order)->payment_status);
        }
    }

    public function test_pay_together_locks_shift_then_orders_then_bills_in_id_order(): void
    {
        [, $second] = $this->twoTables();

        $seen = [];
        DB::listen(function ($query) use (&$seen) {
            // Any select that touches one of the three tables counts, whatever the column list looks like.
            if (DB::transactionLevel() > 1 && preg_match('/from ["`]?(cashier_shifts|dine_orders|transactions)["`]?/i', $query->sql, $match)) {
                if (end($seen) !== $match[1]) {
                    $seen[] = $match[1];
                }
            }
        });

        $this->payTogether($this->table, [$second->table], 35000, $this->cash(35000))->assertSessionHasNoErrors();

        $first = array_values(array_unique($seen));
        $shift = array_search('cashier_shifts', $first, true);
        $orders = array_search('dine_orders', $first, true);
        $bills = array_search('transactions', $first, true);

        $this->assertNotFalse($shift, 'the shift row is read inside the transaction');
        $this->assertNotFalse($orders, 'the orders are read inside the transaction');
        $this->assertNotFalse($bills, 'the bills are read inside the transaction');
        $this->assertLessThan($orders, $shift, 'the shift comes before the orders');
        $this->assertLessThan($bills, $orders, 'the orders come before the bills');
    }

    public function test_split_over_two_tables_allocates_across_both(): void
    {
        [$first, $second] = $this->twoTables();
        $tables = collect([$this->table, $second->table]);

        $split = app(BillSplitService::class)->createForTables($tables, 2, $this->cashier);

        $this->assertSame(2, $split->billSplitTransactions()->count());
        $this->assertSame(35000, (int) $split->parts()->sum('amount'));
        $this->assertSame(BillSplit::STATUS_OPEN, $split->status);
    }
}
