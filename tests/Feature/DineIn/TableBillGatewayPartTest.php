<?php

namespace Tests\Feature\DineIn;

use App\Exceptions\ShiftCloseBlockedException;
use App\Models\AuditLog;
use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\CashierShift;
use App\Services\CashierShiftService;
use App\Services\ShiftCloseBlockerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\DineIn\Concerns\MakesSplitParts;
use Tests\TestCase;

/** #429: a split part charged through the payment gateway or paid by bank transfer (REQ-009 AC-09, AC-12, BR-1..BR-4). */
class TableBillGatewayPartTest extends TestCase
{
    use MakesSplitParts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSplitParts();
    }

    private const WAITING = 'Bagian ini sedang menunggu pembayaran gateway.';

    private const WAITING_TRANSFER = 'Bagian ini sedang menunggu konfirmasi transfer.';

    public function test_a_qris_part_is_charged_its_own_amount_with_a_fifteen_minute_expiry(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);

        $payment = $this->charge($split, $part);

        $this->assertSame('pending', $payment->status);
        $this->assertSame('qris', $payment->method);
        $this->assertSame($part->id, $payment->bill_split_part_id);
        $this->assertSame((int) $part->amount, (int) $payment->amount);
        $this->assertSame('unpaid', $part->fresh()->status);
        Http::assertSent(fn ($request) => str_contains((string) $request->url(), 'midtrans')
            && ($request['transaction_details']['order_id'] ?? null) === 'BP'.$payment->id
            && (int) ($request['transaction_details']['gross_amount'] ?? 0) === (int) $part->amount
            && ($request['expiry'] ?? null) === ['unit' => 'minutes', 'duration' => 15]);
    }

    public function test_the_gateway_is_called_with_no_transaction_open(): void
    {
        $this->useGateway('midtrans', fakeHttp: false);
        $baseline = DB::transactionLevel(); // RefreshDatabase wraps every test in one transaction
        $chargeLevel = null;
        Http::fake(function () use (&$chargeLevel) {
            $chargeLevel = DB::transactionLevel();

            return Http::response(['token' => 'tok', 'redirect_url' => 'https://pay.test/midtrans'], 201);
        });

        $split = $this->split();
        $this->charge($split, $this->partAt($split));

        $this->assertSame($baseline, $chargeLevel);
    }

    public function test_a_gateway_error_leaves_the_part_unpaid_and_payable(): void
    {
        $this->useGateway('midtrans', fakeHttp: false);
        Http::fake(['*' => Http::response(['status_message' => 'down'], 500)]);
        $split = $this->split();
        $part = $this->partAt($split);

        $this->payPart($split, $part, ['method' => 'qris'])->assertSessionHasErrors('tenders');

        $payment = BillPayment::latest('id')->firstOrFail();
        $this->assertSame('failed', $payment->status);
        $this->assertSame(BillPayment::FAILURE_GATEWAY_ERROR, $payment->failure_reason);
        $this->payCash($split, $part)->assertSessionHasNoErrors();
        $this->assertSame('paid', $part->fresh()->status);
    }

    public function test_a_charge_with_nothing_to_pay_with_fails(): void
    {
        $this->useGateway('midtrans', fakeHttp: false);
        Http::fake(['*' => Http::response(['token' => 'tok'], 201)]);
        $split = $this->split();

        $this->payPart($split, $this->partAt($split), ['method' => 'qris'])->assertSessionHasErrors('tenders');

        $this->assertSame('failed', BillPayment::latest('id')->firstOrFail()->status);
    }

    public function test_a_webhook_that_beats_the_result_store_wins(): void
    {
        $this->useGateway('midtrans', fakeHttp: false);
        Http::fake(function () {
            BillPayment::latest('id')->firstOrFail()->update(['status' => BillPayment::STATUS_PAID, 'payment_reference' => 'mt-webhook']);

            return Http::response(['token' => 'tok', 'redirect_url' => 'https://pay.test/midtrans'], 201);
        });
        $split = $this->split();

        $payment = $this->charge($split, $this->partAt($split));

        $this->assertSame('paid', $payment->status);
        $this->assertSame('mt-webhook', $payment->payment_reference);
        $this->assertNull($payment->payment_url);
    }

    public function test_a_live_charge_blocks_cancelling_the_split(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $this->charge($split, $this->partAt($split));

        $this->actingAs($this->cashier)->delete(route('dine.table-bill.cancel', $split))
            ->assertSessionHasErrors('split');

        $this->assertSame(BillSplit::STATUS_OPEN, $split->fresh()->status);
    }

    public function test_a_live_charge_blocks_cash_and_a_second_charge(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $this->charge($split, $part);

        $this->payCash($split, $part)->assertSessionHasErrors(['part' => self::WAITING]);
        $this->payPart($split, $part, ['method' => 'qris'])->assertSessionHasErrors(['part' => self::WAITING]);
        $this->payPart($split, $part, $this->transferTender())->assertSessionHasErrors(['part' => self::WAITING]);

        $this->assertSame(1, BillPayment::count());
    }

    public function test_a_stale_charge_is_failed_and_a_new_attempt_starts(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $first = $this->charge($split, $part);
        $first->forceFill(['created_at' => now()->subMinutes(25)])->save();

        $second = $this->charge($split, $part);

        $this->assertSame('failed', $first->fresh()->status);
        $this->assertSame(BillPayment::FAILURE_EXPIRED, $first->fresh()->failure_reason);
        $this->assertSame(2, $second->attempt);
        $this->assertNotSame($first->orderId(), $second->orderId());
    }

    public function test_a_pending_transfer_holds_the_part_at_any_age(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $part = $this->partAt($split);
        $this->payPart($split, $part, $this->transferTender())->assertSessionHasNoErrors();
        BillPayment::latest('id')->firstOrFail()->forceFill(['created_at' => now()->subDay()])->save();

        $this->payCash($split, $part)->assertSessionHasErrors(['part' => self::WAITING_TRANSFER]);
        $this->payPart($split, $part, ['method' => 'qris'])->assertSessionHasErrors(['part' => self::WAITING_TRANSFER]);
        $this->payPart($split, $part, $this->transferTender())->assertSessionHasErrors(['part' => self::WAITING_TRANSFER]);
        $this->actingAs($this->cashier)->delete(route('dine.table-bill.cancel', $split))->assertSessionHasErrors('split');

        $this->assertSame(1, BillPayment::count());
        $this->assertSame('pending', BillPayment::firstOrFail()->status);
    }

    public function test_a_pending_transfer_holds_the_shift_close(): void
    {
        $split = $this->split();
        $other = $this->otherCashier();
        $this->payPart($split, $this->partAt($split), $this->transferTender(), $other)->assertSessionHasNoErrors();
        $shift = CashierShift::open()->where('user_id', $other->id)->sole();

        $blockers = app(ShiftCloseBlockerService::class);
        $this->assertSame(
            [['type' => 'transfer', 'order' => 'Meja 7', 'label' => '1/2', 'amount' => 12500]],
            $blockers->rows($blockers->blockersFor($shift)),
        );
        $this->expectException(ShiftCloseBlockedException::class);
        app(CashierShiftService::class)->closeShift($shift, $other, 100000);
    }

    public function test_a_transfer_is_confirmed_once_and_counts_in_the_confirming_shift(): void
    {
        $split = $this->split();
        $part = $this->partAt($split);
        $other = $this->otherCashier();
        $this->payPart($split, $part, $this->transferTender(), $other)->assertSessionHasNoErrors();
        $payment = BillPayment::latest('id')->firstOrFail();
        $this->assertSame('unpaid', $part->fresh()->status);

        $this->transferAction('confirm', $split, $part)->assertSessionHasNoErrors()->assertSessionHas('partReceipt');

        $payment->refresh();
        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $part->fresh()->status);
        $this->assertSame($this->cashier->id, $payment->confirmed_by);
        $this->assertNotNull($payment->confirmed_at);
        $confirming = CashierShift::open()->where('user_id', $this->cashier->id)->sole();
        $this->assertSame($confirming->id, $payment->cashier_shift_id);
        $this->assertSame(12500, (int) app(CashierShiftService::class)->calculateSummary($confirming)['non_cash_sales_total']);

        $this->transferAction('confirm', $split, $part)->assertSessionHasErrors('part');
    }

    public function test_a_transfer_is_never_confirmed_for_less_than_the_part(): void
    {
        $split = $this->split();
        $part = $this->partAt($split);
        $this->payPart($split, $part, $this->transferTender())->assertSessionHasNoErrors();

        $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('dine.table-bill.confirm-transfer', ['split' => $split->id, 'part' => $part->id]), ['received_amount' => (int) $part->amount - 500])
            ->assertSessionHasErrors('received_amount');

        $this->assertSame('pending', BillPayment::latest('id')->firstOrFail()->status);
        $this->assertSame('unpaid', $part->fresh()->status);
    }

    public function test_a_cashier_cancels_an_unconfirmed_transfer_so_the_part_is_payable_again(): void
    {
        $split = $this->split();
        $part = $this->partAt($split);
        $this->payPart($split, $part, $this->transferTender())->assertSessionHasNoErrors();
        $payment = BillPayment::latest('id')->firstOrFail();

        $this->transferAction('cancel', $split, $part)->assertSessionHasNoErrors();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame(BillPayment::FAILURE_CANCELLED, $payment->fresh()->failure_reason);
        $audit = AuditLog::where('event', 'bill_payment.transfer_cancelled')->sole();
        $this->assertSame($this->cashier->id, $audit->user_id);
        $this->assertSame(12500, $audit->meta['amount']);
        $this->payCash($split, $part)->assertSessionHasNoErrors();
        $this->assertSame('paid', $part->fresh()->status);
    }

    public function test_a_cashier_without_the_confirm_permission_can_neither_confirm_nor_cancel(): void
    {
        $split = $this->split();
        $part = $this->partAt($split);
        $this->payPart($split, $part, $this->transferTender())->assertSessionHasNoErrors();
        $other = $this->otherCashier(['dine-orders-process', 'dine-orders-access']);

        $this->transferAction('confirm', $split, $part, $other)->assertForbidden();
        $this->transferAction('cancel', $split, $part, $other)->assertForbidden();

        $this->assertSame('pending', BillPayment::latest('id')->firstOrFail()->status);
    }

    public function test_only_a_gateway_or_transfer_split_completed_within_the_hour_stays_on_the_page(): void
    {
        $this->useGateway('midtrans');
        $cashOnly = $this->split();
        $this->payCash($cashOnly, $this->partAt($cashOnly))->assertSessionHasNoErrors();
        $this->payCash($cashOnly, $this->partAt($cashOnly, 2))->assertSessionHasNoErrors();
        $page = fn () => $this->actingAs($this->cashier)->get(route('dine.table-bill.show', $this->table));

        $page()->assertInertia(fn (Assert $page) => $page->where('split', null));

        $split = $this->split();
        $this->payCash($split, $this->partAt($split))->assertSessionHasNoErrors();
        $payment = $this->charge($split, $this->partAt($split, 2));
        $this->notify('midtrans', 'BP'.$payment->id, 'paid', (int) $payment->amount)->assertOk();
        $this->travel(1)->minutes();

        $page()->assertInertia(fn (Assert $page) => $page->where('split.id', $split->id));

        // The next guest at this table never sees the previous guest's parts and receipts.
        $this->travel(60)->minutes();

        $page()->assertInertia(fn (Assert $page) => $page->where('split', null));
    }

    public function test_the_bill_page_keeps_the_receipt_after_the_last_gateway_part(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $this->payCash($split, $this->partAt($split))->assertSessionHasNoErrors();
        $payment = $this->charge($split, $this->partAt($split, 2));
        $this->notify('midtrans', 'BP'.$payment->id, 'paid', (int) $payment->amount)->assertOk();

        $this->actingAs($this->cashier)->get(route('dine.table-bill.show', $this->table))
            ->assertInertia(fn (Assert $page) => $page
                ->where('split.status', 'completed')
                ->where('split.parts.1.charge', null)
                ->where('split.parts.1.receipt', fn (string $text) => str_contains($text, 'QRIS')));
    }
}
