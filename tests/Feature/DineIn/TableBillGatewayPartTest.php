<?php

namespace Tests\Feature\DineIn;

use App\Models\BankAccount;
use App\Models\BillPayment;
use App\Models\BillPaymentAllocation;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\CashierShift;
use App\Models\User;
use App\Services\BillSplitService;
use App\Services\CashierShiftService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/** #429: a split part charged through the payment gateway (REQ-009 AC-09, AC-12, BR-1, BR-2). */
class TableBillGatewayPartTest extends TestCase
{
    use MakesDineBills, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['dine-orders-process', 'dine-orders-access', 'transactions-access', 'transactions-confirm-payment']);
    }

    private function split(): BillSplit
    {
        $this->acceptedOrder();

        return app(BillSplitService::class)->create($this->table, 2, $this->cashier);
    }

    /** @param  array<int, array<string, mixed>>  $tenders */
    private function payPart(BillSplit $split, BillSplitPart $part, array $tenders)
    {
        return $this->actingAs($this->cashier)->post(
            route('dine.table-bill.pay-part', ['split' => $split->id, 'part' => $part->id]),
            ['tenders' => $tenders],
        );
    }

    private function firstPart(BillSplit $split): BillSplitPart
    {
        return $split->parts()->where('position', 1)->firstOrFail();
    }

    public function test_a_qris_part_is_charged_its_own_amount_and_books_on_paid(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);

        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])
            ->assertSessionHasNoErrors();

        $payment = BillPayment::latest('id')->firstOrFail();
        $this->assertSame('pending', $payment->status);
        $this->assertSame('qris', $payment->method);
        $this->assertSame($part->id, $payment->bill_split_part_id);
        $this->assertSame((int) $part->amount, (int) $payment->amount);
        $this->assertSame('unpaid', $part->fresh()->status);

        Http::assertSent(fn ($request) => str_contains((string) $request->url(), 'midtrans')
            && ($request['transaction_details']['order_id'] ?? null) === 'BP'.$payment->id
            && (int) ($request['transaction_details']['gross_amount'] ?? 0) === (int) $part->amount);

        $this->notify('midtrans', 'BP'.$payment->id, 'paid', (int) $part->amount)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $part->fresh()->status);
        $this->assertSame($payment->id, $part->fresh()->bill_payment_id);
    }

    public function test_a_failed_notification_leaves_the_part_unpaid_and_payable(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);

        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();
        $payment = BillPayment::latest('id')->firstOrFail();

        $this->notify('midtrans', 'BP'.$payment->id, 'failed', (int) $part->amount)->assertOk();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('unpaid', $part->fresh()->status);

        // The part is payable again by cash (BR-2).
        $this->payPart($split, $part, [['method' => 'cash', 'amount' => $part->amount, 'cash_received' => (int) $part->amount]])
            ->assertSessionHasNoErrors();
        $this->assertSame('paid', $part->fresh()->status);
    }

    public function test_a_live_charge_blocks_cancelling_the_split(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);

        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();

        $this->actingAs($this->cashier)->delete(route('dine.table-bill.cancel', $split))
            ->assertSessionHasErrors();

        $this->assertSame(BillSplit::STATUS_OPEN, $split->fresh()->status);
        $this->assertSame('unpaid', $part->fresh()->status);
    }

    public function test_a_live_charge_blocks_paying_the_part_another_way(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);

        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();

        $this->payPart($split, $part, [['method' => 'cash', 'amount' => $part->amount, 'cash_received' => (int) $part->amount]])
            ->assertSessionHasErrors(['part' => 'Bagian ini sedang menunggu pembayaran gateway.']);

        $this->assertSame('unpaid', $part->fresh()->status);
    }

    public function test_a_bank_transfer_part_is_pending_then_confirmed(): void
    {
        $split = $this->split();
        $part = $this->firstPart($split);
        $account = BankAccount::create(['bank_name' => 'BCA', 'account_number' => '123', 'account_name' => 'Toko', 'outlet_id' => null, 'is_active' => true]);

        $this->payPart($split, $part, [['method' => 'bank_transfer', 'amount' => $part->amount, 'bank_account_id' => $account->id]])
            ->assertSessionHasNoErrors();

        $payment = BillPayment::latest('id')->firstOrFail();
        $this->assertSame('pending', $payment->status);
        $this->assertSame('bank_transfer', $payment->method);
        $this->assertSame('unpaid', $part->fresh()->status);

        $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('dine.table-bill.confirm-transfer', ['split' => $split->id, 'part' => $part->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $part->fresh()->status);
    }

    public function test_a_cashier_cancels_an_unconfirmed_transfer_so_the_part_is_payable_again(): void
    {
        $split = $this->split();
        $part = $this->firstPart($split);
        $account = BankAccount::create(['bank_name' => 'BCA', 'account_number' => '123', 'account_name' => 'Toko', 'outlet_id' => null, 'is_active' => true]);

        $this->payPart($split, $part, [['method' => 'bank_transfer', 'amount' => $part->amount, 'bank_account_id' => $account->id]])
            ->assertSessionHasNoErrors();
        $payment = BillPayment::latest('id')->firstOrFail();

        $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('dine.table-bill.cancel-transfer', ['split' => $split->id, 'part' => $part->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('unpaid', $part->fresh()->status);

        // BR-4: payable again by any method.
        $this->payPart($split, $part, [['method' => 'cash', 'amount' => $part->amount, 'cash_received' => (int) $part->amount]])
            ->assertSessionHasNoErrors();
        $this->assertSame('paid', $part->fresh()->status);
    }

    public function test_a_redelivered_paid_notification_books_once(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);

        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();
        $payment = BillPayment::latest('id')->firstOrFail();
        $reference = 'mt-'.$payment->id;

        $this->notify('midtrans', 'BP'.$payment->id, 'paid', (int) $part->amount, $reference)->assertOk();
        $this->notify('midtrans', 'BP'.$payment->id, 'paid', (int) $part->amount, $reference)->assertOk();

        $this->assertSame('paid', $part->fresh()->status);
        $this->assertSame(1, BillPaymentAllocation::where('bill_payment_id', $payment->id)->count());
    }

    public function test_a_stale_charge_is_failed_and_a_new_attempt_starts(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);
        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();
        $first = BillPayment::latest('id')->firstOrFail();
        $first->forceFill(['created_at' => now()->subMinutes(25)])->save();

        // A charge older than 20 minutes is stale: the next attempt fails it and starts a fresh one.
        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();

        $this->assertSame('failed', $first->fresh()->status);
        $this->assertSame(BillPayment::FAILURE_EXPIRED, $first->fresh()->failure_reason);
        $second = BillPayment::latest('id')->firstOrFail();
        $this->assertSame('pending', $second->status);
        $this->assertSame(2, $second->attempt);
    }

    public function test_a_part_paid_after_its_shift_closed_is_stamped(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);

        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();
        $payment = BillPayment::latest('id')->firstOrFail();
        CashierShift::whereKey($payment->cashier_shift_id)->update(['status' => CashierShift::STATUS_CLOSED]);

        $this->notify('midtrans', 'BP'.$payment->id, 'paid', (int) $part->amount)->assertOk();

        $this->assertSame('paid', $part->fresh()->status);
        $this->assertNotNull($payment->fresh()->paid_after_close_at);
    }

    public function test_a_late_payment_after_the_part_was_paid_another_way_is_flagged(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);

        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();
        $payment = BillPayment::latest('id')->firstOrFail();
        $this->notify('midtrans', 'BP'.$payment->id, 'failed', (int) $part->amount)->assertOk();

        // The part is paid in cash while the QRIS attempt is failed; a late paid notification then must be flagged, not booked.
        $this->payPart($split, $part, [['method' => 'cash', 'amount' => $part->amount, 'cash_received' => (int) $part->amount]])
            ->assertSessionHasNoErrors();
        $this->notify('midtrans', 'BP'.$payment->id, 'paid', (int) $part->amount)->assertOk();

        $this->assertSame('paid', $part->fresh()->status);
        $this->assertNotNull($payment->fresh()->refund_flagged_at);
    }

    private function notifyMidtrans(string $orderId, string $transactionStatus, int $amount)
    {
        $gross = $amount.'.00';

        return $this->postJson(route('webhooks.midtrans'), [
            'order_id' => $orderId, 'status_code' => '200', 'gross_amount' => $gross,
            'transaction_status' => $transactionStatus,
            'transaction_id' => 'mt-'.$orderId,
            'signature_key' => hash('sha512', $orderId.'200'.$gross.'sk-test'),
        ]);
    }

    public function test_a_pending_or_unknown_notification_is_ignored(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);
        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();
        $payment = BillPayment::latest('id')->firstOrFail();

        $this->notifyMidtrans('BP'.$payment->id, 'pending', (int) $part->amount)->assertOk();
        $this->notifyMidtrans('BP'.$payment->id, 'some_unknown_status', (int) $part->amount)->assertOk();

        // Still waiting: the row stays pending and the part is still held against cash.
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('unpaid', $part->fresh()->status);
        $this->payPart($split, $part, [['method' => 'cash', 'amount' => $part->amount, 'cash_received' => (int) $part->amount]])
            ->assertSessionHasErrors(['part' => 'Bagian ini sedang menunggu pembayaran gateway.']);
    }

    public function test_the_gateway_is_called_with_no_transaction_open(): void
    {
        $this->useGateway('midtrans', fakeHttp: false);
        $baseline = DB::transactionLevel(); // RefreshDatabase wraps every test in one transaction
        $chargeLevel = null;
        Http::fake(function ($request) use (&$chargeLevel) {
            if (str_contains($request->url(), 'app.sandbox.midtrans.com')) {
                $chargeLevel = DB::transactionLevel();

                return Http::response(['token' => 'tok', 'redirect_url' => 'https://pay.test/midtrans', 'qr_string' => '000201MIDTRANS'], 201);
            }

            return Http::response(['status_code' => '407'], 200);
        });

        $split = $this->split();
        $part = $this->firstPart($split);
        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();

        // TC-2: no extra transaction is opened for the gateway call (the charge runs after the claim committed).
        $this->assertNotNull($chargeLevel);
        $this->assertSame($baseline, $chargeLevel);
    }

    public function test_a_cashier_without_the_confirm_permission_cannot_confirm_a_transfer(): void
    {
        $split = $this->split();
        $part = $this->firstPart($split);
        $account = BankAccount::create(['bank_name' => 'BCA', 'account_number' => '123', 'account_name' => 'Toko', 'outlet_id' => null, 'is_active' => true]);
        $this->payPart($split, $part, [['method' => 'bank_transfer', 'amount' => $part->amount, 'bank_account_id' => $account->id]])->assertSessionHasNoErrors();

        $other = User::factory()->create();
        $other->givePermissionTo(['dine-orders-process', 'dine-orders-access']);
        app(CashierShiftService::class)->openShift($other, $other, 100000, null, $this->warehouse->id);

        $this->actingAs($other)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('dine.table-bill.confirm-transfer', ['split' => $split->id, 'part' => $part->id]))
            ->assertForbidden();

        $this->assertSame('pending', BillPayment::latest('id')->firstOrFail()->status);
    }

    public function test_a_paid_gateway_row_counts_in_the_charging_shift(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->firstPart($split);
        $this->payPart($split, $part, [['method' => 'qris', 'amount' => $part->amount]])->assertSessionHasNoErrors();
        $payment = BillPayment::latest('id')->firstOrFail();
        $shiftId = $payment->cashier_shift_id;

        $this->notify('midtrans', 'BP'.$payment->id, 'paid', (int) $part->amount)->assertOk();

        // TC-9: the recap counts the paid gateway row in the shift that charged it (non-cash).
        $summary = app(CashierShiftService::class)->calculateSummary(CashierShift::findOrFail($shiftId));
        $this->assertGreaterThanOrEqual((int) $part->amount, (int) $summary['non_cash_sales_total']);
    }
}
