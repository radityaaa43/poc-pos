<?php

namespace Tests\Feature\DineIn;

use App\Models\BillPayment;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\DineIn\Concerns\MakesSplitParts;
use Tests\TestCase;

/**
 * #664: paying a bill completes its dine order, which locks the order and then the sale, as serving and the kitchen do.
 * So every ledger payment locks the dine order before the bill. Pay-together's order is in BillPayTogetherTest.
 */
class LedgerPaymentLockOrderTest extends TestCase
{
    use MakesSplitParts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSplitParts();
        $this->logLocks();
    }

    public function test_a_cash_part_locks_the_dine_order_before_the_bill(): void
    {
        $split = $this->split();
        $part = $this->partAt($split);

        $this->assertDineOrderFirst(fn () => $this->payCash($split, $part)->assertSessionHasNoErrors());
    }

    public function test_a_part_webhook_locks_the_dine_order_before_the_bill(): void
    {
        $this->useGateway('midtrans');
        $split = $this->split();
        $this->charge($split, $this->partAt($split), 'midtrans');
        $payment = BillPayment::latest('id')->firstOrFail();

        $this->assertDineOrderFirst(fn () => $this->notify('midtrans', 'BP'.$payment->id, 'paid', (int) $payment->amount)->assertOk());
        $this->assertSame(BillPayment::STATUS_PAID, $payment->fresh()->status);
    }

    public function test_a_transfer_confirm_locks_the_dine_order_before_the_bill(): void
    {
        $split = $this->split();
        $part = $this->partAt($split);
        $this->payPart($split, $part, $this->transferTender())->assertSessionHasNoErrors();

        $this->assertDineOrderFirst(fn () => $this->transferAction('confirm', $split, $part)->assertSessionHasNoErrors());
    }

    /** The first locking read of each table inside the payment's own transaction. */
    private function assertDineOrderFirst(callable $pay): void
    {
        $locks = [];
        DB::listen(function ($query) use (&$locks) {
            if (DB::transactionLevel() > 1 && preg_match('/^select .*? from [`"](dine_orders|transactions)[`"].*(for update|lock in share mode)/i', $query->sql, $match)) {
                $locks[] = [$match[1], $query->sql];
            }
        });

        $pay();

        $tables = array_column($locks, 0);
        $this->assertContains('dine_orders', $tables);
        $this->assertContains('transactions', $tables);
        $this->assertSame('dine_orders', $tables[0], 'a bill was locked before its dine order');
        $this->assertMatchesRegularExpression('/order by [`"]id[`"] desc/i', $locks[0][1]);
    }

    /** SQLite drops the lock clause: write it as a comment, so the query log shows which reads lock. */
    private function logLocks(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::connection()->setQueryGrammar(new class(DB::connection()) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value)
            {
                return '/* for update */';
            }
        });
    }
}
