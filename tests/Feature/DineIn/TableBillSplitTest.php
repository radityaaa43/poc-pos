<?php

namespace Tests\Feature\DineIn;

use App\Exceptions\ShiftCloseBlockedException;
use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\CashierShift;
use App\Models\DineArea;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillPaymentService;
use App\Services\BillSplitService;
use App\Services\CashierShiftService;
use App\Services\DineOrderOnlinePaymentService;
use App\Services\DineOrderService;
use App\Services\ShiftCloseBlockerService;
use App\Services\ThermalPrintService;
use App\Services\TransactionSettlementService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/** #427 slice 1 (REQ-009 AC-06, AC-08, AC-12): list a table's unpaid bills and split them equally. */
class TableBillSplitTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo([
            'dine-orders-process', 'dine-orders-access', 'transactions-access',
            'sales-returns-access', 'sales-returns-create', 'sales-returns-complete',
        ]);
    }

    /** A bill of the given amount, accepted on the cashier's shift; source defaults to the guest QR. */
    private function acceptedBill(int $amount = self::TOTAL, string $source = 'qr', ?DiningTable $table = null): DineOrder
    {
        if (! CashierShift::open()->where('user_id', $this->cashier->id)->exists()) {
            app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        }

        $order = DineOrder::create([
            'dine_table_id' => ($table ?? $this->table)->id,
            'cashier_id' => $this->cashier->id,
            'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER,
            'subtotal' => $amount,
            'item_count' => 1,
            'source' => $source,
        ]);
        $order->items()->create(['product_id' => $this->flagged->id, 'qty' => 1, 'price' => $amount]);
        app(DineOrderService::class)->accept($order);

        return $order->fresh();
    }

    private function splitTable(int $parts = 2, ?DiningTable $table = null): TestResponse
    {
        return $this->actingAs($this->cashier)->post(route('dine.table-bill.split', $table ?? $this->table), [
            'type' => BillSplit::TYPE_EQUAL,
            'parts' => $parts,
        ]);
    }

    private function createSplit(int $parts = 2): BillSplit
    {
        $this->splitTable($parts)->assertSessionHasNoErrors();

        return BillSplit::latest('id')->firstOrFail();
    }

    private function partAt(BillSplit $split, int $position): BillSplitPart
    {
        return $split->parts()->where('position', $position)->firstOrFail();
    }

    /** @param  array<int, array<string, mixed>>  $tenders */
    private function cash(int $amount): array
    {
        return [['method' => 'cash', 'amount' => $amount, 'cash_received' => $amount]];
    }

    /** @param  array<int, array<string, mixed>>  $tenders */
    private function payPart(BillSplit $split, BillSplitPart $part, array $tenders, ?User $cashier = null): TestResponse
    {
        return $this->actingAs($cashier ?? $this->cashier)->post(route('dine.table-bill.pay-part', [
            'split' => $split->id,
            'part' => $part->id,
        ]), ['tenders' => $tenders]);
    }

    private function cancelSplit(BillSplit $split, ?User $cashier = null): TestResponse
    {
        return $this->actingAs($cashier ?? $this->cashier)->delete(route('dine.table-bill.cancel', $split));
    }

    private function secondCashier(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo('dine-orders-process');
        app(CashierShiftService::class)->openShift($user, $user, 100000, null, $this->warehouse->id);

        return $user;
    }

    /** The tables a run locked inside its own transaction, in first-touch order. */
    private function lockedTablesDuring(callable $run): array
    {
        $tables = [];
        DB::listen(function ($query) use (&$tables) {
            if (DB::transactionLevel() > 1 && preg_match('/^select (\*|"id"|`id`) from ["`]?(cashier_shifts|transactions|bill_splits|bill_split_parts)["`]?/i', $query->sql, $match)) {
                $tables[] = $match[2];
            }
        });

        $run();

        $ordered = [];
        foreach ($tables as $table) {
            if (end($ordered) !== $table) {
                $ordered[] = $table;
            }
        }

        return $ordered;
    }

    public function test_table_bill_lists_every_unpaid_bill(): void
    {
        $this->acceptedBill(10000, 'qr');
        $this->acceptedBill(20000, 'pos');
        $this->acceptedBill(30000, 'qr'); // an add-on QR order

        $this->actingAs($this->cashier)
            ->get(route('dine.table-bill.show', $this->table))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/TableBill')
                ->has('bills', 3)
                ->where('total', 60000)
                ->where('bills.1.source', 'pos'));
    }

    public function test_equal_split_puts_the_remainder_on_the_last_part(): void
    {
        $this->acceptedBill(100000);

        $this->splitTable(3)->assertRedirect(route('dine.table-bill.show', $this->table));

        $split = BillSplit::latest('id')->firstOrFail();

        $this->assertSame([33333, 33333, 33334], $split->parts()->orderBy('position')->pluck('amount')->all());
        $this->assertSame(100000, (int) $split->parts()->sum('amount'));
    }

    public function test_equal_split_sums_to_a_bill_with_a_service_charge_and_ppn(): void
    {
        $order = $this->acceptedBill(1500);
        $bill = $this->bill($order);
        // 10% service (150) and 11% PPN on top (round(1650 × 11%) = 182): grand_total = 1500 + 150 + 182 = 1832, not divisible by 3.
        $bill->update([
            'subtotal' => 1500, 'service_charge' => 150, 'tax_base' => 1650,
            'tax_total' => 182, 'tax_included' => 0, 'grand_total' => 1832,
        ]);

        $split = $this->createSplit(3);

        $parts = $split->parts()->orderBy('position')->pluck('amount')->all();
        $this->assertSame([610, 610, 612], $parts);
        $this->assertSame(1832, array_sum($parts));
        $this->assertSame((int) $bill->fresh()->grand_total, array_sum($parts));
    }

    public function test_split_preview_returns_the_equal_parts_without_writing(): void
    {
        $this->acceptedBill(100000);

        $this->actingAs($this->cashier)
            ->getJson(route('dine.table-bill.preview', $this->table).'?parts=3')
            ->assertOk()
            ->assertJson(['total' => 100000, 'parts' => [33333, 33333, 33334]]);

        $this->assertSame(0, BillSplit::count());
    }

    public function test_split_is_refused_while_a_guest_payment_waits(): void
    {
        $this->useGateway('midtrans');
        $order = $this->acceptedBill(self::TOTAL);

        $this->guestPays($order)->assertOk();
        $this->assertSame('pending', $this->bill($order)->payment_status);

        $this->splitTable(3)->assertSessionHasErrors(['bill' => 'Tamu sedang membayar online. Tunggu pembayarannya atau ambil alih pembayaran.']);
        $this->assertSame(0, BillSplit::count());
    }

    public function test_split_is_refused_while_a_cashier_charge_is_pending(): void
    {
        $this->useGateway('midtrans');
        $order = $this->acceptedOrder();
        $this->cashierPays($order, 'qris');
        $this->assertSame('pending', $this->bill($order)->payment_status);

        $this->splitTable(2)->assertSessionHasErrors(['bill' => 'Tagihan ini sedang menunggu pembayaran — selesaikan pembayaran itu dulu']);
        $this->assertSame(0, BillSplit::count());
    }

    public function test_a_bill_is_in_at_most_one_open_split(): void
    {
        $this->acceptedBill(self::TOTAL);

        $this->splitTable(2)->assertRedirect();

        // A second cashier, on her own shift, is refused by the bills' state, not by the first cashier's session.
        $this->actingAs($this->secondCashier())
            ->post(route('dine.table-bill.split', $this->table), ['type' => BillSplit::TYPE_EQUAL, 'parts' => 2])
            ->assertSessionHasErrors(['bill' => 'Tagihan ini sudah di-split. Batalkan split yang terbuka dulu.']);

        $this->assertSame(1, BillSplit::count());
    }

    public function test_split_refuses_across_bills_guest_payment_beats_already_split(): void
    {
        // Bill 1 is already split; bill 2 has a guest payment waiting. The guest's message must win over "already split".
        $this->acceptedBill(25000);
        $this->createSplit(2);

        $this->useGateway('midtrans');
        $waiting = $this->acceptedBill(25000);
        $this->guestPays($waiting)->assertOk();

        $this->splitTable(2)->assertSessionHasErrors(['bill' => 'Tamu sedang membayar online. Tunggu pembayarannya atau ambil alih pembayaran.']);
        $this->assertSame(1, BillSplit::count());
    }

    public function test_split_is_refused_when_the_table_belongs_to_another_outlet(): void
    {
        $outlet = Outlet::create(['code' => 'CABANG2', 'name' => 'Cabang Lain', 'is_active' => true]);
        $area = DineArea::create(['outlet_id' => $outlet->id, 'name' => 'Lantai 2', 'is_active' => true]);
        $table = DiningTable::create(['dine_area_id' => $area->id, 'name' => 'Meja 9', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);

        $this->acceptedBill(25000, 'qr', $table);

        $this->splitTable(2, $table)->assertSessionHasErrors(['table' => 'Meja ini bukan milik outlet shift kasir.']);
        $this->assertSame(0, BillSplit::count());
    }

    public function test_a_split_needs_at_least_one_rupiah_per_part(): void
    {
        $this->acceptedBill(1);

        $this->splitTable(2)->assertSessionHasErrors(['parts' => 'Jumlah bagian melebihi total tagihan.']);
        $this->assertSame(0, BillSplit::count());
    }

    public function test_cancel_locks_in_the_same_order_as_pay_part(): void
    {
        $this->acceptedBill(25000);
        $split = $this->createSplit(2);

        $order = $this->lockedTablesDuring(fn () => $this->cancelSplit($split)->assertRedirect());

        $this->assertSame(['cashier_shifts', 'transactions', 'bill_splits', 'bill_split_parts'], $order);
    }

    public function test_fully_returned_bill_is_left_out(): void
    {
        $returned = $this->acceptedBill(10000);
        $this->returnFromBill($this->bill($returned), $this->flagged, 1);
        $this->assertSame(0, $this->bill($returned)->fresh()->owedTotal());

        $kept = $this->acceptedBill(20000);

        $this->splitTable(2)->assertRedirect();

        $split = BillSplit::latest('id')->firstOrFail();
        $this->assertSame([$kept->transaction_id], $split->billSplitTransactions()->pluck('transaction_id')->all());
    }

    public function test_cancel_with_no_paid_part_cancels_the_split(): void
    {
        $this->acceptedBill(self::TOTAL);
        $this->splitTable(2)->assertRedirect();

        $split = BillSplit::latest('id')->firstOrFail();
        $this->cancelSplit($split)->assertRedirect();

        $this->assertSame(BillSplit::STATUS_CANCELLED, $split->fresh()->status);
        $this->assertSame(0, $split->parts()->where('status', '!=', 'cancelled')->count());
    }

    public function test_owed_total_charges_only_what_is_left_after_a_paid_allocation(): void
    {
        $order = $this->acceptedOrder();
        $bill = $this->bill($order);

        $payment = BillPayment::create([
            'outlet_id' => null,
            'cashier_shift_id' => $bill->cashier_shift_id,
            'cashier_id' => $this->cashier->id,
            'amount' => 10000,
            'method' => 'cash',
            'status' => BillPayment::STATUS_PAID,
            'paid_at' => now(),
        ]);
        $payment->allocations()->create(['transaction_id' => $bill->id, 'amount' => 10000]);

        $this->assertSame(15000, $bill->fresh()->owedTotal());

        $pay = fn (int $amount) => $this->actingAs($this->cashier)->post(route('dine-orders.pay', $order), [
            'tenders' => [['method' => 'cash', 'amount' => $amount, 'cash_received' => $amount]],
        ]);

        $pay(25000)->assertSessionHasErrors('tenders');
        $this->assertSame('unpaid', $bill->fresh()->payment_status);

        $pay(15000)->assertSessionHasNoErrors();
        $this->assertSame('paid', $bill->fresh()->payment_status);
    }

    public function test_guest_online_start_charges_only_what_is_left_after_a_paid_allocation(): void
    {
        $order = $this->acceptedOrder();
        $bill = $this->bill($order);

        $payment = BillPayment::create([
            'outlet_id' => null,
            'cashier_shift_id' => $bill->cashier_shift_id,
            'cashier_id' => $this->cashier->id,
            'amount' => 10000,
            'method' => 'cash',
            'status' => BillPayment::STATUS_PAID,
            'paid_at' => now(),
        ]);
        $payment->allocations()->create(['transaction_id' => $bill->id, 'amount' => 10000]);

        // start() charges owedTotal, not the bill's remaining total.
        $this->useGateway('midtrans');
        $state = app(DineOrderOnlinePaymentService::class)->start($order->fresh(), DineOrderOnlinePaymentService::METHOD_QRIS);

        $this->assertSame(15000, $state['amount']);
    }

    public function test_settle_is_refused_while_a_split_is_open(): void
    {
        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->first()
            ?? app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);

        // A POS pay-later bill (no dine order) found in an open split still refuses the whole-bill settle.
        $bill = Transaction::create([
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $shift->id,
            'invoice' => 'TRX-SETTLE-SPLIT',
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'shipping_cost' => 0,
            'grand_total' => 25000,
            'payment_method' => 'pay_later',
            'payment_status' => 'unpaid',
            'is_pay_later' => true,
        ]);
        $split = BillSplit::create([
            'outlet_id' => null,
            'dine_table_id' => $this->table->id,
            'type' => BillSplit::TYPE_EQUAL,
            'parts_count' => 2,
            'status' => BillSplit::STATUS_OPEN,
            'created_by' => $this->cashier->id,
        ]);
        $split->billSplitTransactions()->create(['transaction_id' => $bill->id]);

        try {
            app(TransactionSettlementService::class)->settle($bill->fresh(), $this->cashier, $this->cash(25000));
            $this->fail('The settle must be refused while the bill is in an open split.');
        } catch (ValidationException $exception) {
            $this->assertSame(['bill' => ['Tagihan ini sedang di-split — bayar per bagian atau batalkan split']], $exception->errors());
        }

        $this->assertSame('unpaid', $bill->fresh()->payment_status);
        $this->assertSame(0, BillPayment::count());
    }

    public function test_settle_charges_only_what_is_left_after_a_paid_allocation(): void
    {
        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->first()
            ?? app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);

        // A POS pay-later bill (no dine order) that already took 10,000 through the ledger.
        $bill = Transaction::create([
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $shift->id,
            'invoice' => 'TRX-SETTLE-OWED',
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'shipping_cost' => 0,
            'grand_total' => 25000,
            'payment_method' => 'pay_later',
            'payment_status' => 'unpaid',
            'is_pay_later' => true,
        ]);
        $ledger = BillPayment::create([
            'outlet_id' => null,
            'cashier_shift_id' => $shift->id,
            'cashier_id' => $this->cashier->id,
            'amount' => 10000,
            'method' => 'cash',
            'status' => BillPayment::STATUS_PAID,
            'paid_at' => now(),
        ]);
        $ledger->allocations()->create(['transaction_id' => $bill->id, 'amount' => 10000]);

        app(TransactionSettlementService::class)->settle($bill->fresh(), $this->cashier, $this->cash(15000));

        $this->assertSame('paid', $bill->fresh()->payment_status);
    }

    // REQ-010 (#427 T4b, #452 finding 3): a cash part at a 100-unit outlet rounds at the till, and the recap counts
    // that rounding once, from the ledger payment.
    public function test_a_cash_part_rounds_and_is_counted_once_in_the_recap(): void
    {
        $outlet = Outlet::create(['code' => 'RND', 'name' => 'Outlet Bulat', 'is_active' => true]);
        $this->warehouse->update(['outlet_id' => $outlet->id]);
        Setting::setForOutlet('cash_rounding_unit', '100', $outlet);

        $this->acceptedBill(25130);
        $split = $this->createSplit(2);
        $part = $this->partAt($split, 1); // 12.565

        // The tender carries the part's amount; the cashier handed over the rounded 12.600.
        $this->payPart($split, $part, [['method' => 'cash', 'amount' => 12565, 'cash_received' => 12600]])->assertSessionHasNoErrors();

        $payment = BillPayment::latest('id')->firstOrFail();
        $this->assertSame([12565, 35], [(int) $payment->amount, (int) $payment->rounding]);

        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();
        $summary = app(CashierShiftService::class)->calculateSummary($shift);
        $this->assertSame(35, $summary['cash_rounding_total']);
        $this->assertSame(12565 + 35, $summary['cash_sales_total'] + $summary['cash_rounding_total']);
        $this->assertSame(100000 + 12565 + 35, $summary['expected_cash']);
    }

    /** @return array<string, array{0: int, 1: int, 2: string, 3: string}> bill, cash due of part 1, cash due and rounding as printed */
    public static function roundedParts(): array
    {
        return [
            'rounded up' => [25130, 12600, '12.600', '+35'], // part 1 is 12.565
            'rounded down' => [25020, 12500, '12.500', '-10'], // part 1 is 12.510
        ];
    }

    // REQ-010 AC-08 (#649): a rounded cash part's receipt shows the cash due and Pembulatan.
    #[DataProvider('roundedParts')]
    public function test_a_rounded_cash_part_receipt_shows_the_cash_due_and_the_rounding(int $bill, int $due, string $printedDue, string $printedRounding): void
    {
        $outlet = Outlet::create(['code' => 'RND', 'name' => 'Outlet Bulat', 'is_active' => true]);
        $this->warehouse->update(['outlet_id' => $outlet->id]);
        Setting::setForOutlet('cash_rounding_unit', '100', $outlet);

        $this->acceptedBill($bill);
        $split = $this->createSplit(2);
        $part = $this->partAt($split, 1);

        $this->payPart($split, $part, [['method' => 'cash', 'amount' => $part->amount, 'cash_received' => $due]])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('partReceipt', fn (string $receipt) => preg_match('/'.preg_quote(__('pdf/labels.receipt.cash_due'), '/').' +'.preg_quote($printedDue, '/').'/', $receipt) === 1
                && preg_match('/'.preg_quote(__('pdf/labels.receipt.cash_rounding'), '/').' +'.preg_quote($printedRounding, '/').'/', $receipt) === 1);
    }

    public function test_paying_a_part_allocates_and_prints(): void
    {
        $order = $this->acceptedBill(25000);
        $split = $this->createSplit(2);
        $part = $this->partAt($split, 1);

        $this->payPart($split, $part, $this->cash(12500))
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            // No rounding at this outlet: the receipt shows neither the cash due nor Pembulatan (#649).
            ->assertSessionHas('partReceipt', fn (string $receipt) => str_contains($receipt, 'Bagian 1 dari 2')
                && ! str_contains($receipt, __('pdf/labels.receipt.cash_rounding'))
                && ! str_contains($receipt, __('pdf/labels.receipt.cash_due')));

        $payment = BillPayment::latest('id')->firstOrFail();
        $this->assertSame(['cash', BillPayment::STATUS_PAID, 12500], [$payment->method, $payment->status, $payment->amount]);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame($payment->cashier_shift_id, CashierShift::open()->value('id'));
        $this->assertSame(12500, (int) $payment->allocations()->sum('amount'));
        $this->assertSame([$this->bill($order)->id], $payment->allocations()->pluck('transaction_id')->all());

        $this->assertSame(BillSplitPart::STATUS_PAID, $part->fresh()->status);
        $this->assertSame($payment->id, $part->fresh()->bill_payment_id);
        $this->assertSame(BillSplit::STATUS_OPEN, $split->fresh()->status);

        $bill = $this->bill($order)->fresh();
        $this->assertSame(12500, $bill->owedTotal());
        $this->assertSame('unpaid', $bill->payment_status);

        // The part receipt prints the table, its position, and a portion (an equal split has no items).
        $paidPart = $part->fresh()->loadMissing('billSplit.dineTable');
        $receipt = app(ThermalPrintService::class)->generatePartReceiptText($paidPart, $payment->loadMissing(['cashier', 'outlet']));
        $this->assertStringContainsString('Meja: '.$this->table->name, $receipt);
        $this->assertStringContainsString('Bagian 1 dari 2', $receipt);
        $this->assertStringContainsString('Porsi', $receipt);
        $this->assertStringContainsString('12.500', $receipt);
    }

    public function test_a_part_that_spans_two_bills_allocates_exactly(): void
    {
        // 8,000 + 8,000 + 8,000; each half is 12,000, so part 1 spans bills 1 and 2, part 2 spans bills 2 and 3.
        $first = $this->acceptedBill(8000);
        $second = $this->acceptedBill(8000);
        $third = $this->acceptedBill(8000);
        $split = $this->createSplit(2);
        $this->assertSame(12000, (int) $this->partAt($split, 1)->amount);

        $this->payPart($split, $this->partAt($split, 1), $this->cash(12000))->assertSessionHasNoErrors();

        $payment = BillPayment::latest('id')->firstOrFail();
        $allocations = $payment->allocations()->orderBy('transaction_id')->pluck('amount', 'transaction_id')->all();

        // Each bill gets its own share, the allocations sum exactly to the part, and nothing is left over.
        $this->assertSame([
            $this->bill($first)->id => 8000,
            $this->bill($second)->id => 4000,
        ], $allocations);
        $this->assertSame(12000, array_sum($allocations));
        $this->assertSame('paid', $this->bill($first)->fresh()->payment_status);
        $this->assertSame(4000, $this->bill($second)->fresh()->owedTotal());
        $this->assertSame(8000, $this->bill($third)->fresh()->owedTotal());
    }

    public function test_a_part_paid_after_the_shift_closed_is_refused(): void
    {
        $order = $this->acceptedBill(25000);
        $split = $this->createSplit(2);
        $part = $this->partAt($split, 1);

        $this->closeShiftOf($this->bill($order));

        try {
            app(BillPaymentService::class)->payPart($part, $this->cash(12500), $this->cashier);
            $this->fail('The part must not be paid into a closed shift.');
        } catch (ValidationException $exception) {
            $this->assertSame(['shift' => ['Shift kasir belum dibuka.']], $exception->errors());
        }

        $this->assertSame(0, BillPayment::count());
        $this->assertSame(BillSplitPart::STATUS_UNPAID, $part->fresh()->status);
    }

    public function test_recap_counts_each_rupiah_once_after_a_cancelled_partial_split(): void
    {
        $order = $this->acceptedBill(25000);
        $split = $this->createSplit(2);
        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();

        // One part through the ledger, then cancel, then the rest through the bill's normal tender.
        $this->payPart($split, $this->partAt($split, 1), $this->cash(12500))->assertSessionHasNoErrors();
        $this->cancelSplit($split)->assertRedirect();
        $this->actingAs($this->cashier)->post(route('dine-orders.pay', $order), [
            'tenders' => [['method' => 'cash', 'amount' => 12500, 'cash_received' => 12500]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('paid', $this->bill($order)->fresh()->payment_status);
        // 12,500 from the ledger payment and 12,500 from the counter tender: each rupiah once, never the 25,000 twice.
        $this->assertSame(25000, app(CashierShiftService::class)->calculateSummary($shift->fresh())['cash_sales_total']);
    }

    // #428: the page must render after any payment; an equal part paid leaves no item lines, but no error either.
    public function test_the_bill_page_still_renders_after_an_equal_part_is_paid(): void
    {
        $this->acceptedBill();
        $split = $this->createSplit(2);
        $part = $this->partAt($split, 1);
        $this->payPart($split, $part, $this->cash((int) $part->amount))->assertSessionHasNoErrors();

        $this->actingAs($this->cashier)->get(route('dine.table-bill.show', $this->table))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('lines', []));
    }

    public function test_parts_count_in_the_shift_that_took_them(): void
    {
        $order = $this->acceptedBill(25000);
        $split = $this->createSplit(2);
        [$first, $second] = [$this->partAt($split, 1), $this->partAt($split, 2)];
        $shiftOne = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();

        $this->payPart($split, $first, $this->cash(12500))->assertSessionHasNoErrors();
        $this->assertSame(12500, app(CashierShiftService::class)->calculateSummary($shiftOne)['cash_sales_total']);

        // The unpaid part holds the close: it is force-closed, then a fresh shift takes the second part.
        $this->closeShiftOf($this->bill($order));
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        $shiftTwo = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();

        $this->payPart($split, $second, $this->cash(12500))->assertSessionHasNoErrors();

        $this->assertSame(12500, (int) $shiftOne->fresh()->cash_sales_total);
        $this->assertSame(12500, app(CashierShiftService::class)->calculateSummary($shiftTwo)['cash_sales_total']);
        $this->assertSame('paid', $this->bill($order)->payment_status);
        $this->assertSame(BillSplit::STATUS_COMPLETED, $split->fresh()->status);
    }

    public function test_unpaid_parts_hold_the_shift_close(): void
    {
        $order = $this->acceptedBill(25000);
        $split = $this->createSplit(2);
        $this->payPart($split, $this->partAt($split, 1), $this->cash(12500))->assertSessionHasNoErrors();

        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();
        $blockers = app(ShiftCloseBlockerService::class);
        $rows = collect($blockers->rows($blockers->blockersFor($shift)))->where('type', 'bill');

        $this->assertSame(12500, $rows->sum('amount'));
        $this->assertSame($this->bill($order)->invoice, $rows->first()['order']);

        try {
            app(CashierShiftService::class)->closeShift($shift, $this->cashier, 100000);
            $this->fail('The close must be held by the unpaid part.');
        } catch (ShiftCloseBlockedException) {
            // expected
        }

        $this->assertSame(12500, (int) $this->closeShiftOf($this->bill($order))->unpaid_bills_total);
    }

    public function test_a_paid_tender_lowers_the_shift_close_shortfall(): void
    {
        $order = $this->acceptedBill(25000);
        $bill = $this->bill($order);

        // The bill already took a 10.000 tender (cash) but is still open: the close must charge the remaining 15.000.
        $bill->tenders()->create([
            'method' => 'cash',
            'amount' => 10000,
            'cash_received' => 10000,
            'cashier_shift_id' => $bill->cashier_shift_id,
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->assertSame(15000, $bill->fresh()->unpaidAmount());
        $this->assertSame(15000, $bill->fresh()->owedTotal());

        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();
        $blockers = app(ShiftCloseBlockerService::class);
        $rows = collect($blockers->rows($blockers->blockersFor($shift)))->where('type', 'bill');

        $this->assertSame(15000, $rows->sum('amount'));

        try {
            app(CashierShiftService::class)->closeShift($shift, $this->cashier, 100000);
            $this->fail('The close must be held by the unpaid remainder.');
        } catch (ShiftCloseBlockedException) {
            // expected
        }

        $this->assertSame(15000, (int) $this->closeShiftOf($this->bill($order))->unpaid_bills_total);
    }

    public function test_cancel_keeps_paid_parts(): void
    {
        $order = $this->acceptedBill(25000);
        $split = $this->createSplit(2);
        [$first, $second] = [$this->partAt($split, 1), $this->partAt($split, 2)];

        $this->payPart($split, $first, $this->cash(12500))->assertSessionHasNoErrors();
        $this->cancelSplit($split)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(BillSplitPart::STATUS_PAID, $first->fresh()->status);
        $this->assertSame(BillSplitPart::STATUS_CANCELLED, $second->fresh()->status);
        $this->assertSame(BillSplit::STATUS_COMPLETED, $split->fresh()->status);
        $this->assertSame(12500, $this->bill($order)->fresh()->owedTotal());
    }

    public function test_full_pay_after_a_partial_split_charges_only_what_is_owed(): void
    {
        $order = $this->acceptedBill(25000);
        $split = $this->createSplit(2);
        $this->payPart($split, $this->partAt($split, 1), $this->cash(12500))->assertSessionHasNoErrors();
        $this->cancelSplit($split)->assertRedirect();

        $pay = fn (int $amount) => $this->actingAs($this->cashier)->post(route('dine-orders.pay', $order), [
            'tenders' => [['method' => 'cash', 'amount' => $amount, 'cash_received' => $amount]],
        ]);

        $pay(25000)->assertSessionHasErrors('tenders');
        $pay(12500)->assertSessionHasNoErrors();
        $this->assertSame('paid', $this->bill($order)->payment_status);
    }

    public function test_a_part_cannot_go_on_credit(): void
    {
        $this->acceptedBill(25000);
        $split = $this->createSplit(2);

        $this->payPart($split, $this->partAt($split, 1), [['method' => 'pay_later', 'amount' => 12500]])
            ->assertSessionHasErrors(['tenders' => 'Bagian split tidak bisa dijadikan piutang.']);
        $this->assertSame(0, BillPayment::count());
    }

    public function test_a_part_takes_one_method(): void
    {
        $this->acceptedBill(25000);
        $split = $this->createSplit(2);

        $this->payPart($split, $this->partAt($split, 1), [
            ['method' => 'cash', 'amount' => 10000, 'cash_received' => 10000],
            ['method' => 'cash', 'amount' => 2500, 'cash_received' => 2500],
        ])->assertSessionHasErrors(['tenders' => 'Satu metode pembayaran per bagian.']);
        $this->assertSame(0, BillPayment::count());
    }

    public function test_a_gateway_method_needs_a_configured_gateway_and_transfer_a_bank_account(): void
    {
        $this->acceptedBill(25000);
        $split = $this->createSplit(2);
        $part = $this->partAt($split, 1);

        // #429: with no gateway configured, QRIS is refused before any charge exists.
        $this->payPart($split, $part, [['method' => 'qris', 'amount' => 12500]])
            ->assertSessionHasErrors();
        // A bank transfer needs a destination account.
        $this->payPart($split, $part, [['method' => 'bank_transfer', 'amount' => 12500]])
            ->assertSessionHasErrors(['tenders.0.bank_account_id' => 'Rekening tujuan transfer wajib dipilih.']);
        $this->assertSame(0, BillPayment::count());
    }

    public function test_two_cashiers_paying_one_part_only_the_first_counts(): void
    {
        $this->acceptedBill(25000);
        $split = $this->createSplit(2);
        $part = $this->partAt($split, 1);
        $second = $this->secondCashier();

        $this->payPart($split, $part, $this->cash(12500))->assertSessionHasNoErrors();

        $order = $this->lockedTablesDuring(fn () => $this->payPart($split, $part, $this->cash(12500), $second)
            ->assertSessionHasErrors(['part' => 'Bagian ini sudah dibayar.']));

        $this->assertSame(['cashier_shifts', 'transactions', 'bill_splits', 'bill_split_parts'], $order);
        $this->assertSame(1, BillPayment::count());
    }

    public function test_full_pay_of_a_bill_in_an_open_split_is_refused(): void
    {
        $order = $this->acceptedBill(25000);
        $this->createSplit(2);

        $this->actingAs($this->cashier)->post(route('dine-orders.pay', $order), [
            'tenders' => [['method' => 'cash', 'amount' => 25000, 'cash_received' => 25000]],
        ])->assertSessionHasErrors(['order' => 'Tagihan ini sedang di-split — bayar per bagian atau batalkan split']);

        $this->assertSame('unpaid', $this->bill($order)->payment_status);
    }

    public function test_guest_online_pay_is_refused_while_a_split_is_open(): void
    {
        $this->useGateway('midtrans');
        $order = $this->acceptedBill(25000);
        $this->createSplit(2);

        $this->guestPays($order)->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('unpaid', $this->bill($order)->payment_status);
    }

    public function test_return_is_refused_while_parts_are_unpaid(): void
    {
        $order = $this->acceptedBill(25000);
        $bill = $this->bill($order);
        $split = $this->createSplit(2);

        $this->actingAs($this->cashier)->post(route('sales-returns.store', $bill), $this->returnPayload($bill))->assertSessionHasNoErrors();
        $return = SalesReturn::latest('id')->firstOrFail();

        $this->actingAs($this->cashier)->post(route('sales-returns.complete', $return))
            ->assertSessionHasErrors(['sales_return' => 'Batalkan bagian split yang belum dibayar dulu']);
        $this->assertSame('draft', $return->fresh()->status);

        $this->cancelSplit($split)->assertRedirect();

        $this->actingAs($this->cashier)->post(route('sales-returns.complete', $return->fresh()))->assertSessionHasNoErrors();
        $this->assertSame('completed', $return->fresh()->status);
    }

    public function test_api_return_is_refused_while_parts_are_unpaid(): void
    {
        $order = $this->acceptedBill(25000);
        $bill = $this->bill($order);
        $split = $this->createSplit(2);

        $this->actingAs($this->cashier)->post(route('sales-returns.store', $bill), $this->returnPayload($bill))->assertSessionHasNoErrors();
        $return = SalesReturn::latest('id')->firstOrFail();

        Sanctum::actingAs($this->cashier, ['*']);
        $this->postJson(route('api.sales-returns.complete', $return))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sales_return' => 'Batalkan bagian split yang belum dibayar dulu']);
        $this->assertSame('draft', $return->fresh()->status);

        // Once the split is completed (the paid part kept, the rest cancelled) it is no longer open, so the return goes through.
        $this->payPart($split, $this->partAt($split, 1), $this->cash(12500))->assertSessionHasNoErrors();
        app(BillSplitService::class)->cancel($split->fresh(), $this->cashier);
        $this->assertSame(BillSplit::STATUS_COMPLETED, $split->fresh()->status);

        $this->postJson(route('api.sales-returns.complete', $return->fresh()))->assertOk();
        $this->assertSame('completed', $return->fresh()->status);
    }

    /** @return array<string, mixed> */
    private function returnPayload(Transaction $bill): array
    {
        return [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $bill->details()->where('product_id', $this->flagged->id)->sole()->id,
                'qty_return' => 1, 'return_reason' => 'Batal', 'restock_to_inventory' => false,
            ]],
        ];
    }
}
