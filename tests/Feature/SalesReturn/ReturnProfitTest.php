<?php

namespace Tests\Feature\SalesReturn;

use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Profit;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\ProfitLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A completed return takes back the profit its items actually made: the net revenue of #545's refund base,
 * less the cost of the units that went back to stock. A non-restocked return keeps the cost (the goods are
 * gone), so a full return of those leaves minus their cost. One ledger row per return; reports sum by sale.
 */
class ReturnProfitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        foreach ([
            'transactions-access',
            'sales-returns-access',
            'sales-returns-create',
            'sales-returns-complete',
            'cashier-shifts-access',
            'cashier-shifts-open',
            'cashier-shifts-close',
            'profits-access',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    /** @return array<string, array{bool}> */
    public static function paymentMethods(): array
    {
        return ['cash' => [false], 'pay later' => [true]];
    }

    // BR-2, TC-1: the sale recorded 8.000 (20.000 - 2.000 discount - 10.000 cost); the return takes it all back.
    #[DataProvider('paymentMethods')]
    public function test_full_restocked_return_of_a_discounted_sale_leaves_profit_zero(bool $payLater): void
    {
        $user = $this->user();
        $sale = $this->posSale($user, qty: 2, discount: 2000, payLater: $payLater);
        $detail = $sale->details()->firstOrFail();

        $this->complete($user, $this->draft($user, $sale, [$this->item($detail, 2)]));

        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
    }

    // BR-1: revenue comes back, the cost stays: 10.000 - 20.000 = -10.000.
    public function test_non_restocked_full_return_leaves_minus_the_cost(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [['price' => 20000, 'qty' => 2, 'cost' => 10000]]);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 2, restock: false)]));

        $this->assertDatabaseHas('profits', ['transaction_id' => $sale->id, 'total' => -20000]);
        $this->assertSame(-10000, (int) $sale->fresh()->profits()->sum('total'));
    }

    // BR-2: 30.000 - 15.000 recorded; one of three units comes back for 10.000 - 5.000, the kept two keep 10.000.
    public function test_partial_return_leaves_the_kept_items_net_profit(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [['price' => 30000, 'qty' => 3, 'cost' => 15000]]);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 1)]));

        $this->assertSame(10000, (int) $sale->fresh()->profits()->sum('total'));
    }

    // BR-1, BR-2: only the restocked line's cost comes off; the non-restocked line keeps its 6.000.
    public function test_mixed_restock_lines_reverse_only_restocked_cost(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [
            ['price' => 20000, 'qty' => 2, 'cost' => 10000],
            ['price' => 10000, 'qty' => 1, 'cost' => 6000],
        ]);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [
            $this->item($details[0], 2),
            $this->item($details[1], 1, restock: false),
        ]));

        $this->assertDatabaseHas('profits', ['transaction_id' => $sale->id, 'total' => -20000]);
        $this->assertSame(-6000, (int) $sale->fresh()->profits()->sum('total'));
    }

    // BR-1: the row is -(net share - cost), net from #545: 20.000 - 3.000 discount - 10.000 cost = -7.000.
    // BR-2 on the real ledger: the sale's own rows come from ProfitLedgerService, so a full restocked return has
    // to leave the sale's sum at exactly 0 — a leftover would mean the return gave back more or less than it made.
    public function test_voucher_points_and_manual_use_the_refund_base(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale(
            $user,
            [['price' => 20000, 'qty' => 2, 'cost' => 10000]],
            ['discount' => 1000, 'loyalty_discount_total' => 500, 'customer_voucher_discount' => 1500],
        );
        $this->realLedger($sale);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 2)]));

        $this->assertDatabaseHas('profits', ['transaction_id' => $sale->id, 'total' => -7000]);
        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
    }

    // BR-2: the same on a points-only sale, whose discount is a bill-level redemption.
    public function test_a_full_restocked_return_of_a_points_sale_leaves_the_real_ledger_at_zero(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale(
            $user,
            [['price' => 20000, 'qty' => 2, 'cost' => 10000]],
            ['loyalty_discount_total' => 2000],
        );
        $this->realLedger($sale);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 2)]));

        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
    }

    // BR-5 (#611): the return gives back the PPN inside the inclusive price too. The sale row records
    // 111.000 - 11.000 PPN - 100.000 cost, and the return's row mirrors it, so a full return leaves 0.
    // This is #605's pin test changed on purpose: it used to assert the -11.000 leftover.
    public function test_a_full_return_of_an_inclusive_ppn_sale_leaves_zero_profit(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [['price' => 111000, 'qty' => 1, 'cost' => 100000]]);
        $details[0]->product->update(['tax_type' => 'inclusive', 'tax_rate' => 11]);
        $sale->update(['tax_kind' => 'ppn', 'tax_rate' => 11, 'tax_total' => 11000, 'tax_included' => 11000, 'tax_base' => 100000]);
        $sale->load('details.product');
        $this->realLedger($sale);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 1)]));

        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
    }

    // BR-2: a 100 % discount leaves net 0, so the row hands the restocked cost back: +10.000.
    public function test_fully_discounted_sale_returns_the_cost(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale(
            $user,
            [['price' => 20000, 'qty' => 2, 'cost' => 10000]],
            ['discount' => 20000],
        );
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 2)]));

        $this->assertDatabaseHas('profits', ['transaction_id' => $sale->id, 'total' => 10000]);
        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
    }

    // TC-4: cost 100 on 3 units returned one at a time; the running share gives 33 + 34 + 33 = 100 exactly,
    // and the three net shares give the 300 revenue.
    public function test_partial_returns_add_up_to_cost_and_revenue(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [['price' => 300, 'qty' => 3, 'cost' => 100]]);
        $this->openShiftFor($user);

        foreach ([1, 2, 3] as $ignored) {
            $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 1)]));
        }

        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
        $this->assertSame([-67, -66, -67], $sale->profits()->where('total', '<', 0)->orderBy('id')->pluck('total')->map(fn ($total) => (int) $total)->all());
    }

    // TC-4: the same three returns completed in reverse draft order follow completion order, not draft order.
    public function test_reverse_completion_order_adds_up(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [['price' => 300, 'qty' => 3, 'cost' => 100]]);
        $this->openShiftFor($user);

        $drafts = [];
        foreach ([1, 2, 3] as $ignored) {
            $drafts[] = $this->draft($user, $sale, [$this->item($details[0], 1)]);
        }

        foreach (array_reverse($drafts) as $draft) {
            $this->complete($user, $draft);
        }

        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
        $this->assertSame([-67, -66, -67], $sale->profits()->where('total', '<', 0)->orderBy('id')->pluck('total')->map(fn ($total) => (int) $total)->all());
    }

    // BR-6 (#545 Q3): a row completed before the release stays as recorded; the new row follows the new rule.
    public function test_old_return_rows_are_not_recalculated(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [['price' => 20000, 'qty' => 2, 'cost' => 10000]]);
        $this->openShiftFor($user);
        $this->recordCompleted($sale, $details[0], 1, 10000);
        Profit::create(['transaction_id' => $sale->id, 'total' => -5000]);

        $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 1)]));

        $this->assertDatabaseHas('profits', ['transaction_id' => $sale->id, 'total' => -5000]);
        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
    }

    // TC-5: a pre-REQ-002 line has no frozen cost_total, so the buy-price fallback still applies.
    public function test_legacy_line_keeps_the_buy_price_fallback(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [['price' => 20000, 'qty' => 2, 'cost' => 14000, 'cost_total' => null, 'buy' => 7000]]);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 2)]));

        $this->assertDatabaseHas('profits', ['transaction_id' => $sale->id, 'total' => -6000]);
        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
    }

    // TC-5: a new line with cost_total 0 must not take the buy-price fallback.
    public function test_zero_cost_line_does_not_take_the_legacy_fallback(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [['price' => 20000, 'qty' => 2, 'cost' => 0, 'buy' => 7000]]);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [$this->item($details[0], 2)]));

        $this->assertDatabaseHas('profits', ['transaction_id' => $sale->id, 'total' => -20000]);
        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
    }

    // TC-4: a draft holding the same sale line twice sums to one cost share.
    public function test_duplicate_line_in_a_draft_counts_once_per_line(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [['price' => 20000, 'qty' => 2, 'cost' => 10000]]);
        $this->openShiftFor($user);

        $return = SalesReturn::create([
            'code' => 'SR-'.Str::upper(Str::random(8)),
            'transaction_id' => $sale->id,
            'status' => 'draft',
            'return_type' => 'refund_cash',
            'refund_amount' => 0,
            'credited_amount' => 0,
            'service_refunded' => 0,
            'tax_refunded' => 0,
            'discount_deducted' => 0,
            'total_return_amount' => 0,
        ]);
        foreach ([1, 1] as $ignored) {
            $return->items()->create([
                'transaction_detail_id' => $details[0]->id,
                'product_id' => $details[0]->product_id,
                'qty_sold' => 2,
                'qty_returned_before' => 0,
                'qty_return' => 1,
                'unit_price' => 10000,
                'subtotal' => 10000,
                'return_reason' => 'Kemasan rusak',
                'restock_to_inventory' => true,
            ]);
        }

        $this->complete($user, $return);

        $this->assertSame(0, (int) $sale->fresh()->profits()->sum('total'));
        $this->assertSame(2, $sale->profits()->count(), 'one sale row and one return row');
    }

    // TC-7: web complete and API completeReturn write the same row.
    public function test_api_complete_writes_the_same_profit_row(): void
    {
        $user = $this->user();
        [$webSale, $webDetails] = $this->sale($user, [['price' => 20000, 'qty' => 2, 'cost' => 10000]]);
        [$apiSale, $apiDetails] = $this->sale($user, [['price' => 20000, 'qty' => 2, 'cost' => 10000]]);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $webSale, [$this->item($webDetails[0], 2)]));
        $apiDraft = $this->draft($user, $apiSale, [$this->item($apiDetails[0], 2)]);

        Sanctum::actingAs($user, ['*']);
        $this->postJson(route('api.sales-returns.complete', $apiDraft))->assertOk();

        $this->assertSame(0, (int) $webSale->fresh()->profits()->sum('total'));
        $this->assertSame(0, (int) $apiSale->fresh()->profits()->sum('total'));
    }

    // TC-9: a return at outlet B changes B's profit report only; outlet A's figure stays.
    public function test_return_profit_stays_in_its_own_outlet(): void
    {
        $outletA = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);
        $outletB = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $userA = $this->user([$outletA->id]);
        $userB = $this->user([$outletB->id]);
        $warehouseA = $this->warehouse($outletA, 'WH-A');
        $warehouseB = $this->warehouse($outletB, 'WH-B');

        $this->sale($userA, [['price' => 20000, 'qty' => 2, 'cost' => 10000]], ['warehouse_id' => $warehouseA->id]);
        [$saleB, $detailsB] = $this->sale($userB, [['price' => 20000, 'qty' => 2, 'cost' => 10000]], ['warehouse_id' => $warehouseB->id]);
        $this->openShiftFor($userB);
        $this->complete($userB, $this->draft($userB, $saleB, [$this->item($detailsB[0], 2)]));

        $this->assertSame(10000, $this->profitTotal($userA));
        $this->assertSame(0, $this->profitTotal($userB));
    }

    // Row 19 of the plan: checkout rounds each line's manual discount, #545 shares the bill cumulatively,
    // so a full return may leave up to Rp 1 per line on an uneven split.
    public function test_uneven_manual_split_stays_within_one_rupiah_per_line(): void
    {
        $user = $this->user();
        [$sale, $details] = $this->sale($user, [
            ['price' => 10000, 'qty' => 1, 'cost' => 0],
            ['price' => 10000, 'qty' => 1, 'cost' => 0],
        ], ['discount' => 3]);
        $this->openShiftFor($user);

        $this->complete($user, $this->draft($user, $sale, [
            $this->item($details[0], 1),
            $this->item($details[1], 1),
        ]));

        $this->assertLessThanOrEqual(2, abs((int) $sale->fresh()->profits()->sum('total')));
    }

    // --- helpers -----------------------------------------------------------------------------------------

    /** @param array<int, int> $outletIds */
    private function user(array $outletIds = []): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo([
            'transactions-access',
            'sales-returns-access',
            'sales-returns-create',
            'sales-returns-complete',
            'cashier-shifts-access',
            'cashier-shifts-open',
            'cashier-shifts-close',
            'profits-access',
        ]);
        if ($outletIds !== []) {
            foreach ($outletIds as $index => $outletId) {
                $user->outlets()->attach($outletId, ['is_default' => $index === 0]);
            }
        }

        return $user;
    }

    private function openShiftFor(User $user): CashierShift
    {
        return CashierShift::create([
            'user_id' => $user->id,
            'opened_by' => $user->id,
            'opened_at' => now(),
            'opening_cash' => 100000,
            'expected_cash' => 100000,
            'status' => 'open',
        ]);
    }

    /** A real checkout, so the sale records the profit checkout writes; item 10.000, cost 5.000. */
    private function posSale(User $user, int $qty, int $discount, bool $payLater): Transaction
    {
        $outlet = Outlet::create(['code' => 'OUT-'.Str::upper(Str::random(4)), 'name' => 'Outlet', 'is_active' => true]);
        $warehouse = $this->warehouse($outlet, 'WH-'.Str::upper(Str::random(4)));
        $product = Product::create([
            'category_id' => Category::create(['name' => 'Kategori '.Str::upper(Str::random(4)), 'description' => 'x', 'image' => 'c.png'])->id,
            'title' => 'Produk '.Str::upper(Str::random(4)),
            'image' => 'p.png',
            'barcode' => 'BRCD-'.Str::upper(Str::random(8)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'description' => 'x',
            'buy_price' => 5000,
            'sell_price' => 10000,
            'stock' => 100,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
        ]);
        $product->warehouses()->attach($warehouse->id, ['stock' => 100]);
        app(CashierShiftService::class)->openShift($user, $user, 100000, null, $warehouse->id);

        $customer = null;
        if ($payLater) {
            Setting::setForOutlet('pay_later_enabled', '1', $outlet);
            $customer = Customer::create(['name' => 'Pelanggan', 'no_telp' => '0812', 'address' => 'Jalan']);
            $customer->forceFill(['may_buy_on_credit' => true])->save();
        }

        Sanctum::actingAs($user, ['*']);
        $this->postJson('/api/v1/pos/cart', ['product_id' => $product->id, 'qty' => $qty])->assertOk();
        $this->postJson('/api/v1/pos/checkout', [
            'payment_method' => $payLater ? 'pay_later' : 'cash',
            'cash' => $payLater ? 0 : 100000,
            'discount' => $discount,
            'customer_id' => $customer?->id,
            'due_date' => $payLater ? now()->addDays(7)->toDateString() : null,
        ])->assertCreated();

        return Transaction::latest('id')->firstOrFail();
    }

    /**
     * A finished sale whose profit rows are what checkout writes: each line's price less its allocated
     * share of the manual discount and its cost. `cost_total` null marks a pre-REQ-002 line.
     *
     * @param  array<int, array{price:int, qty:int, cost:int, cost_total?:int|null, buy?:int}>  $lines
     * @param  array<string, mixed>  $bill
     * @return array{0: Transaction, 1: array<int, TransactionDetail>}
     */
    private function sale(User $user, array $lines, array $bill = []): array
    {
        $discount = (int) ($bill['discount'] ?? 0);
        $subtotal = array_sum(array_column($lines, 'price'));
        $category = Category::create(['name' => 'Kategori '.Str::upper(Str::random(4)), 'description' => 'x', 'image' => 'c.png']);
        $transaction = Transaction::create([
            'cashier_id' => $user->id,
            'warehouse_id' => $bill['warehouse_id'] ?? null,
            'customer_id' => $bill['customer_id'] ?? null,
            'invoice' => 'TRX-'.Str::upper(Str::random(8)),
            'cash' => 0,
            'change' => 0,
            'discount' => $discount,
            'loyalty_discount_total' => $bill['loyalty_discount_total'] ?? 0,
            'customer_voucher_discount' => $bill['customer_voucher_discount'] ?? 0,
            'service_charge' => 0,
            'shipping_cost' => 0,
            'tax_total' => 0,
            'tax_rate' => 0,
            'tax_kind' => null,
            'grand_total' => $bill['grand_total'] ?? $subtotal,
            'payment_method' => $bill['payment_method'] ?? 'cash',
            'payment_status' => 'paid',
        ]);

        $details = [];
        foreach ($lines as $line) {
            $product = Product::create([
                'category_id' => $category->id,
                'image' => 'p.png',
                'barcode' => 'BRCD-'.Str::upper(Str::random(8)),
                'sku' => 'SKU-'.Str::upper(Str::random(8)),
                'title' => 'Produk '.Str::upper(Str::random(4)),
                'description' => 'x',
                'buy_price' => $line['buy'] ?? 0,
                'sell_price' => 10000,
                'stock' => 100,
                'tax_rate' => 0,
            ]);
            $details[] = $transaction->details()->create([
                'product_id' => $product->id,
                'qty' => $line['qty'],
                'conversion_factor' => 1,
                'base_unit_price' => 10000,
                'unit_price' => 10000,
                'price' => $line['price'],
                'cost_total' => array_key_exists('cost_total', $line) ? $line['cost_total'] : $line['cost'],
            ]);
            $allocated = $subtotal > 0 ? (int) round($discount * $line['price'] / $subtotal) : 0;
            $transaction->profits()->create(['total' => $line['price'] - $allocated - $line['cost']]);
        }

        return [$transaction->fresh('details'), $details];
    }

    /** Rewrites the sale's own rows through the real ledger, the way checkout writes them. */
    private function realLedger(Transaction $sale): void
    {
        app(ProfitLedgerService::class)->rebuildFor($sale);
    }

    /** @return array{transaction_detail_id:int, qty_return:int, return_reason:string, restock_to_inventory:bool} */
    private function item(TransactionDetail $detail, int $qty, bool $restock = true): array
    {
        return [
            'transaction_detail_id' => $detail->id,
            'qty_return' => $qty,
            'return_reason' => 'Kemasan rusak',
            'restock_to_inventory' => $restock,
        ];
    }

    private function draft(User $user, Transaction $sale, array $items, string $returnType = 'refund_cash'): SalesReturn
    {
        $this->actingAs($user)->post(route('sales-returns.store', $sale), [
            'return_type' => $returnType,
            'items' => $items,
        ])->assertSessionHasNoErrors();

        return SalesReturn::latest('id')->firstOrFail();
    }

    private function complete(User $user, SalesReturn $salesReturn): SalesReturn
    {
        $this->actingAs($user)->post(route('sales-returns.complete', $salesReturn))->assertSessionHasNoErrors();

        return $salesReturn->fresh();
    }

    /** A return already completed before the release: its own rows and its ledger row stay as recorded. */
    private function recordCompleted(Transaction $sale, TransactionDetail $detail, int $qty, int $total): SalesReturn
    {
        $salesReturn = SalesReturn::create([
            'code' => 'SR-OLD-'.Str::upper(Str::random(6)),
            'transaction_id' => $sale->id,
            'warehouse_id' => $sale->warehouse_id,
            'status' => 'completed',
            'return_type' => 'refund_cash',
            'refund_amount' => $total,
            'credited_amount' => 0,
            'service_refunded' => 0,
            'tax_refunded' => 0,
            'discount_deducted' => 0,
            'total_return_amount' => $total,
            'completed_at' => now(),
        ]);
        $salesReturn->items()->create([
            'transaction_detail_id' => $detail->id,
            'product_id' => $detail->product_id,
            'qty_sold' => $detail->qty,
            'qty_returned_before' => 0,
            'qty_return' => $qty,
            'unit_price' => (int) round($detail->price / max(1, (int) $detail->qty)),
            'subtotal' => $total,
            'return_reason' => 'Retur lama',
            'restock_to_inventory' => true,
        ]);

        return $salesReturn;
    }

    private function profitTotal(User $user): int
    {
        $props = [];
        $this->actingAs($user)->get(route('reports.profits.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return (int) $props['summary']['profit_total'];
    }

    private function warehouse(Outlet $outlet, string $code): Warehouse
    {
        return Warehouse::create([
            'outlet_id' => $outlet->id,
            'code' => $code,
            'name' => $code,
            'type' => 'branch',
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }
}
