<?php

namespace Tests\Feature\Transactions;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\TransactionTenderService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #552: the rest of a split sale is the taking shift's money. A gateway or transfer rest that settles after that shift
 * (B) closed is flagged against B, the shift whose stored recap lacks it, not against the sale's own open shift (A).
 * The settlement locks every involved shift first (ascending id, shared), so a close and a settlement are ordered.
 */
class RestSettledAfterCloseTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private User $cashier;

    private User $other;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private CashierShift $shiftA;

    private CashierShift $shiftB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->outlet = Outlet::create(['code' => 'OUT-REST', 'name' => 'Outlet Rest', 'is_active' => true]);
        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT-REST', 'name' => 'Gudang Rest', 'status' => 'active', 'outlet_id' => $this->outlet->id,
        ]);

        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->cashier->markEmailAsVerified();
        $this->cashier->givePermissionTo('transactions-confirm-payment');
        $this->cashier->outlets()->attach($this->outlet->id, ['is_default' => true]);

        $this->other = User::factory()->create();
        $this->other->markEmailAsVerified();
        $this->other->givePermissionTo('transactions-access');
        $this->other->outlets()->attach($this->outlet->id, ['is_default' => true]);

        $this->shiftA = $this->openShift($this->cashier);
        $this->shiftB = $this->openShift($this->other);

        PaymentSetting::create([
            'default_gateway' => 'midtrans',
            'midtrans_enabled' => true,
            'midtrans_server_key' => 'server-key',
            'midtrans_client_key' => 'client-key',
            'xendit_enabled' => true,
            'xendit_secret_key' => 'xendit-secret',
            'xendit_public_key' => 'xendit-public',
            'xendit_callback_token' => 'callback-token',
        ]);
    }

    public function test_a_gateway_rest_settling_after_its_taking_shift_closed_is_marked_against_that_shift(): void
    {
        $sale = $this->gatewayRest($this->failedSplit());
        $this->assertSame($this->shiftB->id, (int) $this->restTender($sale)->cashier_shift_id);
        $aBefore = app(CashierShiftService::class)->calculateSummary($this->shiftA);

        // B closed normally: the pending rest is not B's blocker, so it did not hold the close.
        $this->closeShift($this->shiftB, $this->other);
        $b = $this->shiftB->fresh();
        $this->assertSame(CashierShift::STATUS_CLOSED, $b->status);
        $bSnapshot = $this->snapshot($b);

        $this->notify($sale)->assertOk();

        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertNotNull($sale->paid_after_close_at);
        $this->assertSame($this->shiftB->id, $this->markShift());
        // The closed snapshot, and A's live recap, are untouched.
        $this->assertEquals($bSnapshot, $this->snapshot(CashierShift::findOrFail($this->shiftB->id)));
        $this->assertEquals($aBefore, app(CashierShiftService::class)->calculateSummary($this->shiftA));
        // The mark is not vacuous: B's live recompute now holds the settled money.
        $this->assertSame(15000, app(CashierShiftService::class)->calculateSummary($this->shiftB->fresh())['non_cash_sales_total']);
    }

    #[DataProvider('confirmPaths')]
    public function test_a_transfer_rest_confirmed_after_its_taking_shift_closed_is_marked_against_that_shift(string $path): void
    {
        $sale = $this->failedSplit();
        $this->collectRest($sale, $this->other, 'bank_transfer');
        $this->assertSame($this->shiftB->id, (int) $this->restTender($sale)->cashier_shift_id);

        $this->closeShift($this->shiftB, $this->other);
        $aBefore = app(CashierShiftService::class)->calculateSummary($this->shiftA);
        $bSnapshot = $this->snapshot(CashierShift::findOrFail($this->shiftB->id));

        $this->confirm($sale, $path);

        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertNotNull($sale->paid_after_close_at);
        $this->assertSame($this->shiftB->id, $this->markShift());
        $this->assertEquals($aBefore, app(CashierShiftService::class)->calculateSummary($this->shiftA));
        // B closed before the money arrived: its stored recap keeps what it closed with.
        $this->assertEquals($bSnapshot, $this->snapshot(CashierShift::findOrFail($this->shiftB->id)));

        // A second confirm is refused and adds no second mark.
        $this->confirm($sale, $path, refused: true);
        $this->assertSame(1, AuditLog::where('event', 'payment.paid_after_close')->count());
    }

    public static function confirmPaths(): array
    {
        return ['web' => ['web'], 'api' => ['api']];
    }

    public function test_a_rest_settling_while_its_taking_shift_is_open_is_not_marked(): void
    {
        $sale = $this->gatewayRest($this->failedSplit());

        $this->notify($sale)->assertOk();

        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertNull($sale->paid_after_close_at);
        $this->assertSame(0, AuditLog::where('event', 'payment.paid_after_close')->count());
        // B's live recap counts it, and a later close of B holds it in the stored snapshot.
        $this->assertSame(15000, app(CashierShiftService::class)->calculateSummary($this->shiftB)['non_cash_sales_total']);

        $this->closeShift($this->shiftB, $this->other);
        $this->assertSame(15000, (int) $this->shiftB->fresh()->non_cash_sales_total);
        $this->assertNull($sale->fresh()->paid_after_close_at);
    }

    public function test_a_rest_without_a_shift_stamp_keeps_the_old_rule(): void
    {
        // Taken in the sale's own shift A: A open, no mark.
        $open = $this->gatewayRest($this->failedSplit(), $this->cashier);
        $this->assertNull($this->restTender($open)->cashier_shift_id);

        $this->notify($open)->assertOk();
        $this->assertNull($open->fresh()->paid_after_close_at);
        $this->assertSame(0, AuditLog::where('event', 'payment.paid_after_close')->count());

        // A second sale's rest is taken in A too; A force-closed with the rest pending marks the payment against A.
        $closed = $this->gatewayRest($this->failedSplit(), $this->cashier);
        $this->closeShift($this->shiftA, $this->cashier, force: true);

        $this->notify($closed)->assertOk();
        $closed->refresh();
        $this->assertNotNull($closed->paid_after_close_at);
        $this->assertSame($this->shiftA->id, $this->markShift());
    }

    public function test_a_redelivered_rest_callback_marks_once(): void
    {
        $sale = $this->gatewayRest($this->failedSplit());
        $this->closeShift($this->shiftB, $this->other);

        $this->notify($sale)->assertOk();
        $sale->refresh();
        $markedAt = (string) $sale->paid_after_close_at;
        $paidAt = (string) $this->restTender($sale)->paid_at;

        // A different second: a same-second rewrite of paid_at would slip past an unchanged-clock comparison.
        $this->travel(2)->minutes();
        $this->notify($sale)->assertOk();

        $sale->refresh();
        $this->assertSame($markedAt, (string) $sale->paid_after_close_at);
        $this->assertSame($paidAt, (string) $this->restTender($sale)->paid_at);
        $this->assertSame(1, AuditLog::where('event', 'payment.paid_after_close')->count());
    }

    public function test_a_closed_taking_shift_is_marked_even_when_the_sales_shift_is_closed_too(): void
    {
        $sale = $this->gatewayRest($this->failedSplit());
        $this->closeShift($this->shiftB, $this->other);
        $this->closeShift($this->shiftA, $this->cashier, force: true);

        $this->notify($sale)->assertOk();

        $sale->refresh();
        $this->assertNotNull($sale->paid_after_close_at);
        $logs = AuditLog::where('event', 'payment.paid_after_close')->get();
        $this->assertCount(1, $logs);
        $this->assertSame($this->shiftB->id, (int) $logs->sole()->meta['shift_id']);
    }

    public function test_the_webhook_locks_every_involved_shift_first(): void
    {
        $sale = $this->gatewayRest($this->failedSplit());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->notify($sale)->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $shift = $this->firstQuery($queries, 'cashier_shifts');
        $order = $this->firstQuery($queries, 'dine_orders');
        $receivable = $this->firstQuery($queries, 'receivables');
        $bill = collect($queries)->search(fn (array $q) => (bool) preg_match('/^select \* from [`"]transactions[`"] where [`"]transactions[`"]\.[`"]id[`"] = \?/', $q['query']));

        $this->assertIsInt($shift);
        $this->assertIsInt($order);
        $this->assertIsInt($receivable);
        $this->assertIsInt($bill);
        $this->assertTrue($shift < $order && $order < $receivable && $receivable < $bill, 'Lock order must be shifts, dine order, receivable, sale.');
        // Ascending ids, the sale's A then the taking B, all shared.
        $this->assertSame([$this->shiftA->id, $this->shiftB->id], array_map('intval', $queries[$shift]['bindings']));

        if (DB::getDriverName() === 'mysql') {
            $this->assertStringContainsString('lock in share mode', strtolower($queries[$shift]['query']));
            $this->assertStringContainsString('for update', strtolower($queries[$order]['query']));
            $this->assertStringContainsString('for update', strtolower($queries[$receivable]['query']));
            $this->assertStringContainsString('for update', strtolower($queries[$bill]['query']));
        }
    }

    public function test_confirm_transfer_locks_every_involved_shift_first(): void
    {
        $sale = $this->failedSplit();
        $this->collectRest($sale, $this->other, 'bank_transfer');

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(TransactionTenderService::class)->confirmTransfer($sale->fresh());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $shift = $this->firstQuery($queries, 'cashier_shifts');
        $order = $this->firstQuery($queries, 'dine_orders');
        $receivable = $this->firstQuery($queries, 'receivables');
        $bill = collect($queries)->search(fn (array $q) => (bool) preg_match('/^select \* from [`"]transactions[`"] where [`"]transactions[`"]\.[`"]id[`"] = \?/', $q['query']));

        $this->assertIsInt($shift);
        $this->assertIsInt($order);
        $this->assertIsInt($receivable);
        $this->assertIsInt($bill);
        $this->assertTrue($shift < $order && $order < $receivable && $receivable < $bill, 'Lock order must be shifts, dine order, receivable, sale.');
        $this->assertSame([$this->shiftA->id, $this->shiftB->id], array_map('intval', $queries[$shift]['bindings']));

        if (DB::getDriverName() === 'mysql') {
            $this->assertStringContainsString('lock in share mode', strtolower($queries[$shift]['query']));
        }
    }

    public function test_a_shift_added_before_the_lock_is_locked_and_judged_in_a_second_round(): void
    {
        $sale = $this->gatewayRest($this->failedSplit());
        $added = $this->otherShift();
        $fired = false;

        // Between the plain read of the shift ids and the shift lock, the pending rest's stamp moves to a shift the read
        // never saw. The first round must write nothing; the second locks and judges the new set.
        DB::beforeExecuting(function (string $sql) use (&$fired, $sale, $added) {
            if ($fired || ! preg_match('/from [`"]cashier_shifts[`"]/', $sql)) {
                return;
            }

            $fired = true;
            DB::table('transaction_tenders')
                ->where('transaction_id', $sale->id)
                ->where('method', 'qris')
                ->where('payment_status', 'pending')
                ->update(['cashier_shift_id' => $added->id]);
        });

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->notify($sale)->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $sale->refresh();
        $this->assertTrue($fired);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame($added->id, $this->markShift());

        $shiftLocks = collect($queries)
            ->filter(fn (array $q) => (bool) preg_match('/^select \* from [`"]cashier_shifts[`"] where [`"]id[`"] in \(/', $q['query']))
            ->values();
        $this->assertSame([$this->shiftA->id, $this->shiftB->id], array_map('intval', $shiftLocks[0]['bindings']));
        $this->assertSame([$this->shiftA->id, $added->id], array_map('intval', $shiftLocks[1]['bindings']));
    }

    /** A failed split sale on shift A: 5000 cash paid, 15000 gateway part failed. */
    private function failedSplit(): Transaction
    {
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $this->shiftA->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-REST-'.++self::$seq,
            'cash' => 5000, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0,
            'grand_total' => 20000, 'payment_method' => 'split', 'payment_status' => 'failed',
        ]);
        $sale->tenders()->createMany([
            ['method' => 'cash', 'amount' => 5000, 'cash_received' => 5000, 'change' => 0, 'payment_status' => 'paid'],
            ['method' => 'qris', 'amount' => 15000, 'change' => 0, 'payment_status' => 'failed'],
        ]);

        return $sale;
    }

    private function gatewayRest(Transaction $sale, ?User $as = null): Transaction
    {
        Http::fake(['https://app.sandbox.midtrans.com/*' => Http::response([
            'token' => 'snap', 'redirect_url' => 'https://pay.midtrans.test/rest', 'qr_string' => 'REST-QR',
        ], 200)]);

        $this->collectRest($sale, $as ?? $this->other, 'qris');

        return $sale->refresh();
    }

    private function collectRest(Transaction $sale, User $as, string $method): void
    {
        $data = ['payment_method' => $method];

        if ($method === 'bank_transfer') {
            $data['bank_account_id'] = $this->bankAccount()->id;
        }

        $this->actingAs($as)->post(route('transactions.retry-payment', $sale), $data)->assertSessionHasNoErrors();
    }

    private function confirm(Transaction $sale, string $path, bool $refused = false): void
    {
        if ($path === 'api') {
            Sanctum::actingAs($this->cashier, ['*']);
            cache()->put('api_step_up:user:'.$this->cashier->id, time());
            $response = $this->postJson('/api/v1/transactions/'.$sale->id.'/confirm-payment');

            $refused ? $response->assertStatus(422) : $response->assertOk()->assertJsonPath('data.payment_status', 'paid');

            return;
        }

        $response = $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.confirm-payment', $sale));

        $refused ? $response->assertSessionHas('error') : $response->assertSessionHas('success');
    }

    private function notify(Transaction $sale): TestResponse
    {
        return $this->postJson(route('webhooks.midtrans'), $this->midtransPayload($sale->invoice.'-qris-r1', 15000));
    }

    /** The rest tender a collection added (the replaced failed part was deleted). */
    private function restTender(Transaction $sale): TransactionTender
    {
        return $sale->tenders()->whereIn('method', ['qris', 'bank_transfer'])->sole();
    }

    /** The shift the last paid-after-close mark names. */
    private function markShift(): int
    {
        return (int) AuditLog::where('event', 'payment.paid_after_close')->latest('id')->sole()->meta['shift_id'];
    }

    /** @return array<string, mixed> */
    private function snapshot(CashierShift $shift): array
    {
        return $shift->only(['cash_sales_total', 'non_cash_sales_total', 'expected_cash', 'actual_cash', 'transactions_count', 'status']);
    }

    /** The first query that reads a table's rows (either quote style, `select *` or a single `id`). */
    private function firstQuery(array $queries, string $table): int|false
    {
        return collect($queries)->search(fn (array $q) => (bool) preg_match('/^select (\*|"id"|`id`) from [`"]'.$table.'[`"]/', $q['query']));
    }

    private function closeShift(CashierShift $shift, User $actor, bool $force = false): CashierShift
    {
        return app(CashierShiftService::class)->closeShift(
            $shift, $actor, (int) $shift->opening_cash, $force ? 'menutup paksa untuk tes' : null, $force, $force,
        );
    }

    private function openShift(User $user): CashierShift
    {
        return app(CashierShiftService::class)->openShift($user, $user, 100000, null, $this->warehouse->id);
    }

    private function otherShift(): CashierShift
    {
        $user = User::factory()->create();

        return CashierShift::create([
            'user_id' => $user->id, 'opened_by' => $user->id, 'opened_at' => now(), 'opening_cash' => 0, 'expected_cash' => 0,
            'warehouse_id' => $this->warehouse->id, 'status' => CashierShift::STATUS_CLOSED, 'closed_at' => now(),
        ]);
    }

    private function bankAccount(): BankAccount
    {
        return BankAccount::create([
            'bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => 'Toko', 'is_active' => true,
        ]);
    }

    private function midtransPayload(string $orderId, int $amount): array
    {
        $gross = $amount.'.00';

        return [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => $gross,
            'transaction_status' => 'settlement',
            'transaction_id' => 'mt-'.$orderId,
            'signature_key' => hash('sha512', $orderId.'200'.$gross.'server-key'),
        ];
    }
}
