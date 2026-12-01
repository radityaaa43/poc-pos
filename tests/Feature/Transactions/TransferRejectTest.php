<?php

namespace Tests\Feature\Transactions;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\Outlet;
use App\Models\StockMutation;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\TransactionTenderService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * #599 BR-5: a cashier with the transfer permission rejects a pending bank transfer with a reason. The sale becomes a
 * failed sale, audited, which the existing payment paths take by any method (sale of 25000).
 */
class TransferRejectTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    private const REASON = 'Pelanggan batal transfer';

    private const CANNOT = 'Status transaksi tidak dapat dikonfirmasi saat ini.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['transactions-access', 'transactions-confirm-payment']);
        $this->cashier->update(['locale' => 'id']);
    }

    public function test_reject_single_transfer(): void
    {
        $sale = $this->posSale('bank_transfer', 'pending');
        $account = $sale->bank_account_id;

        $this->reject($sale)->assertSessionHas('success', "Transfer untuk invoice {$sale->invoice} ditolak. Penjualan dapat dibayar dengan metode lain.");

        $sale->refresh();
        $this->assertSame(['failed', 'bank_transfer'], [$sale->payment_status, $sale->payment_method]);
        $this->assertSame(0, (int) $sale->payment_attempt);
        $this->assertNull($sale->payment_failure_reason);
        $this->assertSame(0, StockMutation::count());

        $audit = AuditLog::where('event', 'transaction.transfer_rejected')->sole();
        $this->assertSame($this->cashier->id, (int) $audit->user_id);
        $this->assertEquals(
            ['invoice' => $sale->invoice, 'asked' => self::TOTAL, 'reason' => self::REASON, 'tender_ids' => [], 'bank_account_id' => $account],
            $audit->meta,
        );

        // Paid by another method through the existing retry.
        $this->retry($sale, ['payment_method' => 'cash', 'cash_amount' => self::TOTAL]);
        $this->assertSame(['paid', 'cash'], [$sale->fresh()->payment_status, $sale->fresh()->payment_method]);
    }

    public function test_reject_split_transfer_part(): void
    {
        [$sale, $transfer] = $this->pendingSplit();

        $this->reject($sale)->assertSessionHas('success');

        $this->assertSame('failed', $sale->fresh()->payment_status);
        $this->assertSame('failed', $transfer->fresh()->payment_status);
        $this->assertSame('paid', $sale->tenders()->where('method', 'cash')->sole()->payment_status);
        $meta = AuditLog::where('event', 'transaction.transfer_rejected')->sole()->meta;
        $this->assertSame([15000, [$transfer->id]], [(int) $meta['asked'], array_map('intval', $meta['tender_ids'])]);

        // The cash part is kept; only the rest is collected.
        $this->retry($sale, ['payment_method' => 'cash', 'cash_amount' => 15000]);
        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertSame(self::TOTAL, (int) $sale->tenders()->where('payment_status', 'paid')->sum('amount'));
    }

    public function test_reject_a_denied_discount_sale_left_unpaid(): void
    {
        $sale = $this->posSale('bank_transfer', 'unpaid');
        $sale->update(['discount_approval_status' => 'denied']);

        $this->reject($sale)->assertSessionHas('success');

        $this->assertSame('failed', $sale->fresh()->payment_status);
    }

    public function test_reject_bill_transfer(): void
    {
        $order = $this->billByTransfer();

        $this->reject($this->bill($order))->assertSessionHas('success');

        $bill = $this->bill($order);
        $this->assertSame('failed', $bill->payment_status);
        $this->assertSame('failed', $bill->tenders()->sole()->payment_status);
        $this->assertSame(self::TOTAL, (int) AuditLog::where('event', 'transaction.transfer_rejected')->sole()->meta['asked']);
    }

    public function test_rejected_bill_is_payable_again(): void
    {
        $order = $this->billByTransfer();
        $this->reject($this->bill($order))->assertSessionHas('success');

        $this->cashierPays($order->fresh());

        $this->assertSame('paid', $this->bill($order)->payment_status);
        $this->assertSame(self::TOTAL, (int) $this->bill($order)->tenders()->where('payment_status', 'paid')->sum('amount'));
    }

    #[DataProvider('badReasons')]
    public function test_reject_requires_a_reason(mixed $reason): void
    {
        $sale = $this->posSale('bank_transfer', 'pending');

        $this->reject($sale, $reason)
            ->assertSessionHasErrors(['reason' => 'Alasan penolakan wajib diisi (minimal 3 huruf).']);

        app()->setLocale('en');
        $this->rejectOverApi($sale, $reason)
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'A reason of at least 3 characters is required.');

        $this->assertUntouched($sale, 'pending');
    }

    /** @return array<string, array<int, mixed>> */
    public static function badReasons(): array
    {
        return ['none' => [null], 'empty' => [''], 'two letters' => ['ab'], 'padded' => ['  a  '], 'not text' => [['abc']]];
    }

    public function test_a_reason_over_255_characters_is_refused(): void
    {
        $sale = $this->posSale('bank_transfer', 'pending');

        $this->reject($sale, str_repeat('a', 256))->assertSessionHasErrors('reason');

        $this->assertUntouched($sale, 'pending');
    }

    public function test_reject_over_the_api(): void
    {
        $sale = $this->posSale('bank_transfer', 'pending');

        $this->rejectOverApi($sale)->assertOk()->assertJsonPath('data.payment_status', 'failed');

        $this->assertSame(self::REASON, AuditLog::where('event', 'transaction.transfer_rejected')->sole()->meta['reason']);
    }

    public function test_reject_needs_the_permission(): void
    {
        $sale = $this->posSale('bank_transfer', 'pending');
        $other = User::factory()->create();
        $other->givePermissionTo('transactions-access');

        $this->actingAs($other)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.reject-transfer', $sale), ['reason' => self::REASON])
            ->assertForbidden();

        Sanctum::actingAs($this->cashier, ['transactions-access']);
        cache()->put('api_step_up:user:'.$this->cashier->id, time());
        $this->postJson('/api/v1/transactions/'.$sale->id.'/reject-transfer', ['reason' => self::REASON])->assertForbidden();

        $this->assertUntouched($sale, 'pending');
    }

    public function test_reject_is_outlet_scoped(): void
    {
        $sale = $this->posSale('bank_transfer', 'pending');
        $mine = Outlet::create(['code' => 'OUT-SALE', 'name' => 'Outlet Sale', 'is_active' => true]);
        $theirs = Outlet::create(['code' => 'OUT-OTHER', 'name' => 'Outlet Other', 'is_active' => true]);
        $this->warehouse->update(['outlet_id' => $mine->id]);
        $this->cashier->outlets()->attach($theirs->id, ['is_default' => true]);

        $this->reject($sale)->assertNotFound();
        $this->rejectOverApi($sale)->assertNotFound();

        $this->assertUntouched($sale, 'pending');
    }

    #[DataProvider('cannotReject')]
    public function test_reject_is_refused_when_it_cannot_apply(string $method, string $status, string $message): void
    {
        $sale = $this->posSale($method, $status);

        $this->reject($sale)->assertSessionHasErrors(['payment' => $message]);
        $this->rejectOverApi($sale)->assertStatus(422)->assertJsonPath('errors.payment.0', $message);

        $this->assertUntouched($sale, $status);
    }

    /** @return array<string, array<int, string>> */
    public static function cannotReject(): array
    {
        return [
            'already paid' => ['bank_transfer', 'paid', self::CANNOT],
            'awaiting discount approval' => ['bank_transfer', 'pending_approval', 'Diskon penjualan ini masih menunggu persetujuan.'],
            'not a transfer' => ['qris', 'pending', self::CANNOT],
        ];
    }

    public function test_a_second_reject_is_refused_with_one_audit_row(): void
    {
        $sale = $this->posSale('bank_transfer', 'pending');
        $stale = $sale->fresh();
        $this->reject($sale)->assertSessionHas('success');

        try {
            app(TransactionTenderService::class)->rejectTransfer($stale, $this->cashier, self::REASON);
            $this->fail('A second reject must be refused.');
        } catch (ValidationException $exception) {
            $this->assertSame([self::CANNOT], $exception->errors()['payment']);
        }

        $this->assertSame(1, AuditLog::where('event', 'transaction.transfer_rejected')->count());
    }

    public function test_reject_after_a_confirm_is_refused(): void
    {
        $sale = $this->posSale('bank_transfer', 'pending');
        $stale = $sale->fresh();
        app(TransactionTenderService::class)->confirmTransfer($sale);

        $this->expectException(ValidationException::class);

        try {
            app(TransactionTenderService::class)->rejectTransfer($stale, $this->cashier, self::REASON);
        } finally {
            $this->assertUntouched($sale, 'paid');
        }
    }

    /** The confirm guard lets this through (the sale is still pending), but the transfer's money already arrived. */
    public function test_a_split_whose_transfer_arrived_cannot_be_rejected_while_its_gateway_part_waits(): void
    {
        [$sale, $transfer, $cash] = $this->pendingSplit();
        $transfer->update(['payment_status' => 'paid', 'paid_at' => now()]);
        $cash->update(['method' => 'qris', 'payment_status' => 'pending', 'paid_at' => null]);

        $this->reject($sale)->assertSessionHasErrors(['payment' => self::CANNOT]);

        $this->assertUntouched($sale, 'pending');
        $this->assertSame(['paid', 'pending'], [$transfer->fresh()->payment_status, $cash->fresh()->payment_status]);
    }

    public function test_rejected_single_transfer_leaves_the_recap(): void
    {
        $sale = $this->posSale('bank_transfer', 'pending');
        $this->reject($sale)->assertSessionHas('success');

        $this->assertSame([0, 0], $this->recapOf($sale));

        // Paid another way, the money counts once, as cash.
        $this->retry($sale, ['payment_method' => 'cash', 'cash_amount' => self::TOTAL]);
        $this->assertSame([self::TOTAL, 0], $this->recapOf($sale->fresh()));
    }

    /** #599 BR-8: while the short receipt is still refused, the refusal names the reject action. */
    public function test_the_refusal_names_the_reject_action(): void
    {
        // A pay-now sale takes a short receipt since #646 and #647; a bill is still refused.
        $sale = Transaction::findOrFail($this->billByTransfer()->transaction_id);

        $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.confirm-payment', $sale), ['received_amount' => 4000])
            ->assertSessionHasErrors(['received_amount' => 'Jumlah diterima kurang dari tagihan transfer (Rp 25.000). Biarkan menunggu sampai kekurangannya masuk, atau tolak transfernya dan terima pembayaran dengan metode lain.']);
    }

    /** TC-1: shifts (shared, ascending), dine order, receivable, sale, then the tenders, each a locking read. */
    public function test_reject_locks_shifts_dine_order_receivable_sale_then_tenders(): void
    {
        [$sale, $transfer] = $this->pendingSplit();
        $other = User::factory()->create();
        $taking = app(CashierShiftService::class)->openShift($other, $other, 100000, null, $this->warehouse->id);
        $transfer->update(['cashier_shift_id' => $taking->id]);
        $stale = $sale->fresh();

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(TransactionTenderService::class)->rejectTransfer($stale, $this->cashier, self::REASON);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // The locking query of each table: `select *` or the single id. The pre-transaction read of the shift ids
        // selects another column, so it does not match.
        $first = fn (string $table) => collect($queries)->search(
            fn (array $q) => (bool) preg_match('/^select (\*|"id"|`id`) from [`"]'.$table.'[`"]/', $q['query'])
        );
        $order = array_map($first, ['cashier_shifts', 'dine_orders', 'receivables', 'transactions', 'transaction_tenders']);

        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'Lock order must be shifts, dine order, receivable, sale, tenders.');
        $this->assertSame([$sale->cashier_shift_id, $taking->id], array_map('intval', $queries[$order[0]]['bindings']));

        if (DB::getDriverName() === 'mysql') {
            $this->assertStringContainsString('lock in share mode', strtolower($queries[$order[0]]['query']));

            foreach (array_slice($order, 1) as $index) {
                $this->assertStringContainsString('for update', strtolower($queries[$index]['query']));
            }
        }
    }

    private function reject(Transaction $sale, mixed $reason = self::REASON): TestResponse
    {
        return $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.reject-transfer', $sale), ['reason' => $reason]);
    }

    private function rejectOverApi(Transaction $sale, mixed $reason = self::REASON): TestResponse
    {
        Sanctum::actingAs($this->cashier, ['*']);
        cache()->put('api_step_up:user:'.$this->cashier->id, time());

        return $this->postJson('/api/v1/transactions/'.$sale->id.'/reject-transfer', ['reason' => $reason]);
    }

    /** @param  array<string, mixed>  $data */
    private function retry(Transaction $sale, array $data): void
    {
        $this->actingAs($this->cashier)->post(route('transactions.retry-payment', $sale), $data)->assertSessionHasNoErrors();
    }

    private function assertUntouched(Transaction $sale, string $status): void
    {
        $this->assertSame($status, $sale->fresh()->payment_status);
        $this->assertSame(0, AuditLog::where('event', 'transaction.transfer_rejected')->count());
    }

    /** @return array{0: int, 1: int} cash and non-cash sales in the live recap of the sale's shift */
    private function recapOf(Transaction $sale): array
    {
        $summary = app(CashierShiftService::class)->calculateSummary(CashierShift::findOrFail($sale->cashier_shift_id));

        return [(int) $summary['cash_sales_total'], (int) $summary['non_cash_sales_total']];
    }

    /** A POS sale of 25000 (1 x Air + 2 x Rujak) in the cashier's open shift: no dine order, no tenders. */
    private function posSale(string $method, string $status): Transaction
    {
        $shift = app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'cashier_shift_id' => $shift->id, 'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-REJECT', 'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => self::TOTAL,
            'payment_method' => $method, 'payment_status' => $status,
            'bank_account_id' => $method === 'bank_transfer' ? $this->bankAccount()->id : null,
        ]);
        $sale->details()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => 5000]);
        $sale->details()->create(['product_id' => $this->flagged->id, 'qty' => 2, 'price' => 20000]);

        return $sale;
    }

    /** @return array{0: Transaction, 1: TransactionTender, 2: TransactionTender} cash 10000 received, transfer 15000 waiting */
    private function pendingSplit(): array
    {
        $sale = $this->posSale('split', 'pending');
        $cash = $sale->tenders()->create(['method' => 'cash', 'amount' => 10000, 'payment_status' => 'paid', 'paid_at' => now()]);
        $transfer = $sale->tenders()->create([
            'method' => 'bank_transfer', 'amount' => 15000, 'payment_status' => 'pending', 'bank_account_id' => $this->bankAccount()->id,
        ]);

        return [$sale, $transfer, $cash];
    }

    private function billByTransfer(): DineOrder
    {
        $order = $this->acceptedOrder();
        app(DineOrderService::class)->pay($order, $this->cashier, [
            ['method' => 'bank_transfer', 'amount' => self::TOTAL, 'bank_account_id' => $this->bankAccount()->id],
        ]);

        return $order->fresh();
    }

    private function bankAccount(): BankAccount
    {
        return BankAccount::create(['bank_name' => 'BCA', 'account_number' => '123', 'account_name' => 'Toko', 'is_active' => true, 'sort_order' => 0]);
    }
}
