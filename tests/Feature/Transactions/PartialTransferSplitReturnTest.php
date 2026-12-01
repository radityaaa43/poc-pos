<?php

namespace Tests\Feature\Transactions;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\CashierShift;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Services\CashierShiftService;
use App\Services\ShiftCloseBlockerService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * #647: a transfer received short on a split sale or on a sale with a return (25000: 5000 + 2 x 10000). The expected
 * figures are what is in the bank and the drawer, and what is still owed.
 */
class PartialTransferSplitReturnTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['sales-returns-create', 'sales-returns-complete', 'transactions-confirm-payment', 'transactions-access']);
        $this->cashier->update(['locale' => 'id']);
        app()->setLocale('id');
    }

    /** BR-1, TC-1: cash 10000 is in, 10000 of the 15000 transfer arrives. */
    public function test_a_short_transfer_part_leaves_the_other_parts_untouched(): void
    {
        $sale = $this->splitSale();
        $cash = $sale->tenders()->where('method', 'cash')->sole()->getAttributes();

        $this->confirm($sale, 10000)->assertSessionHas('success', "Pembayaran sebagian untuk invoice {$sale->invoice} dicatat: Rp 10.000 dari Rp 15.000. Sisa Rp 5.000 ditagih dengan Bayar selisih.");

        $sale->refresh();
        $this->assertSame(['split', 'unpaid'], [$sale->payment_method, $sale->payment_status]);
        $this->assertSame(5000, $sale->unpaidAmount());
        $this->assertSame($cash, $sale->tenders()->where('method', 'cash')->sole()->getAttributes());
        $transfer = $sale->tenders()->where('method', 'bank_transfer')->sole();
        $this->assertSame([10000, 'paid'], [(int) $transfer->amount, $transfer->payment_status]);
        $this->assertSame([10000, 10000], $this->received($sale));
    }

    /** A full transfer part is not short while another part still waits. */
    public function test_a_full_transfer_part_beside_a_waiting_part_is_not_short(): void
    {
        $sale = $this->splitSale(second: 'qris');

        $this->confirm($sale, 15000)->assertSessionHas('success', "Pembayaran untuk invoice {$sale->invoice} berhasil dikonfirmasi.");

        $this->assertSame('pending', $sale->fresh()->payment_status);
        $this->assertFalse(AuditLog::where('event', 'transaction.payment_confirmed')->sole()->meta['short']);
    }

    /** TC-3: the gateway part paying later does not make a short sale paid, and flags nothing. */
    public function test_a_gateway_part_after_a_short_transfer_part_keeps_the_sale_unpaid(): void
    {
        $this->useGateway('midtrans');
        $sale = $this->splitSale(second: 'qris');
        $this->confirm($sale, 10000);
        $orderId = $sale->tenders()->where('method', 'qris')->sole()->setRelation('transaction', $sale->fresh())->order_reference;

        $this->notify('midtrans', $orderId, 'paid', 10000)->assertOk();

        $sale->refresh();
        $this->assertSame('unpaid', $sale->payment_status);
        $this->assertSame(5000, $sale->unpaidAmount());
        $this->assertSame(0, (int) $sale->overpaid_amount);
        $this->assertSame(0, AuditLog::where('event', 'payment.overpaid_after_return')->count());
    }

    /** BR-2, TC-2: after a 5000 return the sale owes 20000; 12000 arrives and 8000 is collected. */
    public function test_a_returned_sale_confirmed_short_collects_the_rest_after_returns(): void
    {
        $sale = $this->transferSale();
        $this->returnFromBill($sale, $this->plain);
        // The dialog's short hint measures against what the sale owes after the return, not the 25000 asked.
        $this->withoutVite()->actingAs($this->cashier)->get(route('transactions.print', $sale->invoice))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transaction.transfer_short_below', 20000)
                ->where('transaction.transfer_due', 25000));

        $this->confirm($sale, 12000)->assertSessionHas('success');

        $sale->refresh();
        $this->assertSame(['split', 'unpaid'], [$sale->payment_method, $sale->payment_status]);
        $this->assertSame(8000, $sale->unpaidAmount());
        // The receipt's Sisa tagihan is that rest, not the 20000 left after the return.
        $this->assertSame(8000, $sale->reducedAmountDue());
        $this->assertSame([$sale->id], app(ShiftCloseBlockerService::class)->blockersFor($this->shiftOf($sale))['splits']->modelKeys());
        $this->assertFalse(Transaction::unpaidPayNow()->whereKey($sale->id)->exists());

        $this->actingAs($this->cashier)
            ->post(route('transactions.retry-payment', $sale), ['payment_method' => 'cash', 'cash_amount' => 8000])
            ->assertSessionHasNoErrors();

        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertSame([8000, 12000], $this->received($sale));
    }

    /** A returned sale keeps the close's auto-cancel off while it has no money received. */
    public function test_an_unpaid_returned_sale_is_still_not_cancelled_by_a_close(): void
    {
        $sale = $this->transferSale();
        $this->returnFromBill($sale, $this->plain);

        $this->assertFalse(Transaction::unpaidPayNow()->whereKey($sale->id)->exists());
    }

    /** BR-3, TC-4: 15000 received, then returns bring the sale to 15000: paid, nothing in excess. */
    public function test_a_return_that_leaves_exactly_the_received_money_settles_the_sale(): void
    {
        $sale = $this->transferSale();
        $this->confirm($sale, 15000);

        $this->returnFromBill($sale, $this->flagged);

        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame(0, (int) $sale->overpaid_amount);
    }

    /** BR-3, TC-4: 15000 received, the sale falls to 5000: paid, 10000 to refund by hand. */
    public function test_a_return_below_the_received_money_settles_the_sale_and_flags_the_excess(): void
    {
        $sale = $this->transferSale();
        $this->confirm($sale, 15000);

        $this->returnFromBill($sale, $this->flagged, 2);

        $this->assertFlagged($sale, 10000);
    }

    /** TC-4: the API's completion settles it too. */
    public function test_a_return_completed_over_the_api_settles_the_covered_sale(): void
    {
        $sale = $this->transferSale();
        $this->confirm($sale, 15000);
        $this->actingAs($this->cashier)->post(route('sales-returns.store', $sale), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $sale->details()->where('product_id', $this->flagged->id)->sole()->id,
                'qty_return' => 2, 'return_reason' => 'Batal', 'restock_to_inventory' => false,
            ]],
        ])->assertSessionHasNoErrors();

        Sanctum::actingAs($this->cashier, ['*']);
        $this->postJson('/api/v1/sales-returns/'.SalesReturn::latest('id')->value('id').'/complete')->assertOk();

        $this->assertFlagged($sale, 10000);
    }

    public function test_a_return_that_does_not_cover_the_sale_leaves_it_unpaid(): void
    {
        $sale = $this->transferSale();
        $this->confirm($sale, 10000);

        $this->returnFromBill($sale, $this->plain);

        $this->assertSame('unpaid', $sale->fresh()->payment_status);
        $this->assertSame(10000, $sale->fresh()->unpaidAmount());
    }

    private function transferSale(): Transaction
    {
        $shift = app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'cashier_shift_id' => $shift->id, 'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-POS', 'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => self::TOTAL,
            'payment_method' => 'bank_transfer', 'payment_status' => 'pending', 'bank_account_id' => $this->bankAccount()->id,
        ]);
        $sale->details()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => 5000]);
        $sale->details()->create(['product_id' => $this->flagged->id, 'qty' => 2, 'price' => 20000]);

        return $sale;
    }

    /** 10000 paid in cash, a 15000 transfer waiting; with `$second` the cash part is a waiting gateway part instead. */
    private function splitSale(?string $second = null): Transaction
    {
        $sale = $this->transferSale();
        $sale->update(['payment_method' => 'split', 'cash' => $second ? 0 : 10000]);
        $sale->tenders()->create($second
            ? ['method' => $second, 'amount' => 10000, 'payment_status' => TransactionTender::STATUS_PENDING, 'payment_reference' => 'ref-1']
            : ['method' => 'cash', 'amount' => 10000, 'cash_received' => 10000, 'payment_status' => TransactionTender::STATUS_PAID]);
        $sale->tenders()->create(['method' => 'bank_transfer', 'amount' => 15000, 'payment_status' => 'pending', 'bank_account_id' => $sale->bank_account_id]);

        return $sale;
    }

    private function bankAccount(): BankAccount
    {
        return BankAccount::firstOrCreate(['account_number' => '123'], ['bank_name' => 'BCA', 'account_name' => 'Toko', 'is_active' => true, 'sort_order' => 0]);
    }

    private function confirm(Transaction $sale, int $received)
    {
        return $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.confirm-payment', $sale), ['received_amount' => $received]);
    }

    private function shiftOf(Transaction $sale): CashierShift
    {
        return CashierShift::findOrFail($sale->cashier_shift_id);
    }

    /** @return array{int, int} cash and non-cash sales the sale's shift counts */
    private function received(Transaction $sale): array
    {
        $summary = app(CashierShiftService::class)->calculateSummary($this->shiftOf($sale));

        return [(int) $summary['cash_sales_total'], (int) $summary['non_cash_sales_total']];
    }

    private function assertFlagged(Transaction $sale, int $excess): void
    {
        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame($excess, (int) $sale->overpaid_amount);
        $this->assertNotNull($sale->late_superseded_payment_at);
        $this->assertSame('return', AuditLog::where('event', 'payment.overpaid_after_return')->sole()->meta['source']);
    }
}
