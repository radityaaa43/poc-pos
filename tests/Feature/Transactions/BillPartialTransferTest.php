<?php

namespace Tests\Feature\Transactions;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BillSplit;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\KitchenItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\OpenBillListService;
use App\Services\TransactionSettlementService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * #648: a transfer received short on a pay-later or dine-in bill (25000) lowers what the bill owes. The money received
 * stays on the bill and the rest is paid by any method. The expected figures are what is in the bank and still owed.
 */
class BillPartialTransferTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    private const HAS_RECEIVED = 'Tagihan %s sudah menerima sebagian pembayaran. Tagih sisanya dari tagihan itu di kasir.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['dine-orders-access', 'dine-orders-process', 'sales-returns-create', 'sales-returns-complete', 'transactions-access', 'transactions-confirm-payment']);
        $this->cashier->update(['locale' => 'id']);
        app()->setLocale('id');
    }

    /** @return array<string, array{string}> */
    public static function bills(): array
    {
        return ['pay-later bill' => ['pay_later'], 'dine-in bill' => ['dine']];
    }

    /** BR-1, BR-3, TC-1, TC-2: 15000 arrives; a colleague's shift takes the other 10000 in cash. */
    #[DataProvider('bills')]
    public function test_bill_partly_received_keeps_its_paid_tender_when_the_rest_is_taken(string $kind): void
    {
        $bill = $this->billByTransfer($kind);
        $ownShift = (int) $bill->cashier_shift_id;

        $this->confirm($bill, 15000)->assertSessionHas('success', "Pembayaran sebagian untuk invoice {$bill->invoice} dicatat: Rp 15.000 dari Rp 25.000. Sisa Rp 10.000 ditagih dengan Bayar selisih.");

        $bill->refresh();
        $this->assertSame(['split', 'unpaid'], [$bill->payment_method, $bill->payment_status]);
        $row = app(OpenBillListService::class)->rowsFor($this->cashier)->where('id', $bill->id)->sole();
        $this->assertSame([10000, true], [$row['amount'], $row['short']]);
        $this->assertSame(['owed_total' => 10000, 'amount_due' => 10000], $bill->load('salesReturns')->screenAmounts());

        $colleague = User::factory()->create();
        $taking = app(CashierShiftService::class)->openShift($colleague, $colleague, 100000, null, $this->warehouse->id);
        $this->payRest($bill, $kind, 10000, $colleague);

        $bill->refresh();
        $this->assertSame(['split', 'paid', $ownShift], [$bill->payment_method, $bill->payment_status, (int) $bill->cashier_shift_id]);
        $this->assertSame(
            [['bank_transfer', 15000, 'paid', $ownShift], ['cash', 10000, 'paid', $taking->id]],
            $this->tenders($bill),
        );
        $this->assertSame([0, 15000], $this->received($ownShift));
        $this->assertSame([10000, 0], $this->received($taking->id));
        $this->assertSame(0, (int) $bill->overpaid_amount);
    }

    /** BR-2, BR-5: the rest is claimed by transfer again and rejected: the money received stays and the bill is payable. */
    public function test_a_rejected_rest_transfer_keeps_the_money_received(): void
    {
        $bill = $this->billByTransfer('pay_later');
        $this->confirm($bill, 15000)->assertSessionHasNoErrors();
        app(TransactionSettlementService::class)->settle($bill->fresh(), $this->cashier, $this->transferTender(10000));

        $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.reject-transfer', $bill), ['reason' => 'Pelanggan batal'])
            ->assertSessionHas('success');

        $this->assertSame(['failed', 10000], [$bill->fresh()->payment_status, $bill->fresh()->owedTotal()]);
        $row = app(OpenBillListService::class)->rowsFor($this->cashier)->where('id', $bill->id)->sole();
        $this->assertSame([10000, true], [$row['amount'], $row['short']]);
        $this->payRest($bill->fresh(), 'pay_later', 10000, $this->cashier);
        $this->assertSame('paid', $bill->fresh()->payment_status);
        $this->assertSame(25000, (int) $bill->tenders()->where('payment_status', 'paid')->sum('amount'));
    }

    /** BR-1: the rest by transfer can arrive short too; then in full. Each receipt counts once. */
    public function test_the_rest_by_transfer_can_arrive_short_and_then_in_full(): void
    {
        $bill = $this->billByTransfer('dine');
        $this->confirm($bill, 15000)->assertSessionHasNoErrors();

        $this->payRest($bill->fresh(), 'dine', 10000, $this->cashier, 'bank_transfer');
        $this->confirm($bill->fresh(), 4000)->assertSessionHasNoErrors();
        $this->assertSame(['unpaid', 6000], [$bill->fresh()->payment_status, $bill->fresh()->owedTotal()]);

        $this->payRest($bill->fresh(), 'dine', 6000, $this->cashier, 'bank_transfer');
        $this->confirm($bill->fresh(), 6000)->assertSessionHasNoErrors();

        $this->assertSame(['paid', 0], [$bill->fresh()->payment_status, (int) $bill->fresh()->overpaid_amount]);
        $this->assertSame([0, 25000], $this->received($bill->cashier_shift_id));
    }

    /** TC-5: the gateway reports the full amount late on a partly paid bill: flagged for refund, never booked. */
    public function test_a_late_full_gateway_payment_on_a_partly_paid_bill_is_not_booked(): void
    {
        $this->useGateway('midtrans');
        $order = $this->acceptedOrder();
        $this->guestPays($order)->assertOk();
        $orderId = $this->bill($order)->invoice.'-r1';
        $bill = app(DineOrderService::class)->pay($order->fresh(), $this->cashier, $this->transferTender(self::TOTAL));
        $this->confirm($bill, 15000)->assertSessionHasNoErrors();

        $this->notify('midtrans', $orderId, 'paid', self::TOTAL)->assertOk();

        $bill->refresh();
        $this->assertSame(['unpaid', 10000], [$bill->payment_status, $bill->owedTotal()]);
        $this->assertNotNull($bill->late_superseded_payment_at);
        $meta = AuditLog::where('event', 'payment.late_after_failed')->sole()->meta;
        $this->assertSame([false, 'still_held'], [$meta['booked'], $meta['reason']]);
        $this->assertSame(15000, (int) $bill->tenders()->where('payment_status', 'paid')->sum('amount'));
    }

    /** Decision 1 (#648): the guest cannot start a charge on a bill holding money; the received tender stays. */
    public function test_a_bill_with_a_received_short_transfer_sends_the_guest_to_the_counter(): void
    {
        $this->useGateway('midtrans');
        $bill = $this->billByTransfer('dine');
        $this->confirm($bill, 15000)->assertSessionHasNoErrors();
        $order = $bill->dineOrder()->sole();

        $this->getJson(route('dine-order.status-check', $order->access_token))->assertJsonPath('payment.state', 'counter');
        $this->guestPays($order)->assertStatus(422)->assertJsonPath('errors.payment.0', 'not_payable');

        $this->assertSame([['bank_transfer', 15000, 'paid', (int) $bill->cashier_shift_id]], $this->tenders($bill));
    }

    /** Decision 2 (#648): both split shapes are refused, nothing written. */
    public function test_split_is_refused_on_a_bill_with_received_money(): void
    {
        $bill = $this->billByTransfer('dine');
        $this->confirm($bill, 15000)->assertSessionHasNoErrors();
        $items = $bill->details()->orderBy('id')->get()
            ->map(fn ($detail) => ['items' => [['transaction_detail_id' => $detail->id, 'qty' => (int) $detail->qty]]])->all();

        $this->actingAs($this->cashier)->post(route('dine.table-bill.split', $this->table), ['type' => BillSplit::TYPE_EQUAL, 'parts' => 2])
            ->assertSessionHasErrors(['bill' => sprintf(self::HAS_RECEIVED, $bill->invoice)]);
        $this->actingAs($this->cashier)->post(route('dine.table-bill.split', $this->table), ['type' => BillSplit::TYPE_ITEM, 'parts' => $items])
            ->assertSessionHasErrors(['bill' => sprintf(self::HAS_RECEIVED, $bill->invoice)]);

        $this->assertSame(0, BillSplit::count());
    }

    /** Decision 2 (#648 BR-4): paying the table together with another is refused too, naming the bill that holds money. */
    public function test_pay_together_is_refused_on_a_bill_with_received_money(): void
    {
        $bill = $this->billByTransfer('dine');
        $this->confirm($bill, 15000)->assertSessionHasNoErrors();
        $other = DiningTable::create(['name' => 'Meja 8', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
        $order = DineOrder::create([
            'dine_table_id' => $other->id, 'cashier_id' => $this->cashier->id, 'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(), 'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 5000, 'item_count' => 1,
        ]);
        $order->items()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => 5000]);
        app(DineOrderService::class)->accept($order);

        $this->actingAs($this->cashier)->post(route('dine.table-bill.pay-together', $this->table), [
            'with' => [$other->id], 'expected_total' => 15000,
            'tenders' => [['method' => 'cash', 'amount' => 15000, 'cash_received' => 15000]],
        ])->assertSessionHasErrors(['bill' => sprintf(self::HAS_RECEIVED, $bill->invoice)]);

        $this->assertSame(['unpaid', 'unpaid'], [$bill->fresh()->payment_status, $order->fresh()->transaction->payment_status]);
        $this->assertSame(1, $bill->tenders()->count());
    }

    /** Decision 3 (#648): a return brings the bill to 15000 with 20000 received: paid, excess flagged, table free. */
    public function test_a_return_that_covers_a_short_bill_settles_it(): void
    {
        $bill = $this->billByTransfer('dine');
        $this->confirm($bill, 20000)->assertSessionHasNoErrors();
        $order = $bill->dineOrder()->sole();
        KitchenItem::query()->update(['status' => KitchenItem::STATUS_SERVED, 'served_at' => now()]);
        $order->update(['status' => DineOrder::STATUS_SERVED, 'served_at' => now()]);

        $this->returnFromBill($bill->fresh(), $this->flagged);

        $bill->refresh();
        $this->assertSame(['paid', 5000], [$bill->payment_status, (int) $bill->overpaid_amount]);
        $this->assertSame(1, AuditLog::where('event', 'payment.overpaid_after_return')->count());
        $this->assertSame(DineOrder::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertSame([0, 15000], $this->received($bill->cashier_shift_id));
    }

    /**
     * A return completes while the rest waits by transfer: the pending bill is left alone, and rejecting the transfer
     * then pays it from the 15000 received. 20000 is returned, so 5000 is owed and 10000 is the excess.
     */
    #[DataProvider('bills')]
    public function test_rejecting_the_rest_after_a_covering_return_settles_the_bill(string $kind): void
    {
        $bill = $this->billByTransfer($kind);
        $this->confirm($bill, 15000)->assertSessionHasNoErrors();
        $this->payRest($bill->fresh(), $kind, 10000, $this->cashier, 'bank_transfer');
        $order = $bill->dineOrder()->first();
        if ($order) {
            KitchenItem::query()->update(['status' => KitchenItem::STATUS_SERVED, 'served_at' => now()]);
            $order->update(['status' => DineOrder::STATUS_SERVED, 'served_at' => now()]);
        }
        $this->returnFromBill($bill->fresh(), $this->flagged, 2);
        $this->assertNotSame('paid', $bill->fresh()->payment_status);

        $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.reject-transfer', $bill), ['reason' => 'Pelanggan batal'])
            ->assertSessionHas('success');

        $this->assertSame(['paid', 10000], [$bill->fresh()->payment_status, (int) $bill->fresh()->overpaid_amount]);
        $this->assertSame(1, AuditLog::where('event', 'payment.overpaid_after_return')->count());
        $this->assertSame($order ? DineOrder::STATUS_COMPLETED : null, $order?->fresh()->status);
    }

    /** BR-1: a short receipt sent through the API is recorded on a pay-later bill as on the web. */
    public function test_the_api_records_a_short_receipt_on_a_pay_later_bill(): void
    {
        $bill = $this->billByTransfer('pay_later');
        Sanctum::actingAs($this->cashier, ['*']);
        cache()->put('api_step_up:user:'.$this->cashier->id, time());

        $this->postJson('/api/v1/transactions/'.$bill->id.'/confirm-payment', ['received_amount' => 15000])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'unpaid');

        $this->assertSame([['bank_transfer', 15000, 'paid', (int) $bill->cashier_shift_id]], $this->tenders($bill));
        $this->assertSame(10000, $bill->fresh()->owedTotal());
    }

    private function billByTransfer(string $kind): Transaction
    {
        if ($kind === 'dine') {
            return app(DineOrderService::class)->pay($this->acceptedOrder(), $this->cashier, $this->transferTender(self::TOTAL));
        }

        $shift = app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        $bill = Transaction::create([
            'cashier_id' => $this->cashier->id, 'cashier_shift_id' => $shift->id, 'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-LATER', 'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => self::TOTAL,
            'payment_method' => 'pay_later', 'payment_status' => 'unpaid', 'is_pay_later' => true,
        ]);
        $bill->details()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => 5000]);
        $bill->details()->create(['product_id' => $this->flagged->id, 'qty' => 2, 'price' => 20000]);

        return app(TransactionSettlementService::class)->settle($bill, $this->cashier, $this->transferTender(self::TOTAL));
    }

    private function payRest(Transaction $bill, string $kind, int $rest, User $by, string $method = 'cash'): void
    {
        $tender = $method === 'cash' ? [['method' => 'cash', 'amount' => $rest, 'cash_received' => $rest]] : $this->transferTender($rest);

        $kind === 'dine'
            ? app(DineOrderService::class)->pay($bill->dineOrder()->sole(), $by, $tender)
            : app(TransactionSettlementService::class)->settle($bill, $by, $tender);
    }

    /** @return array<int, array<string, mixed>> */
    private function transferTender(int $amount): array
    {
        $account = BankAccount::firstOrCreate(['account_number' => '123'], ['bank_name' => 'BCA', 'account_name' => 'Toko', 'is_active' => true, 'sort_order' => 0]);

        return [['method' => 'bank_transfer', 'amount' => $amount, 'bank_account_id' => $account->id]];
    }

    private function confirm(Transaction $bill, int $received): TestResponse
    {
        return $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.confirm-payment', $bill), ['received_amount' => $received]);
    }

    /** @return array<int, array{string, int, string, int}> method, amount, status and the shift that counts it */
    private function tenders(Transaction $bill): array
    {
        return $bill->tenders()->orderBy('id')->get()->map(fn ($tender) => [
            $tender->method, (int) $tender->amount, $tender->payment_status, (int) ($tender->cashier_shift_id ?? $bill->cashier_shift_id),
        ])->all();
    }

    /** @return array{int, int} cash and non-cash sales the shift's live recap counts */
    private function received(int $shiftId): array
    {
        $summary = app(CashierShiftService::class)->calculateSummary(CashierShift::findOrFail($shiftId));

        return [(int) $summary['cash_sales_total'], (int) $summary['non_cash_sales_total']];
    }
}
