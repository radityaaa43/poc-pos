<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\BillPayment;
use App\Models\BillPaymentAllocation;
use App\Models\BillSplit;
use App\Models\CashierShift;
use App\Models\Transaction;
use App\Services\CashierShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\DineIn\Concerns\MakesSplitParts;
use Tests\TestCase;

/** #429: signed gateway notifications for a split part, booked once or flagged, never dropped (BR-1, BR-2, TC-5..TC-9). */
class PaymentWebhookBillPartTest extends TestCase
{
    use MakesSplitParts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSplitParts();
    }

    private function pay(BillPayment $payment, string $gateway = 'midtrans', ?string $reference = null, ?int $amount = null)
    {
        return $this->notify($gateway, 'BP'.$payment->id, 'paid', $amount ?? (int) $payment->amount, $reference);
    }

    private function failNotice(BillPayment $payment, string $state = 'failed')
    {
        return $this->notify('midtrans', 'BP'.$payment->id, $state, (int) $payment->amount);
    }

    private function flagAudits(BillPayment $payment): int
    {
        return AuditLog::where('event', 'bill_payment.late_superseded')->where('auditable_id', $payment->id)
            ->where('auditable_type', $payment->getMorphClass())->count();
    }

    private function splitBill(BillSplit $split): Transaction
    {
        return Transaction::findOrFail($split->billSplitTransactions()->sole()->transaction_id);
    }

    private function billsMarked(BillSplit $split): bool
    {
        return $this->splitBill($split)->late_superseded_payment_at !== null;
    }

    #[DataProvider('gateways')]
    public function test_a_paid_notification_books_the_part_for_its_own_amount(string $gateway): void
    {
        $this->useGateway($gateway);
        $split = $this->split();
        $part = $this->partAt($split);
        $payment = $this->charge($split, $part, $gateway);

        $this->pay($payment, $gateway)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('paid', $part->fresh()->status);
        $this->assertSame($payment->id, $part->fresh()->bill_payment_id);
        $this->assertSame((int) $part->amount, (int) BillPaymentAllocation::where('bill_payment_id', $payment->id)->sum('amount'));
        $this->assertSame(BillSplit::STATUS_OPEN, $split->fresh()->status);
    }

    public function test_the_last_gateway_part_completes_the_split_and_pays_the_bill(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $this->payCash($split, $this->partAt($split))->assertSessionHasNoErrors();
        $payment = $this->charge($split, $this->partAt($split, 2));

        $this->pay($payment)->assertOk();

        $this->assertSame(BillSplit::STATUS_COMPLETED, $split->fresh()->status);
        $bill = $this->splitBill($split);
        $this->assertSame('paid', $bill->payment_status);
        $this->assertSame(0, $bill->owedTotal());
    }

    #[DataProvider('failures')]
    public function test_a_failed_or_expired_notification_leaves_the_part_unpaid(string $state, string $reason): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $payment = $this->charge($split, $part);

        $this->failNotice($payment, $state)->assertOk();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame($reason, $payment->fresh()->failure_reason);
        $this->assertSame('unpaid', $part->fresh()->status);
    }

    public static function failures(): array
    {
        return ['denied' => ['failed', BillPayment::FAILURE_GATEWAY_ERROR], 'expired' => ['expired', BillPayment::FAILURE_EXPIRED]];
    }

    #[DataProvider('stillWaiting')]
    public function test_a_pending_or_unknown_notification_leaves_the_charge_waiting(string $transactionStatus): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $payment = $this->charge($split, $part);
        $gross = $payment->amount.'.00';

        $this->postJson(route('webhooks.midtrans'), [
            'order_id' => 'BP'.$payment->id, 'status_code' => '201', 'gross_amount' => $gross,
            'transaction_status' => $transactionStatus, 'transaction_id' => 'mt-waiting',
            'signature_key' => hash('sha512', 'BP'.$payment->id.'201'.$gross.'sk-test'),
        ])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('unpaid', $part->fresh()->status);
        $this->payCash($split, $part)->assertSessionHasErrors(['part' => 'Bagian ini sedang menunggu pembayaran gateway.']);
    }

    public static function stillWaiting(): array
    {
        return ['pending' => ['pending'], 'unknown' => ['some_new_status']];
    }

    public function test_a_redelivered_paid_notification_books_one_allocation(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $payment = $this->charge($split, $this->partAt($split));

        $this->pay($payment, reference: 'r1')->assertOk();
        $this->pay($payment, reference: 'r1')->assertOk();

        $this->assertSame(1, BillPaymentAllocation::where('bill_payment_id', $payment->id)->count());
        $this->assertSame(0, $this->flagAudits($payment));
    }

    public function test_a_late_payment_on_a_failed_attempt_is_booked(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $payment = $this->charge($split, $part);
        $this->failNotice($payment)->assertOk();

        $this->pay($payment)->assertOk();

        $this->assertSame('paid', $part->fresh()->status);
        $this->assertNull($payment->fresh()->refund_flagged_at);
        $this->assertTrue(AuditLog::where('event', 'bill_payment.late_after_failed')->where('auditable_id', $payment->id)->exists());
    }

    public function test_a_stale_attempt_paid_late_is_booked(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $payment = $this->charge($split, $part);
        $payment->forceFill(['created_at' => now()->subMinutes(25)])->save();

        $this->pay($payment)->assertOk();

        $this->assertSame('paid', $part->fresh()->status);
        $this->assertTrue(AuditLog::where('event', 'bill_payment.late_after_failed')->where('auditable_id', $payment->id)->exists());
    }

    public function test_a_late_payment_after_the_part_was_paid_in_cash_is_flagged_and_audited_once(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $payment = $this->charge($split, $part);
        $this->failNotice($payment)->assertOk();
        $this->payCash($split, $part)->assertSessionHasNoErrors();

        $this->pay($payment, reference: 'r1')->assertOk();
        $this->pay($payment, reference: 'r1')->assertOk();

        $this->assertNotNull($payment->fresh()->refund_flagged_at);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame(0, BillPaymentAllocation::where('bill_payment_id', $payment->id)->count());
        $this->assertTrue($this->billsMarked($split));
        $this->assertSame(1, $this->flagAudits($payment));

        // A second, distinct payment of the same order is not lost behind the first.
        $this->pay($payment, reference: 'r2')->assertOk();
        $this->assertSame(2, $this->flagAudits($payment));
    }

    public function test_a_late_payment_while_another_charge_is_live_is_flagged_and_the_newer_one_books(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $old = $this->charge($split, $part);
        $this->failNotice($old)->assertOk();
        $new = $this->charge($split, $part);
        $this->assertSame(2, $new->attempt);

        $this->pay($old)->assertOk();
        $this->assertNotNull($old->fresh()->refund_flagged_at);
        $this->assertSame('unpaid', $part->fresh()->status);

        $this->pay($new)->assertOk();
        $this->assertSame($new->id, $part->fresh()->bill_payment_id);
        $this->assertSame(1, BillPaymentAllocation::count());
    }

    public function test_a_flag_is_reversed_when_the_same_payment_is_booked(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $old = $this->charge($split, $part);
        $this->failNotice($old)->assertOk();
        $blocking = $this->charge($split, $part);
        $this->pay($old, reference: 'r1')->assertOk();
        $this->assertTrue($this->billsMarked($split));

        $this->failNotice($blocking)->assertOk();
        $this->pay($old, reference: 'r1')->assertOk();

        $this->assertSame($old->id, $part->fresh()->bill_payment_id);
        $this->assertNull($old->fresh()->refund_flagged_at);
        $this->assertFalse($this->billsMarked($split));
        $this->assertSame(1, $this->flagAudits($old));
    }

    public function test_reversing_one_parts_flag_keeps_the_marker_for_the_other_flagged_part(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        [$old, $blocking] = [[], []];
        foreach ([1, 2] as $position) {
            $part = $this->partAt($split, $position);
            $old[$position] = $this->charge($split, $part);
            $this->failNotice($old[$position])->assertOk();
            $blocking[$position] = $this->charge($split, $part);
            $this->pay($old[$position])->assertOk();
        }

        $this->failNotice($blocking[1])->assertOk();
        $this->pay($old[1])->assertOk();

        $this->assertSame('paid', $this->partAt($split)->status);
        $this->assertNull($old[1]->fresh()->refund_flagged_at);
        $this->assertNotNull($old[2]->fresh()->refund_flagged_at);
        $this->assertTrue($this->billsMarked($split));
    }

    public function test_a_second_reference_on_a_paid_row_is_flagged(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $payment = $this->charge($split, $this->partAt($split));
        $this->pay($payment, reference: 'r1')->assertOk();

        $this->pay($payment, reference: 'r2')->assertOk();

        $this->assertNotNull($payment->fresh()->refund_flagged_at);
        $this->assertSame(1, BillPaymentAllocation::where('bill_payment_id', $payment->id)->count());
        $this->assertSame(1, $this->flagAudits($payment));
    }

    public function test_a_payment_of_another_amount_is_flagged_never_partly_booked(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $payment = $this->charge($split, $part);

        $this->pay($payment, amount: (int) $part->amount - 1)->assertOk();

        $this->assertSame('unpaid', $part->fresh()->status);
        $this->assertNotNull($payment->fresh()->refund_flagged_at);
        $this->assertSame(0, BillPaymentAllocation::count());
    }

    public function test_a_payment_for_a_cancelled_split_is_flagged(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $payment = $this->charge($split, $part);
        $this->failNotice($payment)->assertOk();
        $this->actingAs($this->cashier)->delete(route('dine.table-bill.cancel', $split))->assertSessionHasNoErrors();

        $this->pay($payment)->assertOk();

        $this->assertSame('cancelled', $part->fresh()->status);
        $this->assertNotNull($payment->fresh()->refund_flagged_at);
        $this->assertSame(0, BillPaymentAllocation::count());
    }

    public function test_pending_counts_nowhere_and_paid_counts_in_the_charging_shift(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $payment = $this->charge($split, $this->partAt($split));
        $shift = CashierShift::findOrFail($payment->cashier_shift_id);
        $before = (int) app(CashierShiftService::class)->calculateSummary($shift)['non_cash_sales_total'];

        $this->pay($payment)->assertOk();

        $this->assertSame(0, $before);
        $this->assertSame((int) $payment->amount, (int) app(CashierShiftService::class)->calculateSummary($shift)['non_cash_sales_total']);
    }

    public function test_a_part_paid_after_its_shift_closed_keeps_the_recap(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $payment = $this->charge($split, $part);
        $closed = $this->closeShiftOf($this->splitBill($split));

        $this->pay($payment)->assertOk();

        $this->assertSame('paid', $part->fresh()->status);
        $this->assertNotNull($payment->fresh()->paid_after_close_at);
        $this->assertSame((int) $closed->non_cash_sales_total, (int) $closed->fresh()->non_cash_sales_total);
        $this->assertTrue(AuditLog::where('event', 'bill_payment.paid_after_close')->where('auditable_id', $payment->id)->exists());
    }

    public function test_an_unknown_part_id_or_the_wrong_provider_writes_nothing(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $payment = $this->charge($split, $this->partAt($split), 'midtrans');

        $this->notify('midtrans', 'BP999999', 'paid', (int) $payment->amount)->assertNotFound();
        $this->notify('xendit', 'BP'.$payment->id, 'paid', (int) $payment->amount)->assertNotFound();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_an_invalid_signature_writes_nothing(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $payment = $this->charge($split, $this->partAt($split));

        $this->postJson(route('webhooks.midtrans'), [
            'order_id' => 'BP'.$payment->id, 'status_code' => '200', 'gross_amount' => $payment->amount.'.00',
            'transaction_status' => 'settlement', 'transaction_id' => 'x', 'signature_key' => 'wrong',
        ])->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, BillPaymentAllocation::count());
    }
}
