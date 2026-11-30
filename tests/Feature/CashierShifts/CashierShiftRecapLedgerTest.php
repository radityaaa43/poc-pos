<?php

namespace Tests\Feature\CashierShifts;

use App\Models\BillPayment;
use App\Models\CashierShift;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashierShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** #427 TC-6 (REQ-009 AC-10, decision 10): the split ledger counts in the shift that took it, and only there. */
class CashierShiftRecapLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private CashierShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashier = User::factory()->create();
        $this->shift = CashierShift::create([
            'user_id' => $this->cashier->id,
            'opened_by' => $this->cashier->id,
            'opened_at' => now(),
            'opening_cash' => 100000,
            'expected_cash' => 100000,
            'status' => CashierShift::STATUS_OPEN,
        ]);
    }

    private function ledgerPayment(int $amount, string $method = 'cash', string $status = BillPayment::STATUS_PAID): BillPayment
    {
        return BillPayment::create([
            'outlet_id' => null,
            'cashier_shift_id' => $this->shift->id,
            'cashier_id' => $this->cashier->id,
            'amount' => $amount,
            'method' => $method,
            'status' => $status,
            'paid_at' => $status === BillPayment::STATUS_PAID ? now() : null,
        ]);
    }

    private function billSplitSale(int $grandTotal): Transaction
    {
        return Transaction::create([
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $this->shift->id,
            'invoice' => 'TRX-'.Str::upper(Str::random(8)),
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'shipping_cost' => 0,
            'grand_total' => $grandTotal,
            'payment_method' => Transaction::METHOD_BILL_SPLIT,
            'payment_status' => 'paid',
        ]);
    }

    public function test_a_cash_part_counts_in_the_shift_cash_bucket(): void
    {
        $this->ledgerPayment(12500, method: 'cash');

        $summary = app(CashierShiftService::class)->calculateSummary($this->shift);

        $this->assertSame(12500, $summary['cash_sales_total']);
        $this->assertSame(0, $summary['non_cash_sales_total']);
        $this->assertSame(112500, $summary['expected_cash']);
    }

    public function test_a_non_cash_ledger_part_counts_in_the_non_cash_bucket(): void
    {
        // The codebase has no EDC tender yet; any non-cash ledger method lands in this bucket (#429's part).
        $this->ledgerPayment(12500, method: 'bank_transfer');

        $summary = app(CashierShiftService::class)->calculateSummary($this->shift);

        $this->assertSame(0, $summary['cash_sales_total']);
        $this->assertSame(12500, $summary['non_cash_sales_total']);
        $this->assertSame(100000, $summary['expected_cash']);
    }

    public function test_a_pending_ledger_part_does_not_count(): void
    {
        $this->ledgerPayment(12500, method: 'cash', status: BillPayment::STATUS_PENDING);

        $summary = app(CashierShiftService::class)->calculateSummary($this->shift);

        $this->assertSame(0, $summary['cash_sales_total']);
        $this->assertSame(100000, $summary['expected_cash']);
    }

    public function test_bill_split_sales_are_not_counted_in_the_transaction_sums(): void
    {
        // The sale's own grand_total counts nowhere; only its ledger payments do, so no double count.
        $this->billSplitSale(25000);
        $this->ledgerPayment(12500, method: 'cash');

        $summary = app(CashierShiftService::class)->calculateSummary($this->shift);

        $this->assertSame(12500, $summary['cash_sales_total']);
        $this->assertSame(0, $summary['non_cash_sales_total']);
        $this->assertSame(1, $summary['transactions_count']);
    }

    public function test_counted_in_closed_recap_is_false_for_bill_split(): void
    {
        $this->assertFalse(CashierShiftService::countedInClosedRecap($this->billSplitSale(25000)));
    }

    public function test_a_closed_shift_keeps_its_stored_recap(): void
    {
        $this->ledgerPayment(12500, method: 'cash');
        $closed = app(CashierShiftService::class)->closeShift($this->shift, $this->cashier, 112500);

        $this->assertSame(12500, (int) $closed->cash_sales_total);

        // A payment that lands on a closed shift (its recap is a stored snapshot) does not rewrite the stored total.
        $this->ledgerPayment(5000, method: 'cash');

        $this->assertSame(12500, (int) $closed->fresh()->cash_sales_total);
    }
}
