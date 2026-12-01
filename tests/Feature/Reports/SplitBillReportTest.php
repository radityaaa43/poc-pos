<?php

namespace Tests\Feature\Reports;

use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// REQ-009 success metric "Split bill" (#557): the split share of the paid table bills, per outlet and month.
class SplitBillReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Outlet $outletA;

    private Outlet $outletB;

    private Warehouse $warehouseA;

    private Warehouse $warehouseB;

    private DiningTable $table;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->outletA = Outlet::create(['code' => 'OA', 'name' => 'Outlet A', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->outletB = Outlet::create(['code' => 'OB', 'name' => 'Outlet B', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->warehouseA = Warehouse::create(['code' => 'WA', 'name' => 'Gudang A', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0, 'outlet_id' => $this->outletA->id]);
        $this->warehouseB = Warehouse::create(['code' => 'WB', 'name' => 'Gudang B', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0, 'outlet_id' => $this->outletB->id]);
        $this->table = DiningTable::create(['name' => 'Meja 1', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
        $this->owner = User::factory()->create();
        $this->owner->markEmailAsVerified();
        $this->owner->givePermissionTo('reports-access');
        $this->owner->outlets()->attach([$this->outletA->id => ['is_default' => true], $this->outletB->id => ['is_default' => false]]);
    }

    // BR-1: a paid table bill paid in full without a split is in the denominator, not the numerator.
    public function test_baseline_is_zero_when_no_bill_was_split(): void
    {
        $this->paidBill('2026-03-10 10:00:00', $this->warehouseA);

        $this->assertSame([
            'month' => '2026-03', 'paid_bills' => 1, 'split_bills' => 0,
            'split_equal' => 0, 'split_item' => 0, 'split_percent' => 0,
        ], $this->summary('2026-03'));
    }

    // BR-1: one of two bills split gives 50.0%.
    public function test_a_split_bill_counts_in_the_share(): void
    {
        $paid = $this->paidBill('2026-03-10 10:00:00', $this->warehouseA);
        $this->paidBill('2026-03-11 10:00:00', $this->warehouseA);
        $this->splitOf($paid, BillSplitPart::STATUS_PAID);

        $summary = $this->summary('2026-03');
        $this->assertSame([2, 1, 1, 0, 50], [
            $summary['paid_bills'], $summary['split_bills'], $summary['split_equal'],
            $summary['split_item'], $summary['split_percent'],
        ]);
    }

    // §8: a month with no table bill gives a null percent, never 0.
    public function test_month_with_no_table_bills_has_a_null_percent(): void
    {
        $summary = $this->summary('2026-03');
        $this->assertSame([0, 0, null], [$summary['paid_bills'], $summary['split_bills'], $summary['split_percent']]);
    }

    // BR-2: the month boundary is the app timezone.
    public function test_month_boundary_follows_the_app_timezone(): void
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->tender($this->bill($this->warehouseA, '2026-11-01 10:00:00'), '2026-11-30 23:59:59');
        $this->tender($this->bill($this->warehouseA, '2026-11-01 10:00:00'), '2026-12-01 00:00:00');

        $this->assertSame(1, $this->summary('2026-11')['paid_bills']);
        $this->assertSame(1, $this->summary('2026-12')['paid_bills']);
    }

    // BR-2: a bill created in November but paid in December counts in December only.
    public function test_a_bill_counts_in_the_month_it_was_fully_paid(): void
    {
        $bill = $this->bill($this->warehouseA, createdAt: '2026-11-28 10:00:00');
        $this->tender($bill, '2026-12-02 10:00:00');

        $this->assertSame(0, $this->summary('2026-11')['paid_bills']);
        $this->assertSame(1, $this->summary('2026-12')['paid_bills']);
    }

    // BR-2: two parts in two months count once, in the later month.
    public function test_split_bill_counts_once_in_the_month_of_its_last_part(): void
    {
        $bill = $this->bill($this->warehouseA, createdAt: '2026-11-27 10:00:00');
        $this->ledgerPayment($bill, '2026-11-28 10:00:00');
        $this->ledgerPayment($bill, '2026-12-03 10:00:00');
        $this->splitOf($bill, BillSplitPart::STATUS_PAID);

        $this->assertSame(0, $this->summary('2026-11')['paid_bills']);
        $summary = $this->summary('2026-12');
        $this->assertSame([1, 1, 100], [$summary['paid_bills'], $summary['split_bills'], $summary['split_percent']]);
    }

    // §8: one split holding two bills counts both bills.
    public function test_each_bill_of_a_split_counts_once(): void
    {
        $first = $this->paidBill('2026-03-10 10:00:00', $this->warehouseA);
        $second = $this->paidBill('2026-03-10 11:00:00', $this->warehouseA);
        $this->splitOf($first, BillSplitPart::STATUS_PAID, bills: [$first, $second]);

        $summary = $this->summary('2026-03');
        $this->assertSame([2, 2], [$summary['paid_bills'], $summary['split_bills']]);
    }

    // A1: #427 marks a cancelled split with a paid part `completed` and keeps that part paid; it still counts.
    public function test_a_split_marked_completed_by_a_cancel_still_counts(): void
    {
        $bill = $this->paidBill('2026-03-10 10:00:00', $this->warehouseA);
        $this->splitOf($bill, BillSplitPart::STATUS_PAID, status: BillSplit::STATUS_COMPLETED);

        $this->assertSame(1, $this->summary('2026-03')['split_bills']);
    }

    // #639: #428 lets a bill hold paid parts of both kinds; it counts once, as per item, so the breakdown adds up.
    public function test_a_bill_with_both_split_kinds_counts_once_as_per_item(): void
    {
        $bill = $this->paidBill('2026-03-10 10:00:00', $this->warehouseA);
        $this->splitOf($bill, BillSplitPart::STATUS_PAID);
        $this->splitOf($bill, BillSplitPart::STATUS_PAID, type: BillSplit::TYPE_ITEM);

        $summary = $this->summary('2026-03');
        $this->assertSame([1, 0, 1], [$summary['split_bills'], $summary['split_equal'], $summary['split_item']]);
        $this->assertSame($summary['split_bills'], $summary['split_equal'] + $summary['split_item']);
    }

    // A1: a split cancelled before any part was paid does not count.
    public function test_cancelled_split_without_a_paid_part_does_not_count(): void
    {
        $bill = $this->paidBill('2026-03-10 10:00:00', $this->warehouseA);
        $this->splitOf($bill, BillSplitPart::STATUS_CANCELLED, status: BillSplit::STATUS_CANCELLED);

        $this->assertSame([1, 0], [$this->summary('2026-03')['paid_bills'], $this->summary('2026-03')['split_bills']]);
    }

    // §8: an open split (a part unpaid) leaves the bill unpaid, so it is in neither number.
    public function test_open_split_bill_is_not_counted(): void
    {
        $bill = $this->bill($this->warehouseA, '2026-02-20 10:00:00');
        $this->splitOf($bill, BillSplitPart::STATUS_PAID, status: BillSplit::STATUS_OPEN);

        $this->assertSame([0, 0], [$this->summary('2026-03')['paid_bills'], $this->summary('2026-03')['split_bills']]);
    }

    // §8: pending or failed payments are not a paid moment.
    public function test_pending_payment_is_not_paid(): void
    {
        $bill = $this->bill($this->warehouseA, '2026-02-20 10:00:00');
        $bill->tenders()->create(['method' => 'cash', 'amount' => 10000, 'payment_status' => 'pending']);

        $this->assertSame(0, $this->summary('2026-03')['paid_bills']);
    }

    // §8: a gateway tender with paid_at in November and updated_at in December counts in November.
    public function test_paid_at_wins_over_updated_at(): void
    {
        $bill = $this->bill($this->warehouseA, '2026-11-01 10:00:00');
        $this->tender($bill, '2026-12-02 10:00:00', paidAt: '2026-11-28 10:00:00');

        $this->assertSame(1, $this->summary('2026-11')['paid_bills']);
        $this->assertSame(0, $this->summary('2026-12')['paid_bills']);
    }

    // §8: a direct sale without a dine order is not a table bill.
    public function test_only_bills_with_a_dine_order_count(): void
    {
        $sale = $this->bill($this->warehouseA, '2026-02-20 10:00:00', dine: false);
        $this->tender($sale, '2026-03-10 10:00:00');

        $this->assertSame(0, $this->summary('2026-03')['paid_bills']);
    }

    // §8: outlet scope never leaks another outlet's bills.
    public function test_other_outlet_is_never_counted(): void
    {
        $this->paidBill('2026-03-10 10:00:00', $this->warehouseA);
        $this->paidBill('2026-03-10 10:00:00', $this->warehouseB);

        $this->assertSame(1, $this->summary('2026-03')['paid_bills']);
        $this->assertSame(1, $this->summary('2026-03', outlet: $this->outletB)['paid_bills']);
    }

    // §8: an outlet the user may not see is refused with a validation error.
    public function test_outlet_the_user_cannot_access_is_refused(): void
    {
        $other = Outlet::create(['code' => 'OC', 'name' => 'Outlet C', 'is_active' => true, 'is_sales_enabled' => true]);

        $this->actingAs($this->owner)
            ->get(route('reports.split-bill.index', ['outlet_id' => $other->id]))
            ->assertSessionHasErrors('outlet_id');
    }

    // §8: a bad month is a validation error.
    public function test_bad_month_is_refused(): void
    {
        $this->actingAs($this->owner)->get(route('reports.split-bill.index', ['month' => '2026-13']))->assertSessionHasErrors('month');
        $this->actingAs($this->owner)->get(route('reports.split-bill.index', ['month' => 'abc']))->assertSessionHasErrors('month');
    }

    // §8: the page needs reports-access.
    public function test_page_needs_reports_access(): void
    {
        $this->owner->revokePermissionTo('reports-access');

        $this->actingAs($this->owner)->get(route('reports.split-bill.index'))->assertForbidden();
    }

    // §8: the props hold five counts, the month and the outlets, never a guest, table or cashier name.
    public function test_summary_has_only_the_counts(): void
    {
        $this->paidBill('2026-03-10 10:00:00', $this->warehouseA);

        $this->actingAs($this->owner)->get(route('reports.split-bill.index', ['outlet_id' => $this->outletA->id, 'month' => '2026-03']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Reports/SplitBill')
                ->has('summary', fn (Assert $summary) => $summary
                    ->where('month', '2026-03')
                    ->hasAll(['paid_bills', 'split_bills', 'split_equal', 'split_item', 'split_percent']))
                ->has('outlets', 2)
                ->where('outlets.0', fn ($outlet) => array_keys($outlet->toArray()) === ['id', 'code', 'name']));
    }

    // BR-2: with money in both the tender and the ledger, the bill counts at the later moment.
    public function test_paid_moment_takes_the_later_of_tender_and_ledger(): void
    {
        $november = $this->bill($this->warehouseA, '2026-11-01 10:00:00');
        $this->tender($november, '2026-11-20 10:00:00');
        $this->ledgerPayment($november, '2026-12-05 10:00:00');
        $december = $this->bill($this->warehouseA, '2026-11-01 10:00:00');
        $this->ledgerPayment($december, '2026-11-15 10:00:00');
        $this->tender($december, '2026-12-06 10:00:00');

        $this->assertSame(0, $this->summary('2026-11')['paid_bills']);
        $this->assertSame(2, $this->summary('2026-12')['paid_bills']);
    }

    // BR-2: a paid sale with money in neither place has no paid moment and is not counted.
    public function test_a_bill_with_no_payment_moment_is_not_counted(): void
    {
        $this->bill($this->warehouseA, '2026-02-20 10:00:00');

        $this->assertSame(0, $this->summary('2026-03')['paid_bills']);
    }

    // BR-2: several tenders and allocations still make one bill, at its latest moment.
    public function test_several_tenders_and_allocations_count_the_bill_once(): void
    {
        $bill = $this->bill($this->warehouseA, '2026-11-01 10:00:00');
        $this->tender($bill, '2026-11-10 10:00:00');
        $this->tender($bill, '2026-11-20 10:00:00');
        $this->ledgerPayment($bill, '2026-11-15 10:00:00');
        $this->ledgerPayment($bill, '2026-12-02 10:00:00');

        $this->assertSame(1, $this->summary('2026-12')['paid_bills']);
        $this->assertSame(0, $this->summary('2026-11')['paid_bills']);
    }

    // §8: a bill later fully returned is still a paid table bill (default, plan §16 Q3).
    public function test_a_returned_bill_still_counts(): void
    {
        $bill = $this->paidBill('2026-03-10 10:00:00', $this->warehouseA);
        SalesReturn::create([
            'code' => 'RET-SB-'.uniqid(), 'transaction_id' => $bill->id, 'warehouse_id' => $bill->warehouse_id,
            'cashier_id' => $this->owner->id, 'status' => 'completed', 'return_type' => 'refund_cash', 'total_return_amount' => 20000,
        ]);

        $this->assertSame(1, $this->summary('2026-03')['paid_bills']);
    }

    private function summary(string $month, ?Outlet $outlet = null): array
    {
        $outlet ??= $this->outletA;
        $summary = [];
        $this->actingAs($this->owner)
            ->get(route('reports.split-bill.index', ['outlet_id' => $outlet->id, 'month' => $month]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$summary) {
                $summary = $page->toArray()['props']['summary'];
            });

        return $summary;
    }

    private function bill(Warehouse $warehouse, ?string $createdAt = null, bool $dine = true): Transaction
    {
        $n = ++$this->seq;
        $bill = Transaction::create([
            'invoice' => 'SB-'.$n.'-'.uniqid(),
            'cashier_id' => $this->owner->id,
            'warehouse_id' => $warehouse->id,
            'cash' => 0, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'service_charge' => 0,
            'tax_total' => 0, 'grand_total' => 20000, 'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        if ($createdAt !== null) {
            $bill->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
        }
        if ($dine) {
            DineOrder::create([
                'transaction_id' => $bill->id, 'dine_table_id' => $this->table->id, 'cashier_id' => $this->owner->id,
                'status' => DineOrder::STATUS_COMPLETED, 'submitted_at' => now(), 'payment_option' => DineOrder::PAY_AT_COUNTER,
                'subtotal' => 20000, 'item_count' => 1, 'source' => 'qr',
            ]);
        }

        return $bill;
    }

    private function paidBill(string $moment, Warehouse $warehouse): Transaction
    {
        // The service bounds its scan by created_at < month end: a bill must exist before it is paid.
        $bill = $this->bill($warehouse, Carbon::parse($moment)->subDays(10)->toDateTimeString());
        $this->tender($bill, $moment);

        return $bill;
    }

    private function tender(Transaction $bill, string $moment, ?string $paidAt = null): void
    {
        $tender = $bill->tenders()->create(['method' => 'cash', 'amount' => 20000, 'payment_status' => 'paid', 'paid_at' => $paidAt]);
        $tender->forceFill(['created_at' => $moment, 'updated_at' => $moment])->save();
    }

    private function ledgerPayment(Transaction $bill, string $moment): void
    {
        $payment = BillPayment::create([
            'outlet_id' => null, 'cashier_shift_id' => $bill->cashier_shift_id ?? $this->shiftFor($bill),
            'cashier_id' => $this->owner->id, 'amount' => 10000, 'method' => 'cash', 'status' => BillPayment::STATUS_PAID,
            'paid_at' => $moment,
        ]);
        $payment->forceFill(['created_at' => $moment, 'updated_at' => $moment])->save();
        $payment->allocations()->create(['transaction_id' => $bill->id, 'amount' => 10000]);
    }

    private function shiftFor(Transaction $bill): int
    {
        return CashierShift::firstOrCreate(
            ['user_id' => $this->owner->id, 'warehouse_id' => $bill->warehouse_id, 'status' => 'open'],
            ['opened_at' => now(), 'opening_cash' => 0, 'opened_by' => $this->owner->id],
        )->id;
    }

    /** @param  list<Transaction>  $bills */
    private function splitOf(Transaction $bill, string $partStatus, string $status = BillSplit::STATUS_COMPLETED, array $bills = [], string $type = BillSplit::TYPE_EQUAL): BillSplit
    {
        $split = BillSplit::create([
            'outlet_id' => $this->outletA->id, 'dine_table_id' => $this->table->id, 'type' => $type,
            'parts_count' => 2, 'status' => $status, 'created_by' => $this->owner->id,
        ]);
        foreach ($bills === [] ? [$bill] : $bills as $member) {
            $split->billSplitTransactions()->create(['transaction_id' => $member->id]);
        }
        $split->parts()->create(['position' => 1, 'amount' => 10000, 'status' => $partStatus]);

        return $split;
    }
}
