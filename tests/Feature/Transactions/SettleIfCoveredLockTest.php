<?php

namespace Tests\Feature\Transactions;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Services\CashierShiftService;
use App\Services\TransactionTenderService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * #726: a return takes a read snapshot before it locks the sale. A transfer confirmed while it waits for that lock is
 * seen only by a locking read, so the "does the money received cover the sale" decision must use one.
 */
class SettleIfCoveredLockTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['sales-returns-create', 'sales-returns-complete', 'transactions-confirm-payment', 'transactions-access']);
    }

    /** TC-1: 20000 of 25000 is in, and a 10000 return covers the rest with 5000 to spare. */
    public function test_a_covering_return_reads_the_tenders_with_a_lock(): void
    {
        $sale = $this->sale(['payment_method' => 'split', 'cash' => 10000]);
        $sale->tenders()->create(['method' => 'cash', 'amount' => 10000, 'cash_received' => 10000, 'payment_status' => TransactionTender::STATUS_PAID]);
        $sale->tenders()->create(['method' => 'bank_transfer', 'amount' => 15000, 'payment_status' => TransactionTender::STATUS_PENDING, 'bank_account_id' => $sale->bank_account_id]);
        $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.confirm-payment', $sale), ['received_amount' => 10000])->assertSessionHasNoErrors();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });
        $this->returnFromBill($sale, $this->flagged);

        $this->assertSettled($sale, 5000);

        // SQLite compiles no lock clause; CI's MySQL job does.
        if (DB::getDriverName() === 'mysql') {
            $saleLock = array_key_first(array_filter($queries, fn (string $sql) => preg_match('/^select \* from `transactions` .*for update/', $sql) === 1));
            $this->assertNotNull($saleLock, 'the return locks the sale');
            $lockedTenderReads = array_filter(
                array_slice($queries, $saleLock + 1),
                fn (string $sql) => str_contains($sql, 'from `transaction_tenders`') && str_contains($sql, 'for update'),
            );
            // One for the decision, one for the excess.
            $this->assertGreaterThanOrEqual(2, count($lockedTenderReads));
        }
    }

    /** TC-2: a confirm that turned the transfer into a split while the return waited shows on the locked row only. */
    public function test_the_split_test_reads_the_locked_row(): void
    {
        $sale = $this->sale(['payment_status' => 'unpaid']);
        $sale->tenders()->create(['method' => 'bank_transfer', 'amount' => 20000, 'payment_status' => TransactionTender::STATUS_PAID, 'bank_account_id' => $sale->bank_account_id]);
        $this->returnFromBill($sale, $this->flagged);
        $this->assertSame('unpaid', $sale->fresh()->payment_status);

        $locked = $sale->fresh();
        $locked->payment_method = 'split';
        DB::transaction(fn () => app(TransactionTenderService::class)->settleIfCovered($locked));

        $this->assertSettled($sale, 5000);
    }

    /**
     * A 25000 sale (5000 + 2 x 10000) waiting for its transfer.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function sale(array $attributes): Transaction
    {
        $shift = app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        $account = BankAccount::create(['bank_name' => 'BCA', 'account_number' => '123', 'account_name' => 'Toko', 'is_active' => true, 'sort_order' => 0]);
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'cashier_shift_id' => $shift->id, 'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-POS', 'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => 25000,
            'payment_method' => 'bank_transfer', 'payment_status' => 'pending', 'bank_account_id' => $account->id,
            ...$attributes,
        ]);
        $sale->details()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => 5000]);
        $sale->details()->create(['product_id' => $this->flagged->id, 'qty' => 2, 'price' => 20000]);

        return $sale;
    }

    private function assertSettled(Transaction $sale, int $excess): void
    {
        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame($excess, (int) $sale->overpaid_amount);
        $this->assertSame('return', AuditLog::where('event', 'payment.overpaid_after_return')->sole()->meta['source']);
    }
}
