<?php

namespace Tests\Feature\DineIn;

use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\BillSplitPartItem;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillSplitService;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\ThermalPrintService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/** #428 backend (REQ-009 AC-07): split a table's bill per item, amount math, create, preview and pay. */
class TableBillItemSplitTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo([
            'dine-orders-process', 'dine-orders-access', 'transactions-access',
            'sales-returns-access', 'sales-returns-create', 'sales-returns-complete',
        ]);
    }

    /** A bill of one line with the given quantity, its line total patched after accept (a line total need not divide by qty). */
    private function acceptedLine(int $qty, int $lineTotal, ?DiningTable $table = null): DineOrder
    {
        $this->ensureShift();

        $order = DineOrder::create([
            'dine_table_id' => ($table ?? $this->table)->id,
            'cashier_id' => $this->cashier->id,
            'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER,
            'subtotal' => $lineTotal,
            'item_count' => $qty,
            'source' => 'pos',
        ]);
        $order->items()->create(['product_id' => $this->plain->id, 'qty' => $qty, 'price' => intdiv($lineTotal, $qty)]);
        app(DineOrderService::class)->accept($order);
        $order = $order->fresh();

        $bill = $this->bill($order);
        $bill->details()->update(['price' => $lineTotal]);
        $bill->update(['grand_total' => $lineTotal, 'subtotal' => $lineTotal]);

        return $order->fresh();
    }

    /** A bill of one unit of the plain product (Air) for $amount. */
    private function acceptedOne(int $amount, ?DiningTable $table = null): DineOrder
    {
        $this->ensureShift();

        $order = DineOrder::create([
            'dine_table_id' => ($table ?? $this->table)->id,
            'cashier_id' => $this->cashier->id,
            'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER,
            'subtotal' => $amount,
            'item_count' => 1,
            'source' => 'pos',
        ]);
        $order->items()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => $amount]);
        app(DineOrderService::class)->accept($order);

        return $order->fresh();
    }

    // §3.3/§9: a service charge and PPN ride on their own bill's rows, and the parts still sum to the bills' owed.
    public function test_an_item_split_shares_a_service_charge_and_ppn_to_the_last_row(): void
    {
        $a = $this->acceptedOne(10000);
        $this->bill($a)->update(['service_charge' => 500, 'tax_total' => 600, 'tax_included' => 0, 'grand_total' => 11100, 'subtotal' => 10000]);
        $b = $this->acceptedOne(5000);

        $parts = [
            [['transaction_detail_id' => $this->detailId($a, $this->plain), 'qty' => 1]],
            [['transaction_detail_id' => $this->detailId($b, $this->plain), 'qty' => 1]],
        ];

        $preview = $this->preview($parts)->assertOk()->json();
        $this->assertSame([11100, 5000], array_column($preview['parts'], 'total'));
        $this->assertSame(-1100, (int) $preview['parts'][0]['discount_share']); // the share is −A: a negative share is a charge

        $this->itemSplit($parts)->assertSessionHasNoErrors();
        $this->assertSame(16100, (int) BillSplit::latest('id')->firstOrFail()->parts()->sum('amount'));
    }

    // BR-4/TC-A2: the item part receipt lists the items with their amounts, the subtotal and the total; a part without
    // a discount or charge prints no such row.
    public function test_item_part_receipt_lists_the_items_and_their_amounts(): void
    {
        $this->app->setLocale('id');
        $order = $this->acceptedLine(2, 20000);
        $detail = $this->detailId($order, $this->plain);
        $split = $this->createSplit([[['transaction_detail_id' => $detail, 'qty' => 1]], [['transaction_detail_id' => $detail, 'qty' => 1]]]);

        $part = $split->parts()->firstOrFail();
        $this->payPart($split, $part, [['method' => 'cash', 'amount' => (int) $part->amount, 'cash_received' => (int) $part->amount]])
            ->assertSessionHasNoErrors();

        $text = app(ThermalPrintService::class)->generatePartReceiptText($part->refresh(), BillPayment::latest('id')->firstOrFail());
        $this->assertStringContainsString('1x', $text);
        $this->assertStringContainsString('Subtotal', $text);
        $this->assertStringContainsString('TOTAL', $text);
        $this->assertStringNotContainsString('Diskon', $text);
        $this->assertStringNotContainsString('Pajak dan biaya', $text);
        $this->assertStringNotContainsString('Porsi', $text);
    }

    // A1: after a paid item part, the re-split covers only what is still owed, and its parts sum to that.
    public function test_resplit_parts_sum_to_what_is_still_owed(): void
    {
        $order = $this->acceptedLine(3, 30000);
        $detail = $this->detailId($order, $this->plain);
        $split = $this->createSplit([[['transaction_detail_id' => $detail, 'qty' => 1]], [['transaction_detail_id' => $detail, 'qty' => 2]]]);

        $this->payPart($split, $split->parts()->where('position', 1)->firstOrFail(), [['method' => 'cash', 'amount' => 10000, 'cash_received' => 10000]])
            ->assertSessionHasNoErrors();
        $this->cancelSplit($split)->assertSessionHasNoErrors();

        $owed = (int) $this->bill($order)->owedTotal();
        $this->assertSame(20000, $owed);

        $this->itemSplit([[['transaction_detail_id' => $detail, 'qty' => 1]], [['transaction_detail_id' => $detail, 'qty' => 1]]])->assertSessionHasNoErrors();
        $this->assertSame($owed, (int) BillSplit::latest('id')->firstOrFail()->parts()->sum('amount'));
    }

    private function ensureShift(): void
    {
        if (! CashierShift::open()->where('user_id', $this->cashier->id)->exists()) {
            app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        }
    }

    /** The line id of a product on a bill. */
    private function detailId(DineOrder $order, $product): int
    {
        return (int) $this->bill($order)->details()->where('product_id', $product->id)->sole()->id;
    }

    /**
     * @param  array<int, array<int, array{transaction_detail_id: int, qty: int}>>  $parts
     */
    private function itemSplit(array $parts, ?DiningTable $table = null): TestResponse
    {
        return $this->actingAs($this->cashier)->post(route('dine.table-bill.split', $table ?? $this->table), [
            'type' => BillSplit::TYPE_ITEM,
            'parts' => array_map(fn (array $items) => ['items' => $items], $parts),
        ]);
    }

    /**
     * @param  array<int, array<int, array{transaction_detail_id: int, qty: int}>>  $parts
     */
    private function preview(array $parts, ?DiningTable $table = null): TestResponse
    {
        return $this->actingAs($this->cashier)->postJson(route('dine.table-bill.preview-items', $table ?? $this->table), [
            'type' => BillSplit::TYPE_ITEM,
            'parts' => array_map(fn (array $items) => ['items' => $items], $parts),
        ]);
    }

    private function createSplit(array $parts): BillSplit
    {
        $this->itemSplit($parts)->assertSessionHasNoErrors();

        return BillSplit::latest('id')->firstOrFail();
    }

    private function partAt(BillSplit $split, int $position): BillSplitPart
    {
        return $split->parts()->where('position', $position)->firstOrFail();
    }

    /** @param  array<int, array<string, mixed>>  $tenders */
    private function cash(int $amount): array
    {
        return [['method' => 'cash', 'amount' => $amount, 'cash_received' => $amount]];
    }

    /** @param  array<int, array<string, mixed>>  $tenders */
    private function payPart(BillSplit $split, BillSplitPart $part, array $tenders, ?User $cashier = null): TestResponse
    {
        return $this->actingAs($cashier ?? $this->cashier)->post(route('dine.table-bill.pay-part', [
            'split' => $split->id,
            'part' => $part->id,
        ]), ['tenders' => $tenders]);
    }

    private function cancelSplit(BillSplit $split, ?User $cashier = null): TestResponse
    {
        return $this->actingAs($cashier ?? $this->cashier)->delete(route('dine.table-bill.cancel', $split));
    }

    private function secondCashier(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo('dine-orders-process');
        app(CashierShiftService::class)->openShift($user, $user, 100000, null, $this->warehouse->id);

        return $user;
    }

    private function anotherTable(): DiningTable
    {
        return DiningTable::create(['name' => 'Meja 9', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
    }

    /** @return array<int, array{transaction_id: int, owed: int, items: array<int, array{transaction_detail_id: int, name: string, qty: int, value: int}>}> */
    private function linesForBills(array $bills): array
    {
        $lines = [];

        foreach ($bills as $bill) {
            $items = [];
            foreach ($bill->details()->with('product')->orderBy('id')->get() as $detail) {
                $items[] = [
                    'transaction_detail_id' => (int) $detail->id,
                    'name' => (string) $detail->product?->title,
                    'qty' => (int) $detail->qty,
                    'value' => (int) $detail->price,
                ];
            }
            $lines[] = ['transaction_id' => $bill->id, 'owed' => $bill->owedTotal(), 'items' => $items];
        }

        return $lines;
    }

    /** @return array<int, array<int, int>> */
    private function randomAssignment(array $lines, int $parts, int $seed): array
    {
        $units = [];
        foreach ($lines as $sale) {
            foreach ($sale['items'] as $item) {
                for ($i = 0; $i < $item['qty']; $i++) {
                    $units[] = $item['transaction_detail_id'];
                }
            }
        }

        mt_srand($seed);
        shuffle($units);

        $assignment = array_fill(0, $parts, []);
        foreach ($units as $i => $detailId) {
            $part = $i < $parts ? $i : mt_rand(0, $parts - 1);
            $assignment[$part][$detailId] = ($assignment[$part][$detailId] ?? 0) + 1;
        }

        return $assignment;
    }

    public function test_item_split_shows_items_subtotal_and_total_per_part(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ]);

        $parts = $split->parts()->orderBy('position')->get();
        $this->assertSame([15000, 10000], $parts->pluck('amount')->all());

        $first = $parts[0]->partItems()->orderBy('transaction_detail_id')->get();
        $this->assertSame([$rujak => 10000, $air => 5000], $first->pluck('amount', 'transaction_detail_id')->all());
        $this->assertSame([1, 1], $first->pluck('qty')->all());
        $this->assertSame(15000, (int) $first->sum('amount'));

        $second = $parts[1]->partItems()->get();
        $this->assertSame([$rujak => 10000], $second->pluck('amount', 'transaction_detail_id')->all());
        $this->assertSame(25000, (int) $parts->sum('amount'));
    }

    public function test_a_split_with_an_unassigned_unit_is_refused(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        // Two Rujak units and one Air: leave one Rujak unit unassigned.
        $this->itemSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
            [['transaction_detail_id' => $air, 'qty' => 1]],
        ])->assertSessionHasErrors(['dine_split' => __('messages.dine_split.unassigned')]);

        $this->assertSame(0, BillSplit::count());
    }

    public function test_a_line_of_two_is_split_one_and_one(): void
    {
        $order = $this->acceptedLine(2, 20000);
        $line = (int) $this->bill($order)->details()->value('id');

        $this->createSplit([
            [['transaction_detail_id' => $line, 'qty' => 1]],
            [['transaction_detail_id' => $line, 'qty' => 1]],
        ]);

        $rows = BillSplitPartItem::where('transaction_detail_id', $line)->orderBy('bill_split_part_id')->pluck('amount')->all();

        $this->assertSame([10000, 10000], $rows);
        $this->assertSame(20000, array_sum($rows));
    }

    public function test_assigning_more_than_owed_or_a_foreign_line_is_refused(): void
    {
        $order = $this->acceptedLine(2, 20000);
        $line = (int) $this->bill($order)->details()->value('id');

        $this->itemSplit([
            [['transaction_detail_id' => $line, 'qty' => 2]],
            [['transaction_detail_id' => $line, 'qty' => 1]],
        ])->assertSessionHasErrors(['dine_split' => __('messages.dine_split.qty_over')]);

        $other = $this->anotherTable();
        $foreign = $this->detailId($this->acceptedOne(5000, $other), $this->plain);

        $this->itemSplit([
            [['transaction_detail_id' => $line, 'qty' => 1]],
            [['transaction_detail_id' => $foreign, 'qty' => 1]],
        ])->assertSessionHasErrors(['dine_split' => __('messages.dine_split.foreign_line')]);

        $this->assertSame(0, BillSplit::count());
    }

    public function test_an_empty_or_zero_part_is_refused(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $this->itemSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [],
        ])->assertSessionHasErrors(['dine_split' => __('messages.dine_split.part_empty')]);

        $other = $this->anotherTable();
        $oneRupiah = $this->acceptedLine(2, 1, $other);
        $line = (int) $this->bill($oneRupiah)->details()->value('id');

        // A 1 rupiah line over 2 units: the first part floors to 0, so it is refused.
        $this->itemSplit([
            [['transaction_detail_id' => $line, 'qty' => 1]],
            [['transaction_detail_id' => $line, 'qty' => 1]],
        ], $other)->assertSessionHasErrors(['dine_split' => __('messages.dine_split.part_zero')]);

        $this->assertSame(0, BillSplit::count());
    }

    public function test_bill_discount_is_shared_in_proportion_with_the_remainder_on_the_last_part(): void
    {
        $order = $this->acceptedOrder();
        $bill = $this->bill($order);
        $bill->update(['discount' => 2500, 'grand_total' => 22500]);
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ]);

        $parts = $split->parts()->orderBy('position')->get();
        $this->assertSame([13500, 9000], $parts->pluck('amount')->all());
        $this->assertSame(22500, (int) $parts->sum('amount'));
        $this->assertSame(22500, $bill->fresh()->owedTotal());

        $rows = BillSplitPartItem::query()
            ->whereIn('bill_split_part_id', $parts->modelKeys())
            ->orderBy('bill_split_part_id')
            ->orderBy('transaction_detail_id')
            ->get();
        $this->assertSame([-1000, -500, -1000], $rows->pluck('adjustment')->all());
        $this->assertSame([10000, 5000, 10000], $rows->pluck('amount')->all());
    }

    public function test_line_remainder_goes_to_the_last_part(): void
    {
        $order = $this->acceptedLine(3, 100);
        $line = (int) $this->bill($order)->details()->value('id');

        $split = $this->createSplit([
            [['transaction_detail_id' => $line, 'qty' => 1]],
            [['transaction_detail_id' => $line, 'qty' => 1]],
            [['transaction_detail_id' => $line, 'qty' => 1]],
        ]);

        $this->assertSame([33, 33, 34], $split->parts()->orderBy('position')->pluck('amount')->all());
        $this->assertSame(100, (int) $split->parts()->sum('amount'));
    }

    public function test_parts_always_sum_to_the_owed_total(): void
    {
        $first = $this->acceptedOrder();
        $firstBill = $this->bill($first);
        $firstBill->update(['discount' => 2500, 'grand_total' => 22500]);

        $secondBill = $this->bill($this->acceptedOne(10000));

        $lines = $this->linesForBills([$firstBill->fresh(), $secondBill->fresh()]);
        $owed = (int) array_sum(array_column($lines, 'owed'));

        $detailToSale = [];
        foreach ($lines as $sale) {
            foreach ($sale['items'] as $item) {
                $detailToSale[$item['transaction_detail_id']] = $sale['transaction_id'];
            }
        }

        for ($seed = 1; $seed <= 200; $seed++) {
            $parts = BillSplitService::plan($lines, $this->randomAssignment($lines, 3, $seed));

            $this->assertSame($owed, (int) array_sum(array_column($parts, 'total')), "seed {$seed}");

            foreach ($lines as $sale) {
                $perSale = 0;
                foreach ($parts as $part) {
                    foreach ($part['items'] as $item) {
                        if ($detailToSale[$item['transaction_detail_id']] === $sale['transaction_id']) {
                            $perSale += $item['amount'] + $item['adjustment'];
                        }
                    }
                }
                $this->assertSame($sale['owed'], $perSale, "seed {$seed} sale {$sale['transaction_id']}");
            }
        }
    }

    public function test_returned_units_are_not_assignable_and_value_is_exact(): void
    {
        $order = $this->acceptedLine(3, 10000);
        $bill = $this->bill($order);
        $line = (int) $bill->details()->value('id');

        $this->returnFromBill($bill, $this->plain, 1);

        // One of three units returned: 2 units left, worth 6,667 (the return flow's running share).
        $this->itemSplit([
            [['transaction_detail_id' => $line, 'qty' => 2]],
            [['transaction_detail_id' => $line, 'qty' => 2]],
        ])->assertSessionHasErrors(['dine_split' => __('messages.dine_split.qty_over')]);

        $split = $this->createSplit([
            [['transaction_detail_id' => $line, 'qty' => 1]],
            [['transaction_detail_id' => $line, 'qty' => 1]],
        ]);

        $this->assertSame([3333, 3334], $split->parts()->orderBy('position')->pluck('amount')->all());
        $this->assertSame(6667, (int) $split->parts()->sum('amount'));
        $this->assertSame(6667, $bill->fresh()->owedTotal());
    }

    public function test_a_fully_returned_sale_is_left_out_of_an_item_split(): void
    {
        $returned = $this->acceptedOne(10000);
        $returnedBill = $this->bill($returned);
        $this->returnFromBill($returnedBill, $this->plain, 1);
        $this->assertSame(0, $returnedBill->fresh()->owedTotal());

        $kept = $this->acceptedOrder();
        $rujak = $this->detailId($kept, $this->flagged);
        $air = $this->detailId($kept, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ]);

        $this->assertSame([$kept->transaction_id], $split->billSplitTransactions()->pluck('transaction_id')->all());
        $this->assertNotContains($returnedBill->id, $split->billSplitTransactions()->pluck('transaction_id')->all());
    }

    public function test_a_part_spanning_two_sales_is_allocated_by_its_items(): void
    {
        $first = $this->acceptedOrder();
        $firstBill = $this->bill($first);
        $rujak = $this->detailId($first, $this->flagged);
        $air = $this->detailId($first, $this->plain);

        $second = $this->acceptedOne(10000);
        $secondBill = $this->bill($second);
        $secondLine = $this->detailId($second, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $secondLine, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
        ]);

        [$firstPart, $secondPart] = [$this->partAt($split, 1), $this->partAt($split, 2)];
        $this->assertSame([20000, 15000], [$firstPart->amount, $secondPart->amount]);

        $this->payPart($split, $firstPart, $this->cash(20000))->assertSessionHasNoErrors();

        $payment = BillPayment::latest('id')->firstOrFail();
        $allocations = $payment->allocations()->pluck('amount', 'transaction_id')->all();
        $this->assertSame([$firstBill->id => 10000, $secondBill->id => 10000], $allocations);
        $this->assertSame('paid', $secondBill->fresh()->payment_status);
        $this->assertSame('unpaid', $firstBill->fresh()->payment_status);

        $this->payPart($split, $secondPart, $this->cash(15000))->assertSessionHasNoErrors();

        $this->assertSame('paid', $firstBill->fresh()->payment_status);
        $this->assertSame(BillSplit::STATUS_COMPLETED, $split->fresh()->status);
    }

    public function test_item_parts_are_paid_in_their_own_shift_and_settle_each_sale(): void
    {
        $first = $this->acceptedOrder();
        $firstBill = $this->bill($first);
        $rujak = $this->detailId($first, $this->flagged);
        $air = $this->detailId($first, $this->plain);

        $second = $this->acceptedOne(10000);
        $secondBill = $this->bill($second);
        $secondLine = $this->detailId($second, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $secondLine, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
        ]);
        [$firstPart, $secondPart] = [$this->partAt($split, 1), $this->partAt($split, 2)];

        $shiftOne = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();
        $this->payPart($split, $firstPart, $this->cash(20000))->assertSessionHasNoErrors();

        $this->assertSame(20000, app(CashierShiftService::class)->calculateSummary($shiftOne)['cash_sales_total']);
        $this->assertSame('paid', $secondBill->fresh()->payment_status);
        $this->assertSame('unpaid', $firstBill->fresh()->payment_status);

        $this->closeShiftOf($firstBill);
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        $shiftTwo = CashierShift::open()->where('user_id', $this->cashier->id)->firstOrFail();

        $this->payPart($split, $secondPart, $this->cash(15000))->assertSessionHasNoErrors();

        $this->assertSame(15000, app(CashierShiftService::class)->calculateSummary($shiftTwo)['cash_sales_total']);
        $this->assertSame('paid', $firstBill->fresh()->payment_status);
        $this->assertSame(BillSplit::STATUS_COMPLETED, $split->fresh()->status);
    }

    public function test_an_item_part_cannot_go_on_credit(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ]);

        $this->payPart($split, $this->partAt($split, 1), [['method' => 'pay_later', 'amount' => 15000]])
            ->assertSessionHasErrors(['tenders' => 'Bagian split tidak bisa dijadikan piutang.']);
        $this->assertSame(0, BillPayment::count());
    }

    public function test_item_split_is_refused_while_a_guest_payment_waits(): void
    {
        $this->useGateway('midtrans');
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $this->guestPays($order)->assertOk();
        $this->assertSame('pending', $this->bill($order)->payment_status);

        $parts = [
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ];

        $this->itemSplit($parts)->assertSessionHasErrors(['bill' => 'Tamu sedang membayar online. Tunggu pembayarannya atau ambil alih pembayaran.']);
        $this->preview($parts)->assertStatus(422)->assertJsonValidationErrors('bill');
        $this->assertSame(0, BillSplit::count());
    }

    public function test_a_bill_in_an_open_split_cannot_be_item_split(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $this->actingAs($this->cashier)->post(route('dine.table-bill.split', $this->table), [
            'type' => BillSplit::TYPE_EQUAL,
            'parts' => 2,
        ])->assertSessionHasNoErrors();

        $this->itemSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ])->assertSessionHasErrors(['bill' => 'Tagihan ini sudah di-split. Batalkan split yang terbuka dulu.']);

        $this->assertSame(1, BillSplit::count());
    }

    public function test_item_resplit_is_refused_after_an_equal_part_was_paid(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        // An equal split first: after a part is paid and the split cancelled, its paid units are unknown.
        $this->actingAs($this->cashier)->post(route('dine.table-bill.split', $this->table), [
            'type' => BillSplit::TYPE_EQUAL,
            'parts' => 2,
        ])->assertSessionHasNoErrors();
        $equal = BillSplit::latest('id')->firstOrFail();
        $this->payPart($equal, $this->partAt($equal, 1), $this->cash(12500))->assertSessionHasNoErrors();
        $this->cancelSplit($equal)->assertRedirect();

        $this->itemSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ])->assertSessionHasErrors(['dine_split' => __('messages.dine_split.already_paid')]);

        $this->assertSame(1, BillSplit::count());
    }

    public function test_item_resplit_over_unpaid_items_after_item_parts_were_paid(): void
    {
        $first = $this->acceptedOrder(); // sale A: 2 Rujak + 1 Air = 25,000
        $firstBill = $this->bill($first);
        $rujak = $this->detailId($first, $this->flagged);
        $air = $this->detailId($first, $this->plain);

        $second = $this->acceptedOne(10000); // sale B
        $secondBill = $this->bill($second);
        $secondLine = $this->detailId($second, $this->plain);

        // P1 pays sale B's only line plus one Rujak; P2 is cancelled, so its units stay owed.
        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $secondLine, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
        ]);
        $paid = $this->partAt($split, 1);
        $this->payPart($split, $paid, $this->cash(20000))->assertSessionHasNoErrors();
        $this->cancelSplit($split)->assertRedirect();

        $this->assertSame('paid', $secondBill->fresh()->payment_status);
        $this->assertSame(15000, $firstBill->fresh()->owedTotal());

        // The re-split offers only the units the paid item part did not take.
        $remaining = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
            [['transaction_detail_id' => $air, 'qty' => 1]],
        ]);

        $newAmounts = $remaining->parts()->orderBy('position')->pluck('amount')->all();
        $this->assertSame([10000, 5000], $newAmounts);
        $this->assertSame(35000, (int) $paid->amount + array_sum($newAmounts));

        $this->payPart($remaining, $this->partAt($remaining, 1), $this->cash(10000))->assertSessionHasNoErrors();
        $this->payPart($remaining, $this->partAt($remaining, 2), $this->cash(5000))->assertSessionHasNoErrors();

        $this->assertSame('paid', $firstBill->fresh()->payment_status);
        $this->assertSame('paid', $secondBill->fresh()->payment_status);
        $this->assertSame(BillSplit::STATUS_COMPLETED, $remaining->fresh()->status);
    }

    public function test_full_pay_after_an_item_part_was_paid_charges_only_what_is_owed(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ]);
        $this->payPart($split, $this->partAt($split, 1), $this->cash(15000))->assertSessionHasNoErrors();
        $this->cancelSplit($split)->assertRedirect();

        $pay = fn (int $amount) => $this->actingAs($this->cashier)->post(route('dine-orders.pay', $order), [
            'tenders' => [['method' => 'cash', 'amount' => $amount, 'cash_received' => $amount]],
        ]);

        $pay(25000)->assertSessionHasErrors('tenders');
        $pay(10000)->assertSessionHasNoErrors();
        $this->assertSame('paid', $this->bill($order)->payment_status);
    }

    public function test_cancel_keeps_paid_item_parts_and_drops_unpaid_rows(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ]);
        $paid = $this->partAt($split, 1);
        $unpaid = $this->partAt($split, 2);

        $this->payPart($split, $paid, $this->cash(15000))->assertSessionHasNoErrors();
        $this->cancelSplit($split)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(BillSplitPart::STATUS_PAID, $paid->fresh()->status);
        $this->assertSame(2, $paid->partItems()->count());
        $this->assertSame(BillSplitPart::STATUS_CANCELLED, $unpaid->fresh()->status);
        $this->assertSame(0, $unpaid->partItems()->count());
        $this->assertSame(1, BillPayment::count());
    }

    public function test_two_cashiers_paying_one_item_part_only_the_first_counts(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ]);
        $part = $this->partAt($split, 1);
        $second = $this->secondCashier();

        $this->payPart($split, $part, $this->cash(15000))->assertSessionHasNoErrors();
        $this->payPart($split, $part, $this->cash(15000), $second)
            ->assertSessionHasErrors(['part' => 'Bagian ini sudah dibayar.']);

        $this->assertSame(1, BillPayment::count());
    }

    public function test_a_return_before_create_changes_the_owed_value_seen_by_the_split(): void
    {
        $order = $this->acceptedLine(3, 10000);
        $bill = $this->bill($order);
        $line = (int) $bill->details()->value('id');

        $this->assertSame(10000, $bill->owedTotal());
        $this->returnFromBill($bill, $this->plain, 1);
        $this->assertSame(6667, $bill->fresh()->owedTotal());

        $split = $this->createSplit([
            [['transaction_detail_id' => $line, 'qty' => 1]],
            [['transaction_detail_id' => $line, 'qty' => 1]],
        ]);

        $this->assertSame([3333, 3334], $split->parts()->orderBy('position')->pluck('amount')->all());
        $this->assertSame(6667, (int) $split->parts()->sum('amount'));
    }

    public function test_return_is_refused_while_an_item_split_is_open(): void
    {
        $order = $this->acceptedOrder();
        $bill = $this->bill($order);
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $split = $this->createSplit([
            [['transaction_detail_id' => $rujak, 'qty' => 1], ['transaction_detail_id' => $air, 'qty' => 1]],
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
        ]);

        $this->actingAs($this->cashier)->post(route('sales-returns.store', $bill), $this->returnPayload($bill))->assertSessionHasNoErrors();
        $return = SalesReturn::latest('id')->firstOrFail();

        $this->actingAs($this->cashier)->post(route('sales-returns.complete', $return))
            ->assertSessionHasErrors(['sales_return' => 'Batalkan bagian split yang belum dibayar dulu']);
        $this->assertSame('draft', $return->fresh()->status);

        $this->cancelSplit($split)->assertRedirect();

        $this->actingAs($this->cashier)->post(route('sales-returns.complete', $return->fresh()))->assertSessionHasNoErrors();
        $this->assertSame('completed', $return->fresh()->status);
    }

    public function test_preview_writes_nothing_and_marks_incomplete(): void
    {
        $order = $this->acceptedOrder();
        $rujak = $this->detailId($order, $this->flagged);
        $air = $this->detailId($order, $this->plain);

        $response = $this->preview([
            [['transaction_detail_id' => $rujak, 'qty' => 1]],
            [['transaction_detail_id' => $air, 'qty' => 1]],
        ]);

        $response->assertOk()
            ->assertJsonPath('complete', false)
            ->assertJsonCount(2, 'parts')
            ->assertJsonPath('parts.0.total', 10000)
            ->assertJsonPath('parts.1.total', 5000)
            ->assertJsonPath('unassigned.0.transaction_detail_id', $rujak)
            ->assertJsonPath('unassigned.0.qty', 1);

        $this->assertSame(0, BillSplit::count());
        $this->assertSame(0, BillSplitPart::count());
        $this->assertSame(0, BillSplitPartItem::count());
    }

    public function test_every_item_split_message_exists_in_both_languages(): void
    {
        $keys = [
            'foreign_line', 'qty_over', 'unassigned', 'part_empty', 'no_items',
            'part_zero', 'negative_row', 'invariant', 'already_paid', 'stale',
        ];
        $en = require lang_path('en/messages.php');
        $id = require lang_path('id/messages.php');

        foreach ($keys as $key) {
            $this->assertNotEmpty($en['dine_split'][$key] ?? null, "en {$key}");
            $this->assertNotEmpty($id['dine_split'][$key] ?? null, "id {$key}");
        }
    }

    /** @return array<string, mixed> */
    private function returnPayload(Transaction $bill): array
    {
        return [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $bill->details()->where('product_id', $this->flagged->id)->sole()->id,
                'qty_return' => 1, 'return_reason' => 'Batal', 'restock_to_inventory' => false,
            ]],
        ];
    }
}
