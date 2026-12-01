<?php

namespace Tests\Feature\DineIn;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BillPayment;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillSplitService;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\ShiftCloseBlockerService;
use App\Services\TransactionSettlementService;
use Closure;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/** #663: pay several tables' bills together by bank transfer; the payment waits for its confirmation. */
class BillPayTogetherTransferTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    private const WAITING = 'Tagihan ini sedang menunggu konfirmasi transfer bayar bersama. Konfirmasi atau batalkan transfer itu dulu.';

    private BankAccount $bank;

    private DiningTable $secondTable;

    private DineOrder $first;

    private DineOrder $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDineBill();
        $this->cashier->update(['locale' => 'id']); // the test client asks for English; the messages below are Indonesian
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['dine-orders-access', 'dine-orders-process', 'transactions-confirm-payment']);
        $this->bank = BankAccount::create(['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'Toko', 'is_active' => true]);

        // 25000 on Meja 7 and 10000 on Meja 8.
        $this->first = $this->acceptedOrder();
        $this->secondTable = DiningTable::create(['name' => 'Meja 8', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
        $order = DineOrder::create([
            'dine_table_id' => $this->secondTable->id, 'cashier_id' => $this->cashier->id, 'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(), 'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 10000, 'item_count' => 1,
        ]);
        $order->items()->create(['product_id' => $this->flagged->id, 'qty' => 1, 'price' => 10000]);
        app(DineOrderService::class)->accept($order);
        $this->second = $order->fresh();
    }

    private function payTogether(array $tender): TestResponse
    {
        return $this->actingAs($this->cashier)->post(route('dine.table-bill.pay-together', $this->table), [
            'with' => [$this->secondTable->id], 'expected_total' => 35000, 'tenders' => [$tender],
        ]);
    }

    private function transferTender(): array
    {
        return ['method' => 'bank_transfer', 'amount' => 35000, 'bank_account_id' => $this->bank->id];
    }

    private function waitingTransfer(): BillPayment
    {
        $this->payTogether($this->transferTender())->assertSessionHasNoErrors();

        return BillPayment::sole();
    }

    private function decide(string $action, BillPayment $payment, array $data = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route("dine.table-bill.{$action}", $payment), $data);
    }

    private function assertBillsAre(string $status): void
    {
        foreach ([$this->first, $this->second] as $order) {
            $this->assertSame($status, $this->bill($order)->payment_status);
        }
    }

    private function assertRefusedAsWaiting(Closure $attempt): void
    {
        try {
            $attempt();
            $this->fail('The waiting transfer must refuse this.');
        } catch (ValidationException $e) {
            $this->assertSame(self::WAITING, collect($e->errors())->flatten()->first());
        }
    }

    /** TC-1 */
    public function test_a_transfer_leaves_every_bill_waiting_and_counts_no_money(): void
    {
        $this->payTogether($this->transferTender())
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Transfer dicatat. Konfirmasi setelah uang masuk.')
            ->assertSessionMissing('togetherReceipt');

        $payment = BillPayment::sole();
        $this->assertSame(BillPayment::STATUS_PENDING, $payment->status);
        $this->assertSame('bank_transfer', $payment->method);
        $this->assertSame(35000, $payment->amount);
        $this->assertSame($this->bank->id, (int) $payment->bank_account_id);
        $this->assertNull($payment->paid_at);
        $this->assertNull($payment->bill_split_part_id);
        $this->assertSame([25000, 10000], $payment->allocations()->orderBy('transaction_id')->pluck('amount')->map(fn ($amount) => (int) $amount)->all());
        $this->assertBillsAre('unpaid');
        $this->assertSame(25000, $this->bill($this->first)->owedTotal());

        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->sole();
        $this->assertSame(0, (int) app(CashierShiftService::class)->calculateSummary($shift)['non_cash_sales_total']);
    }

    public function test_a_transfer_needs_a_bank_account(): void
    {
        $this->payTogether(['method' => 'bank_transfer', 'amount' => 35000])->assertSessionHasErrors('tenders.0.bank_account_id');

        $this->assertSame(0, BillPayment::count());
    }

    /** TC-1 */
    public function test_confirm_marks_every_bill_paid_once(): void
    {
        $payment = $this->waitingTransfer();

        $this->decide('confirm-together', $payment)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Transfer dikonfirmasi. Semua tagihan lunas.')
            ->assertSessionHas('togetherReceipt', fn (string $receipt) => str_contains($receipt, 'Transfer Bank'));

        $payment->refresh();
        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->sole();
        $this->assertSame(BillPayment::STATUS_PAID, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame($this->cashier->id, (int) $payment->confirmed_by);
        $this->assertSame($shift->id, (int) $payment->cashier_shift_id);
        $this->assertBillsAre('paid');
        $this->assertSame(Transaction::METHOD_BILL_SPLIT, $this->bill($this->second)->payment_method);
        $this->assertSame(35000, (int) app(CashierShiftService::class)->calculateSummary($shift)['non_cash_sales_total']);
        $this->assertTrue(AuditLog::where('event', 'bill_payment.transfer_confirmed')->where('auditable_id', $payment->id)->exists());

        $this->decide('confirm-together', $payment)->assertSessionHasErrors('payment');
        $this->assertSame(1, BillPayment::count());
        $this->assertSame(2, $payment->allocations()->count());
    }

    public function test_a_short_transfer_is_not_confirmed(): void
    {
        $payment = $this->waitingTransfer();

        $this->decide('confirm-together', $payment, ['received_amount' => 34000])->assertSessionHasErrors('received_amount');

        $this->assertSame(BillPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertBillsAre('unpaid');
    }

    public function test_confirm_is_all_or_nothing_when_a_bill_changed(): void
    {
        $payment = $this->waitingTransfer();
        $this->bill($this->second)->update(['grand_total' => 9000]);

        $this->decide('confirm-together', $payment)->assertSessionHasErrors('payment');

        $this->assertSame(BillPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertBillsAre('unpaid');
    }

    /** TC-1 */
    public function test_cancel_reopens_the_bills(): void
    {
        $payment = $this->waitingTransfer();

        $this->decide('cancel-together', $payment)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Transfer dibatalkan. Tagihan bisa dibayar dengan metode lain.');

        $this->assertSame(BillPayment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertSame(BillPayment::FAILURE_CANCELLED, $payment->fresh()->failure_reason);
        $this->assertBillsAre('unpaid');
        $this->assertTrue(AuditLog::where('event', 'bill_payment.transfer_cancelled')->where('auditable_id', $payment->id)->exists());
        $this->decide('confirm-together', $payment)->assertSessionHasErrors('payment');

        $this->payTogether(['method' => 'cash', 'amount' => 35000, 'cash_received' => 35000])->assertSessionHasNoErrors();
        $this->assertBillsAre('paid');
    }

    /** TC-2 */
    public function test_every_other_payment_is_refused_while_it_waits(): void
    {
        $this->waitingTransfer();

        foreach ([['method' => 'cash', 'amount' => 35000, 'cash_received' => 35000], $this->transferTender()] as $tender) {
            $this->payTogether($tender)->assertSessionHasErrors(['bill' => self::WAITING]);
        }
        $this->assertRefusedAsWaiting(fn () => $this->cashierPays($this->first));
        $this->assertRefusedAsWaiting(fn () => app(BillSplitService::class)->create($this->secondTable, 2, $this->cashier));
        $this->assertRefusedAsWaiting(fn () => app(TransactionSettlementService::class)
            ->collectRest($this->bill($this->first), $this->cashier, ['payment_method' => 'cash', 'cash_amount' => 25000]));

        $this->assertSame(1, BillPayment::count());
        $this->assertBillsAre('unpaid');
    }

    /** TC-2 */
    public function test_the_guest_cannot_pay_online_while_it_waits(): void
    {
        $this->useGateway('midtrans');
        $this->waitingTransfer();

        $this->guestPays($this->first)->assertStatus(422);

        $this->assertSame('unpaid', $this->bill($this->first)->payment_status);
    }

    /** TC-2: money from an older guest attempt is flagged for a refund, never booked on top of the waiting transfer. */
    public function test_a_late_guest_payment_is_not_booked_while_it_waits(): void
    {
        $this->useGateway('midtrans');
        $this->guestPays($this->first)->assertOk();
        $invoice = $this->bill($this->first)->invoice;
        $this->notify('midtrans', "{$invoice}-r1", 'failed')->assertOk();
        $this->waitingTransfer();

        $this->notify('midtrans', "{$invoice}-r1", 'paid')->assertOk();

        $this->assertSame('failed', $this->bill($this->first)->payment_status);
        $this->assertFalse(AuditLog::where('event', 'payment.late_after_failed')->sole()->meta['booked']);
    }

    /** TC-2 */
    public function test_a_return_is_refused_while_it_waits(): void
    {
        $this->cashier->givePermissionTo(['sales-returns-access', 'sales-returns-create', 'sales-returns-complete']);
        $bill = $this->bill($this->first);
        $this->actingAs($this->cashier)->post(route('sales-returns.store', $bill), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $bill->details()->where('product_id', $this->plain->id)->sole()->id,
                'qty_return' => 1, 'return_reason' => 'Batal', 'restock_to_inventory' => false,
            ]],
        ])->assertSessionHasNoErrors();
        $this->waitingTransfer();
        $return = SalesReturn::sole();

        $this->actingAs($this->cashier)->post(route('sales-returns.complete', $return))
            ->assertSessionHasErrors(['sales_return' => self::WAITING]);

        $this->assertNotSame('completed', $return->fresh()->status);
    }

    /** TC-2 */
    public function test_the_shift_close_is_held_while_it_waits(): void
    {
        $this->waitingTransfer();
        $service = app(ShiftCloseBlockerService::class);
        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->sole();

        $rows = collect($service->rows($service->blockersFor($shift)))->where('type', 'transfer')->values()->all();

        $this->assertSame([['type' => 'transfer', 'order' => 'Meja 7, Meja 8', 'label' => null, 'amount' => 35000]], $rows);
    }

    /** TC-3 */
    public function test_confirm_and_cancel_need_the_permission_and_a_recent_password(): void
    {
        $payment = $this->waitingTransfer();
        $processOnly = User::factory()->create();
        $processOnly->givePermissionTo('dine-orders-process');

        foreach (['confirm-together', 'cancel-together'] as $action) {
            $this->decide($action, $payment, user: $processOnly)->assertForbidden();
            $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => 0])
                ->post(route("dine.table-bill.{$action}", $payment))
                ->assertRedirect(route('password.confirm'));
        }

        $this->assertSame(BillPayment::STATUS_PENDING, $payment->fresh()->status);
    }

    /** The one lock order (#638): shift, dine orders, bills, then the payment row. */
    public function test_confirm_locks_shift_then_orders_then_bills_then_the_payment(): void
    {
        $payment = $this->waitingTransfer();
        $seen = [];
        DB::listen(function ($query) use (&$seen) {
            if (DB::transactionLevel() > 1 && preg_match('/^select .*? from ["`]?(cashier_shifts|dine_orders|transactions|bill_payments)["`]?/i', $query->sql, $match)) {
                $seen[] = $match[1];
            }
        });

        $this->decide('confirm-together', $payment)->assertSessionHasNoErrors();

        $this->assertSame(['cashier_shifts', 'dine_orders', 'transactions', 'bill_payments'], array_slice(array_values(array_unique($seen)), 0, 4));
    }
}
