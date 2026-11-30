<?php

namespace Tests\Feature\DineIn;

use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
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
    private function acceptedBill(int $amount = self::TOTAL, string $source = 'qr'): DineOrder
    {
        if (! CashierShift::open()->where('user_id', $this->cashier->id)->exists()) {
            app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        }

        $order = DineOrder::create([
            'dine_table_id' => $this->table->id,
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

    private function splitTable(int $parts = 2): TestResponse
    {
        return $this->actingAs($this->cashier)->post(route('dine.table-bill.split', $this->table), [
            'type' => BillSplit::TYPE_EQUAL,
            'parts' => $parts,
        ]);
    }

    private function cancelSplit(BillSplit $split): TestResponse
    {
        return $this->actingAs($this->cashier)->delete(route('dine.table-bill.cancel', $split));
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
        $this->splitTable(2)->assertSessionHasErrors(['bill' => 'Tagihan ini sudah di-split. Batalkan split yang terbuka dulu.']);

        $this->assertSame(1, BillSplit::count());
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
}
