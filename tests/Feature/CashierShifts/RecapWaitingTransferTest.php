<?php

namespace Tests\Feature\CashierShifts;

use App\Models\AuditLog;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\TransactionPaymentRetryService;
use App\Services\TransactionTenderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #529 BR-1, BR-2: a single bank transfer counts like a gateway sale — nothing until it is confirmed, then the amount
 * owed — and a shift already closed keeps the recap it closed with.
 */
class RecapWaitingTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private CashierShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashier = User::factory()->create();
        $this->shift = $this->openShiftFor($this->cashier);
    }

    public function test_a_waiting_transfer_counts_zero_in_non_cash_sales(): void
    {
        $this->sale($this->shift, 'bank_transfer', 'pending', 20000);

        $this->assertSame(0, $this->recap($this->shift));
    }

    public function test_a_confirmed_transfer_counts_in_the_shift_that_confirmed_it(): void
    {
        $sale = $this->sale($this->shift, 'bank_transfer', 'pending', 20000);

        app(TransactionTenderService::class)->confirmTransfer($sale);

        $this->assertSame(20000, $this->recap($this->shift));
    }

    // BR-3 (#507): the bank may show more than the sale still owes after a return recorded while it waited. Only the
    // excess is flagged for refund and comes off the recap, so non-cash holds the owed 15.000, not the 20.000 received.
    public function test_an_excess_received_on_confirm_is_flagged_and_off_the_recap(): void
    {
        $sale = $this->sale($this->shift, 'bank_transfer', 'pending', 20000);
        $this->completedReturn($sale, 5000); // completed while it waited, so it refunded nothing

        app(TransactionTenderService::class)->confirmTransfer($sale->fresh(), 20000);

        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame(20000, (int) $sale->transfer_received_amount);
        $this->assertSame(5000, (int) $sale->overpaid_amount);
        $this->assertSame(1, AuditLog::where('event', 'payment.overpaid_after_return')->count());
        $this->assertSame(15000, $this->recap($this->shift));
    }

    /** @return array<string, array<int, string>> */
    public static function waitingStates(): array
    {
        return ['waiting' => ['pending'], 'failed' => ['failed'], 'expired' => ['expired'], 'unapproved' => ['pending_approval']];
    }

    #[DataProvider('waitingStates')]
    public function test_failed_expired_and_unapproved_transfers_count_zero(string $status): void
    {
        $this->sale($this->shift, 'bank_transfer', $status, 20000);

        $this->assertSame(0, $this->recap($this->shift));
    }

    public function test_a_waiting_transfer_confirmed_after_its_shift_closed_is_marked_and_not_counted(): void
    {
        $sale = $this->sale($this->shift, 'bank_transfer', 'pending', 20000);
        // A completed return keeps the sale out of the close's auto-cancel, so the waiting transfer survives the close.
        $this->completedReturn($sale, 5000);

        app(CashierShiftService::class)->closeShift($this->shift, $this->cashier, 100000);
        $this->assertSame(0, (int) $this->shift->fresh()->non_cash_sales_total);

        app(TransactionTenderService::class)->confirmTransfer($sale->fresh());

        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertNotNull($sale->paid_after_close_at);
        $this->assertSame($this->shift->id, AuditLog::where('event', 'payment.paid_after_close')->sole()->meta['shift_id']);
        // BR-2: the closed recap keeps the totals it closed with.
        $this->assertSame(0, (int) $this->shift->fresh()->non_cash_sales_total);
    }

    // A failed transfer that never arrived was counted by an old release; its shift closes, and the cashier retries it
    // in cash on the next shift. The retry pays it, so the closed recap lacks it: flagged for its amount (#529 TC-3).
    public function test_a_failed_transfer_retried_in_cash_after_the_close_is_flagged_and_counts_in_the_paying_shift(): void
    {
        $sale = $this->sale($this->shift, 'bank_transfer', 'failed', 20000);
        // A line, so the return below is partial (a return of nothing at all reads as fully returned and blocks a retry).
        $sale->details()->create(['product_id' => $this->product()->id, 'qty' => 2, 'price' => 10000]);
        $this->completedReturn($sale, 0); // keeps the close from cancelling it as an unpaid pay-now sale
        app(CashierShiftService::class)->closeShift($this->shift, $this->cashier, 100000);

        $paying = $this->openShiftFor($this->cashier);
        app(TransactionPaymentRetryService::class)->retry($sale->fresh(), $this->cashier, [
            'payment_method' => 'cash',
            'cash_amount' => 20000,
        ]);

        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame($paying->id, $sale->cashier_shift_id);
        $this->assertNotNull($sale->paid_after_close_at);
        $this->assertSame(20000, (int) $sale->paid_after_close_amount);
        $this->assertSame($this->shift->id, AuditLog::where('event', 'payment.paid_after_close')->sole()->meta['shift_id']);
        // The closed recap is the snapshot it closed with, and the cash counts in the shift that took it.
        $this->assertSame(0, (int) $this->shift->fresh()->non_cash_sales_total);
        $this->assertSame(20000, app(CashierShiftService::class)->calculateSummary($paying)['cash_sales_total']);
    }

    public function test_another_shifts_waiting_transfer_is_not_in_this_recap(): void
    {
        $this->sale($this->openShiftFor(User::factory()->create()), 'bank_transfer', 'pending', 30000);

        $this->assertSame(0, $this->recap($this->shift));
    }

    /** @return array<string, array<int, string>> */
    public static function awaitingMethods(): array
    {
        return ['Midtrans' => ['midtrans'], 'Xendit' => ['xendit'], 'QRIS' => ['qris'], 'bank transfer' => ['bank_transfer']];
    }

    /** TC-1: one list of methods that await money drives both the live recap and the closed-recap rule. */
    #[DataProvider('awaitingMethods')]
    public function test_one_list_drives_both_the_live_recap_and_the_closed_recap_rule(string $method): void
    {
        $waiting = $this->sale($this->shift, $method, 'pending', 20000);

        $this->assertSame(0, $this->recap($this->shift)); // the open recap takes no money that has not arrived
        $this->assertFalse(CashierShiftService::countedInClosedRecap($waiting)); // so a payment after close is flagged
    }

    public function test_a_cash_sale_is_still_counted_by_its_method(): void
    {
        $cash = $this->sale($this->shift, 'cash', 'paid', 20000);

        $this->assertTrue(CashierShiftService::countedInClosedRecap($cash));
    }

    /** A plain product for the one sale that needs a line; tax_rate 0, as the suite's products are. */
    private function product(): Product
    {
        $category = Category::create(['name' => 'Kategori Test', 'image' => '', 'description' => '']);

        return Product::create([
            'title' => 'Produk Retry', 'barcode' => 'RETRY-'.Str::upper(Str::random(6)), 'sku' => 'SKU-'.Str::random(6),
            'image' => '', 'description' => '', 'buy_price' => 10000, 'sell_price' => 10000, 'stock' => 10,
            'category_id' => $category->id, 'tax_type' => 'exclusive', 'tax_rate' => 0,
            'min_stock' => 0, 'max_stock' => 100, 'is_composite' => false,
        ]);
    }

    private function openShiftFor(User $cashier): CashierShift
    {
        return app(CashierShiftService::class)->openShift($cashier, $cashier, 100000);
    }

    private function sale(CashierShift $shift, string $method, string $status, int $total): Transaction
    {
        return Transaction::create([
            'cashier_id' => $shift->user_id,
            'cashier_shift_id' => $shift->id,
            'invoice' => 'TRX-'.Str::upper(Str::random(8)),
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'grand_total' => $total,
            'payment_method' => $method,
            'payment_status' => $status,
        ]);
    }

    private function completedReturn(Transaction $sale, int $amount): SalesReturn
    {
        return SalesReturn::create([
            'code' => 'SR-'.Str::upper(Str::random(6)),
            'transaction_id' => $sale->id,
            'cashier_id' => $this->cashier->id,
            'status' => 'completed',
            'return_type' => 'refund_cash',
            'refund_amount' => 0,
            'credited_amount' => 0,
            'total_return_amount' => $amount,
            'completed_at' => now(),
        ]);
    }

    private function recap(CashierShift $shift): int
    {
        return app(CashierShiftService::class)->calculateSummary($shift)['non_cash_sales_total'];
    }
}
