<?php

namespace Tests\Feature\DineIn;

use App\Models\BillPaymentAllocation;
use App\Models\BillSplit;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Transaction;
use App\Services\DineOrderService;
use App\Services\KitchenItemService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * #638: every path that locks more than one order or sale of an add-on group takes them newest first, the direction
 * accept and add-on payment already use, so two of them cannot deadlock. One table holds a bill and two add-ons.
 */
class AddOnGroupLockOrderTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    private const GROUP_TOTAL = self::TOTAL + 20000;

    private DineOrder $root;

    private DineOrder $first;

    private DineOrder $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['dine-orders-access', 'dine-orders-process', 'dine-orders-move']);
        $this->logLocks();

        // Unrelated sales first, so an order's id never equals its sale's id (A2: only() matches a model's own key).
        foreach (range(1, 3) as $n) {
            Transaction::create([
                'cashier_id' => $this->cashier->id, 'invoice' => "TRX-OTHER-{$n}", 'cash' => 0, 'change' => 0,
                'discount' => 0, 'grand_total' => 1000, 'payment_method' => 'cash', 'payment_status' => 'paid',
            ]);
        }

        $this->root = $this->acceptedOrder();
        $this->first = $this->accept($this->addOnTo($this->root));
        $this->second = $this->accept($this->addOnTo($this->root));
        $this->assertNotSame($this->root->id, $this->root->transaction_id);
    }

    public function test_accepting_an_add_on_locks_the_referenced_sale_before_its_root(): void
    {
        $pending = $this->addOnTo($this->first);

        $locks = array_filter(
            $this->selectsDuring(fn () => $this->accept($pending)),
            fn (array $read) => $read['locks'] && $read['table'] === 'transactions',
        );
        $ids = array_values(array_map(fn (array $read) => (int) $read['bindings'][0], $locks));

        $this->assertSame([$this->first->transaction_id, $this->root->transaction_id], array_values(array_unique($ids)));
    }

    public function test_split_part_payment_and_cancel_lock_the_group_newest_first(): void
    {
        $this->assertNewestFirst('create', fn () => $this->actingAs($this->cashier)
            ->post(route('dine.table-bill.split', $this->table), ['type' => BillSplit::TYPE_EQUAL, 'parts' => 2])
            ->assertSessionHasNoErrors());

        $split = BillSplit::sole();
        $part = $split->parts()->where('position', 1)->sole();

        $this->assertNewestFirst('payPart', fn () => $this->actingAs($this->cashier)
            ->post(route('dine.table-bill.pay-part', ['split' => $split->id, 'part' => $part->id]), [
                'tenders' => [['method' => 'cash', 'amount' => $part->amount, 'cash_received' => $part->amount]],
            ])->assertSessionHasNoErrors());

        $this->assertNewestFirst('cancel', fn () => $this->actingAs($this->cashier)
            ->delete(route('dine.table-bill.cancel', $split))->assertSessionHasNoErrors());
    }

    /** TC-7: the lock order is not the business order. A part smaller than the table's total pays the oldest bill. */
    public function test_a_part_payment_still_settles_the_oldest_bill_first(): void
    {
        $this->actingAs($this->cashier)
            ->post(route('dine.table-bill.split', $this->table), ['type' => BillSplit::TYPE_EQUAL, 'parts' => 2])
            ->assertSessionHasNoErrors();
        $split = BillSplit::sole();
        $sales = [$this->root->transaction_id, $this->first->transaction_id, $this->second->transaction_id];

        $this->assertSame($sales, $split->billSplitTransactions()->orderBy('id')->pluck('transaction_id')->all());

        // Half of 45000 is 22500, less than the oldest bill's 25000.
        $part = $split->parts()->where('position', 1)->sole();
        $this->actingAs($this->cashier)
            ->post(route('dine.table-bill.pay-part', ['split' => $split->id, 'part' => $part->id]), [
                'tenders' => [['method' => 'cash', 'amount' => 22500, 'cash_received' => 22500]],
            ])->assertSessionHasNoErrors();

        $this->assertSame(
            [[$this->root->transaction_id, 22500]],
            BillPaymentAllocation::orderBy('id')->get()->map(fn ($row) => [$row->transaction_id, (int) $row->amount])->all(),
        );
    }

    public function test_pay_together_locks_the_group_newest_first_and_pays_oldest_first(): void
    {
        $other = DiningTable::create(['name' => 'Meja 8', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
        $neighbour = $this->accept($this->orderOn($other));
        $total = self::GROUP_TOTAL + 10000;

        $this->assertNewestFirst('payBills', fn () => $this->actingAs($this->cashier)
            ->post(route('dine.table-bill.pay-together', $this->table), [
                'with' => [$other->id], 'expected_total' => $total,
                'tenders' => [['method' => 'cash', 'amount' => $total, 'cash_received' => $total]],
            ])->assertSessionHasNoErrors());

        $this->assertSame(
            [$this->root->transaction_id, $this->first->transaction_id, $this->second->transaction_id, $neighbour->transaction_id],
            BillPaymentAllocation::orderBy('id')->pluck('transaction_id')->all(),
        );
    }

    /** TC-4: the move reads nothing plainly before its last row lock. */
    public function test_move_locks_the_group_newest_first_before_any_plain_read(): void
    {
        $target = DiningTable::create(['name' => 'Meja 8', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);

        $reads = $this->assertNewestFirst('move', fn () => $this->actingAs($this->cashier)
            ->post(route('dine-orders.move', $this->root), [
                'table_id' => $target->id, 'from_table_id' => $this->table->id,
            ])->assertSessionHasNoErrors());

        $locks = array_column($reads, 'locks');
        $firstPlain = array_search(false, $locks, true);
        $this->assertIsInt($firstPlain);
        $this->assertSame([], array_filter(array_slice($locks, $firstPlain)), 'a lock was taken after a plain read');
        $this->assertSame($target->id, $this->second->fresh()->dine_table_id);
    }

    /**
     * TC-6: the kitchen taps and a shift close take the group the same way, by the order's own id: a POS add-on can
     * carry an older sale than its root's, so ordering by the sale would cross a move.
     */
    public function test_kitchen_hand_over_and_shift_close_lock_the_group_newest_first(): void
    {
        $this->actingAs($this->cashier);
        $sale = Transaction::findOrFail($this->root->transaction_id);
        $this->crossSales($this->root, $this->second);

        $paths = [
            'kitchen' => fn () => app(KitchenItemService::class)->allReadyOrderGroup($sale, $this->cashier),
            'close' => fn () => $this->closeShiftOf($sale),
        ];

        foreach ($paths as $path => $run) {
            $orderLocks = array_values(array_filter(
                $this->assertNewestFirst($path, $run),
                fn (array $read) => $read['locks'] && $read['table'] === 'dine_orders' && str_contains($read['sql'], ' in ('),
            ));
            $this->assertNotEmpty($orderLocks, "{$path} locked no group of orders");

            // The first one takes the whole group (later taps lock one sale's order again). Replayed, a lock read
            // returns the rows in the order it takes them.
            $ids = array_column(DB::select($orderLocks[0]['sql'], $orderLocks[0]['bindings']), 'id');
            $this->assertSame([$this->second->id, $this->first->id, $this->root->id], array_map('intval', $ids), $path);
        }
    }

    /** Swaps two orders' sales, so the newer order carries the older sale. */
    private function crossSales(DineOrder $older, DineOrder $newer): void
    {
        [$olderSale, $newerSale] = [$older->transaction_id, $newer->transaction_id];
        DineOrder::whereKey($older->id)->update(['transaction_id' => null]);
        DineOrder::whereKey($newer->id)->update(['transaction_id' => $olderSale]);
        DineOrder::whereKey($older->id)->update(['transaction_id' => $newerSale]);
    }

    private function orderOn(DiningTable $table, ?DineOrder $addOnTo = null): DineOrder
    {
        $order = DineOrder::create([
            'dine_table_id' => $table->id, 'cashier_id' => $this->cashier->id, 'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(), 'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 10000, 'item_count' => 1,
            'add_on_to_dine_order_id' => $addOnTo?->id,
        ]);
        $order->items()->create(['product_id' => $this->flagged->id, 'qty' => 1, 'price' => 10000]);

        return $order;
    }

    private function addOnTo(DineOrder $order): DineOrder
    {
        return $this->orderOn($this->table, $order);
    }

    private function accept(DineOrder $order): DineOrder
    {
        app(DineOrderService::class)->accept($order);

        return $order->fresh();
    }

    /**
     * Run a path and require every lock it takes on several orders or sales to be in descending order.
     *
     * @return list<array{table: string, sql: string, bindings: array<int, mixed>, locks: bool}> its reads
     */
    private function assertNewestFirst(string $path, callable $run): array
    {
        $reads = $this->selectsDuring($run);
        $group = array_filter($reads, fn (array $read) => $read['locks']
            && in_array($read['table'], ['transactions', 'dine_orders'], true)
            && (str_contains($read['sql'], ' in (') || preg_match('/where .cashier_shift_id. = \?/', $read['sql'])));

        $this->assertNotEmpty($group, "{$path} locked no group of orders or sales");

        foreach ($group as $read) {
            $this->assertMatchesRegularExpression('/order by [`"](\w+[`"]\.[`"])?id[`"] desc/i', $read['sql'], $path);
        }

        return $reads;
    }

    /**
     * The selects a run makes inside its own transaction, in order.
     *
     * @return list<array{table: string, sql: string, bindings: array<int, mixed>, locks: bool}>
     */
    private function selectsDuring(callable $run): array
    {
        $reads = [];
        $listening = true;
        DB::listen(function ($query) use (&$reads, &$listening) {
            if ($listening && DB::transactionLevel() > 1 && preg_match('/^select .*? from [`"](\w+)[`"]/i', $query->sql, $match)) {
                $reads[] = [
                    'table' => $match[1], 'sql' => $query->sql, 'bindings' => $query->bindings,
                    'locks' => (bool) preg_match('/for update|lock in share mode/i', $query->sql),
                ];
            }
        });

        $run();
        $listening = false;

        return $reads;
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
