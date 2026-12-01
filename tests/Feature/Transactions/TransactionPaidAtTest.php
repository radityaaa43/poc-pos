<?php

namespace Tests\Feature\Transactions;

use App\Models\BankAccount;
use App\Models\CashierShift;
use App\Models\DiningTable;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\TransactionTenderService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * #690: `transactions.paid_at` is the day the money arrived, which the payment-fee line counts by. Every path that
 * makes a sale paid sets it, once.
 */
class TransactionPaidAtTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    private const SOLD = '2026-11-28 10:00:00';

    private const PAID = '2026-11-30 15:30:00';

    private CashierShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['transactions-access', 'transactions-confirm-payment']);
        Carbon::setTestNow(self::SOLD);
        $this->shift = app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        $this->actingAs($this->cashier);
    }

    public function test_a_cash_checkout_is_paid_when_it_is_made(): void
    {
        $this->warehouse->products()->attach($this->plain->id, ['stock' => 10]);
        $this->post(route('transactions.addToCart'), ['product_id' => $this->plain->id, 'qty' => 1])->assertSessionHasNoErrors();

        $sale = app(CheckoutService::class)->execute(new CheckoutContext(
            userId: $this->cashier->id, customer: null, voucher: null, manualDiscount: 0, shippingCost: 0,
            requestedRedeemPoints: 0, isPayLater: false, dueDate: null, orderType: null, note: null, customerNpwp: null,
            isCashPayment: true, cashAmount: 5000, paymentGateway: null, useTenders: false, tenderInput: [],
            outlet: null, bankAccountId: null,
        ))->transaction->fresh();

        $this->assertSame('paid', $sale->payment_status);
        $this->assertPaidAt(self::SOLD, $sale);
    }

    public function test_a_sale_that_is_not_paid_has_no_date(): void
    {
        $this->assertNull($this->sale('qris', 'pending')->fresh()->paid_at);
        $this->assertNull($this->sale('qris', 'failed')->fresh()->paid_at);
    }

    public function test_a_confirmed_transfer_is_paid_the_day_it_is_confirmed(): void
    {
        $account = BankAccount::create(['bank_name' => 'BCA', 'account_number' => '123', 'account_name' => 'Toko', 'is_active' => true, 'sort_order' => 0]);
        $sale = $this->sale('bank_transfer', 'pending', ['bank_account_id' => $account->id]);
        Carbon::setTestNow(self::PAID);

        app(TransactionTenderService::class)->confirmTransfer($sale);

        $this->assertPaidAt(self::PAID, $sale);
    }

    public function test_a_gateway_webhook_dates_the_sale_the_day_it_arrives(): void
    {
        $this->useGateway('midtrans');
        $sale = $this->sale('qris', 'pending', ['payment_reference' => 'ref-1']);
        Carbon::setTestNow(self::PAID);

        $this->notify('midtrans', $sale->invoice, 'paid', self::TOTAL)->assertOk();

        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertPaidAt(self::PAID, $sale);
    }

    public function test_a_retried_payment_is_dated_by_the_retry(): void
    {
        $sale = $this->sale('qris', 'failed');
        Carbon::setTestNow(self::PAID);

        $this->post(route('transactions.retry-payment', $sale), ['payment_method' => 'cash', 'cash_amount' => self::TOTAL])
            ->assertSessionHasNoErrors();

        $this->assertPaidAt(self::PAID, $sale);
    }

    public function test_the_collected_rest_dates_the_sale_when_it_is_complete(): void
    {
        $sale = $this->sale('split', 'failed');
        $sale->tenders()->create(['method' => 'cash', 'amount' => 10000, 'cash_received' => 10000, 'payment_status' => 'paid']);
        $sale->tenders()->create(['method' => 'qris', 'amount' => 15000, 'payment_status' => 'failed']);
        Carbon::setTestNow(self::PAID);

        $this->post(route('transactions.retry-payment', $sale), ['payment_method' => 'cash', 'cash_amount' => 15000])
            ->assertSessionHasNoErrors();

        $this->assertPaidAt(self::PAID, $sale);
    }

    public function test_a_pay_later_bill_is_dated_by_its_settlement(): void
    {
        $sale = $this->sale('pay_later', 'unpaid', ['is_pay_later' => true]);
        Carbon::setTestNow(self::PAID);

        $this->post(route('transactions.settle', $sale), [
            'tenders' => [['method' => 'cash', 'amount' => self::TOTAL, 'cash_received' => self::TOTAL]],
        ])->assertSessionHasNoErrors();

        $this->assertPaidAt(self::PAID, $sale);
    }

    /** A cash sale waiting for a discount approval keeps the day its cash was taken. */
    public function test_a_later_change_back_to_paid_never_moves_the_date(): void
    {
        $sale = $this->sale('cash', 'paid');
        $sale->update(['payment_status' => 'pending_approval']);
        Carbon::setTestNow(self::PAID);

        $sale->update(['payment_status' => 'paid']);

        $this->assertPaidAt(self::SOLD, $sale);
    }

    /** #690 BR-1: money that arrives after its own charge failed counts the day it arrived. */
    public function test_a_late_webhook_dates_a_failed_sale_the_day_the_money_arrives(): void
    {
        $this->useGateway('midtrans');
        $sale = $this->sale('qris', 'failed', ['payment_reference' => 'ref-1']);
        Carbon::setTestNow(self::PAID);

        $this->notify('midtrans', $sale->invoice, 'paid', self::TOTAL)->assertOk();

        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertPaidAt(self::PAID, $sale);
    }

    public function test_table_bills_paid_together_are_dated_by_that_payment(): void
    {
        $this->cashier->givePermissionTo(['dine-orders-access', 'dine-orders-process']);
        $first = $this->acceptedOrder();
        $this->table = DiningTable::create(['name' => 'Meja 8', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
        $second = $this->acceptedOrder();
        Carbon::setTestNow(self::PAID);

        $this->post(route('dine.table-bill.pay-together', $this->table), [
            'with' => [$first->dine_table_id], 'expected_total' => 2 * self::TOTAL,
            'tenders' => [['method' => 'cash', 'amount' => 2 * self::TOTAL, 'cash_received' => 2 * self::TOTAL]],
        ])->assertSessionHasNoErrors();

        $this->assertPaidAt(self::PAID, $this->bill($first));
        $this->assertPaidAt(self::PAID, $this->bill($second));
    }

    public function test_a_paid_off_receivable_dates_the_sale(): void
    {
        $this->cashier->givePermissionTo('receivables-pay');
        [$sale, $receivable] = $this->creditSale();
        Carbon::setTestNow(self::PAID);

        $this->post(route('receivables.pay', $receivable), ['amount' => self::TOTAL, 'paid_at' => self::PAID, 'method' => 'cash'])
            ->assertSessionHasNoErrors();

        $this->assertPaidAt(self::PAID, $sale);
    }

    public function test_a_receivable_paid_off_through_the_api_dates_the_sale(): void
    {
        $this->cashier->givePermissionTo('receivables-pay');
        [$sale, $receivable] = $this->creditSale();
        Sanctum::actingAs($this->cashier, ['*']);
        Carbon::setTestNow(self::PAID);

        $this->postJson("/api/v1/receivables/{$receivable->id}/pay", ['amount' => self::TOTAL, 'paid_at' => self::PAID, 'method' => 'cash'])
            ->assertOk();

        $this->assertPaidAt(self::PAID, $sale);
    }

    public function test_the_date_is_not_mass_assignable(): void
    {
        $sale = $this->sale('qris', 'pending');

        $sale->update(['paid_at' => self::PAID]);

        $this->assertNull($sale->fresh()->paid_at);
    }

    /** @return array{0: Transaction, 1: Receivable} */
    private function creditSale(): array
    {
        $sale = $this->sale('pay_later', 'unpaid', ['is_pay_later' => true]);
        $receivable = Receivable::create([
            'transaction_id' => $sale->id, 'invoice' => $sale->invoice, 'due_date' => now()->addDays(7),
            'total' => self::TOTAL, 'paid' => 0, 'status' => 'unpaid',
        ]);

        return [$sale, $receivable];
    }

    /** @param  array<string, mixed>  $extra */
    private function sale(string $method, string $status, array $extra = []): Transaction
    {
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'cashier_shift_id' => $this->shift->id, 'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-PAID-'.uniqid(), 'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => self::TOTAL,
            'payment_method' => $method, 'payment_status' => $status, ...$extra,
        ]);
        $sale->details()->create(['product_id' => $this->plain->id, 'qty' => 5, 'price' => self::TOTAL]);

        return $sale;
    }

    private function assertPaidAt(string $expected, Transaction $sale): void
    {
        $this->assertSame($expected, $sale->fresh()->paid_at?->format('Y-m-d H:i:s'));
    }
}
