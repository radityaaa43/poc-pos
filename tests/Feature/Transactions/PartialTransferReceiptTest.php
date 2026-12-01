<?php

namespace Tests\Feature\Transactions;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\OpenBillListService;
use App\Services\ShiftCloseBlockerService;
use App\Services\TransactionTenderService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * #646: a transfer received short on a pay-now single-transfer sale (25000) is recorded as a partly paid split. The
 * expected figures are what is in the bank and what is still owed.
 */
class PartialTransferReceiptTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    private const NEEDS_SHIFT = 'Buka shift dulu untuk mencatat transfer setelah shift ditutup.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['sales-returns-create', 'sales-returns-complete', 'transactions-confirm-payment', 'transactions-access']);
        $this->cashier->update(['locale' => 'id']);
        app()->setLocale('id');
    }

    /** BR-1, TC-1: 15000 of 25000 arrives. */
    public function test_a_short_receipt_on_a_single_transfer_records_what_arrived(): void
    {
        $sale = $this->transferSale();

        $this->confirm($sale, 15000)->assertSessionHas('success', "Pembayaran sebagian untuk invoice {$sale->invoice} dicatat: Rp 15.000 dari Rp 25.000. Sisa Rp 10.000 ditagih dengan Bayar selisih.");

        $sale->refresh();
        $this->assertSame(['split', 'unpaid'], [$sale->payment_method, $sale->payment_status]);
        $this->assertSame(15000, (int) $sale->transfer_received_amount);
        $this->assertSame(10000, $sale->unpaidAmount());
        $tender = $sale->tenders()->sole();
        $this->assertSame(
            ['bank_transfer', 15000, 'paid', (int) $sale->cashier_shift_id, (int) $sale->bank_account_id],
            [$tender->method, (int) $tender->amount, $tender->payment_status, (int) $tender->cashier_shift_id, (int) $tender->bank_account_id],
        );
        $this->assertNotNull($tender->paid_at);
        // The POS Belum Lunas row asks for the difference.
        $row = app(OpenBillListService::class)->rowsFor($this->cashier)->firstWhere('id', $sale->id);
        $this->assertSame([true, 10000], [$row['short'], $row['amount']]);
        $this->assertSame([0, 15000], $this->received($sale->cashier_shift_id));

        $meta = AuditLog::where('event', 'transaction.payment_confirmed')->sole()->meta;
        $this->assertSame([25000, 15000, true, (int) $sale->cashier_shift_id], [$meta['asked'], $meta['received'], $meta['short'], $meta['shift_id']]);
    }

    /** TC-2: a receipt of exactly what is owed stays the single transfer it was. */
    public function test_a_receipt_of_what_the_sale_owes_is_unchanged(): void
    {
        $sale = $this->transferSale();

        $this->confirm($sale, 25000)->assertSessionHas('success', "Pembayaran untuk invoice {$sale->invoice} berhasil dikonfirmasi.");

        $sale->refresh();
        $this->assertSame(['bank_transfer', 'paid'], [$sale->payment_method, $sale->payment_status]);
        $this->assertSame(0, $sale->tenders()->count());
        $this->assertFalse(AuditLog::where('event', 'transaction.payment_confirmed')->sole()->meta['short']);
    }

    /** TC-1: a transfer that has a waiting tender (a retried payment) records the amount on it. */
    public function test_a_waiting_transfer_tender_received_short_becomes_a_partly_paid_split(): void
    {
        $sale = $this->transferSale();
        $sale->tenders()->create(['method' => 'bank_transfer', 'amount' => 25000, 'payment_status' => 'pending', 'bank_account_id' => $sale->bank_account_id]);

        $this->confirm($sale, 15000)->assertSessionHas('success');

        $sale->refresh();
        $this->assertSame(['split', 'unpaid'], [$sale->payment_method, $sale->payment_status]);
        $this->assertSame(15000, (int) $sale->tenders()->sole()->amount);
        $this->assertSame([0, 15000], $this->received($sale->cashier_shift_id));
    }

    /** BR-1: the unpaid single transfer a denied discount leaves takes a short receipt too. */
    public function test_a_denied_discount_transfer_confirmed_short_becomes_a_partly_paid_split(): void
    {
        $sale = $this->transferSale('unpaid', ['discount_approval_status' => 'denied']);

        $this->confirm($sale, 15000)->assertSessionHas('success');

        $sale->refresh();
        $this->assertSame(['split', 'unpaid'], [$sale->payment_method, $sale->payment_status]);
        $this->assertSame(10000, $sale->unpaidAmount());
    }

    /** BR-3: the rest is paid by another method and counts in the shift that takes it. */
    public function test_the_rest_counts_in_the_shift_that_takes_it(): void
    {
        $sale = $this->transferSale();
        $this->confirm($sale, 15000);
        $other = $this->colleague();
        $taking = $this->openShiftFor($other);

        $this->actingAs($other)
            ->post(route('transactions.retry-payment', $sale), ['payment_method' => 'cash', 'cash_amount' => 10000])
            ->assertSessionHasNoErrors();

        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertSame([0, 15000], $this->received($sale->cashier_shift_id));
        $this->assertSame([10000, 0], $this->received($taking->id));
    }

    /** BR-4, TC-4: the short sale holds its shift's close; a forced close leaves it payable and counts only the 15000. */
    public function test_a_short_sale_holds_the_close_and_a_forced_close_leaves_it_payable(): void
    {
        $sale = $this->transferSale();
        $this->confirm($sale, 15000);
        $shift = CashierShift::findOrFail($sale->cashier_shift_id);

        $this->assertSame([$sale->id], app(ShiftCloseBlockerService::class)->blockersFor($shift)['splits']->modelKeys());
        try {
            $this->close($shift);
            $this->fail('A partly paid sale holds the close.');
        } catch (ValidationException) {
            $this->assertTrue($shift->fresh()->isOpen());
        }

        $closed = $this->close($shift, force: true);
        $this->assertSame(15000, (int) $closed->non_cash_sales_total);
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
        $recap = Arr::only($closed->getAttributes(), ['expected_cash', 'cash_sales_total', 'non_cash_sales_total']);

        $other = $this->colleague();
        $this->openShiftFor($other);
        $this->actingAs($other)
            ->post(route('transactions.retry-payment', $sale), ['payment_method' => 'cash', 'cash_amount' => 10000])
            ->assertSessionHasNoErrors();

        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertSame($recap, Arr::only($closed->fresh()->getAttributes(), array_keys($recap)));
    }

    /** BR-2, TC-3: the owning shift is still open, so it keeps the money, whoever confirms. */
    public function test_an_open_owning_shift_keeps_the_money_when_a_colleague_confirms(): void
    {
        $sale = $this->transferSale();
        $other = $this->colleague();
        $theirs = $this->openShiftFor($other);

        app(TransactionTenderService::class)->confirmTransfer($sale, 15000, $other);

        $this->assertSame([0, 15000], $this->received($sale->cashier_shift_id));
        $this->assertSame([0, 0], $this->received($theirs->id));
    }

    /** BR-2, TC-3: the owning shift closed, so the money counts in the confirming cashier's open shift. */
    public function test_a_late_short_receipt_is_booked_in_the_confirming_shift(): void
    {
        [$sale, $closed] = $this->saleOnAClosedShift();
        $recap = Arr::only($closed->getAttributes(), ['expected_cash', 'cash_sales_total', 'non_cash_sales_total']);
        $other = $this->colleague();
        $mine = $this->openShiftFor($other);

        app(TransactionTenderService::class)->confirmTransfer($sale, 15000, $other);

        $this->assertSame($mine->id, (int) $sale->tenders()->sole()->cashier_shift_id);
        $this->assertSame([0, 15000], $this->received($mine->id));
        $this->assertSame($recap, Arr::only($closed->fresh()->getAttributes(), array_keys($recap)));
    }

    /** BR-2, TC-3: with no open shift to count it in, the receipt is refused. */
    public function test_a_late_short_receipt_without_an_open_shift_is_refused(): void
    {
        [$sale] = $this->saleOnAClosedShift();

        $this->confirm($sale, 15000)->assertSessionHasErrors(['received_amount' => self::NEEDS_SHIFT]);

        $this->assertNothingRecorded($sale);
    }

    /** BR-2, TC-3: a shift at another outlet cannot count this outlet's money. */
    public function test_a_late_short_receipt_from_another_outlets_shift_is_refused(): void
    {
        [$sale] = $this->saleOnAClosedShift();
        $elsewhere = Warehouse::create([
            'code' => 'LAIN', 'name' => 'Gudang Lain', 'type' => 'main', 'is_active' => true, 'sort_order' => 1,
            'outlet_id' => Outlet::create(['code' => 'OUT-LAIN', 'name' => 'Outlet Lain', 'is_active' => true])->id,
        ]);
        $other = $this->colleague();
        app(CashierShiftService::class)->openShift($other, $other, 100000, null, $elsewhere->id);

        try {
            app(TransactionTenderService::class)->confirmTransfer($sale, 15000, $other);
            $this->fail('Another outlet\'s shift took the money.');
        } catch (ValidationException $exception) {
            $this->assertSame('Buka shift di outlet penjualan ini.', $exception->errors()['received_amount'][0]);
        }

        $this->assertNothingRecorded($sale);
    }

    /** TC-5: the second confirm finds nothing waiting. */
    public function test_a_second_confirm_is_refused_and_records_nothing_twice(): void
    {
        $sale = $this->transferSale();
        $this->confirm($sale, 15000);

        $this->confirm($sale, 10000)->assertSessionHas('error', 'Status transaksi tidak dapat dikonfirmasi saat ini.');

        $this->assertSame(15000, (int) $sale->tenders()->sole()->amount);
        $this->assertSame(1, AuditLog::where('event', 'transaction.payment_confirmed')->count());
    }

    /** BR-5, TC-6: every other shape keeps #507's refusal, and nothing is written. */
    #[DataProvider('refusedShapes')]
    public function test_a_short_receipt_on_any_other_shape_is_still_refused(string $shape, int $asked): void
    {
        $sale = match ($shape) {
            'pending_approval' => $this->transferSale('pending_approval', ['discount_approval_status' => 'pending']),
            'split' => tap($this->transferSale('pending', ['payment_method' => 'split']), function (Transaction $sale) {
                $sale->tenders()->create(['method' => 'cash', 'amount' => 10000, 'cash_received' => 10000, 'payment_status' => 'paid']);
                $sale->tenders()->create(['method' => 'bank_transfer', 'amount' => 15000, 'payment_status' => 'pending', 'bank_account_id' => $sale->bank_account_id]);
            }),
            'returned' => tap($this->transferSale(), fn (Transaction $sale) => $this->returnFromBill($sale, $this->plain)),
            'pay_later' => $this->transferSale('pending', ['is_pay_later' => true]),
            'dine' => $this->cashierPaysByTransfer(),
        };
        $before = [$sale->payment_method, $sale->payment_status, $sale->tenders()->get(['amount', 'payment_status'])->toArray()];

        $this->confirm($sale, 4000)->assertSessionHasErrors(['received_amount' => 'Jumlah diterima kurang dari tagihan transfer (Rp '.number_format($asked, 0, ',', '.').'). Biarkan menunggu sampai kekurangannya masuk, atau tolak transfernya dan terima pembayaran dengan metode lain.']);

        $sale->refresh();
        $this->assertSame($before, [$sale->payment_method, $sale->payment_status, $sale->tenders()->get(['amount', 'payment_status'])->toArray()]);
        $this->assertNull($sale->transfer_received_amount);
    }

    /** @return array<string, array{string, int}> */
    public static function refusedShapes(): array
    {
        return [
            'awaiting discount approval' => ['pending_approval', 25000],
            'split sale' => ['split', 15000],
            'sale with a completed return' => ['returned', 25000],
            'pay-later bill' => ['pay_later', 25000],
            'dine-in bill' => ['dine', 25000],
        ];
    }

    /** @param  array<string, mixed>  $extra */
    private function transferSale(string $status = 'pending', array $extra = []): Transaction
    {
        $shift = CashierShift::open()->where('user_id', $this->cashier->id)->first() ?? $this->openShiftFor($this->cashier);
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'cashier_shift_id' => $shift->id, 'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-POS', 'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => self::TOTAL,
            'payment_method' => 'bank_transfer', 'payment_status' => $status, 'bank_account_id' => $this->bankAccount()->id,
            ...$extra,
        ]);
        $sale->details()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => 5000]);
        $sale->details()->create(['product_id' => $this->flagged->id, 'qty' => 2, 'price' => 20000]);

        return $sale;
    }

    private function cashierPaysByTransfer(): Transaction
    {
        $account = $this->bankAccount();
        $order = $this->acceptedOrder();

        return app(DineOrderService::class)->pay($order, $this->cashier, [
            ['method' => 'bank_transfer', 'amount' => self::TOTAL, 'bank_account_id' => $account->id],
        ]);
    }

    /** A denied discount leaves the sale unpaid, which holds no close and is not cancelled by one. */
    private function saleOnAClosedShift(): array
    {
        $sale = $this->transferSale('unpaid', ['discount_approval_status' => 'denied']);

        return [$sale, $this->close(CashierShift::findOrFail($sale->cashier_shift_id))];
    }

    private function bankAccount(): BankAccount
    {
        return BankAccount::firstOrCreate(['account_number' => '123'], ['bank_name' => 'BCA', 'account_name' => 'Toko', 'is_active' => true, 'sort_order' => 0]);
    }

    private function colleague(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo('transactions-access');

        return $user;
    }

    private function openShiftFor(User $user): CashierShift
    {
        return app(CashierShiftService::class)->openShift($user, $user, 100000, null, $this->warehouse->id);
    }

    private function close(CashierShift $shift, bool $force = false): CashierShift
    {
        return app(CashierShiftService::class)->closeShift($shift, $this->cashier, 100000, $force ? 'menutup paksa untuk tes' : null, $force, $force);
    }

    private function confirm(Transaction $sale, int $received)
    {
        return $this->actingAs($this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('transactions.confirm-payment', $sale), ['received_amount' => $received]);
    }

    /** @return array{int, int} cash and non-cash sales the shift's live recap counts */
    private function received(int $shiftId): array
    {
        $summary = app(CashierShiftService::class)->calculateSummary(CashierShift::findOrFail($shiftId));

        return [(int) $summary['cash_sales_total'], (int) $summary['non_cash_sales_total']];
    }

    private function assertNothingRecorded(Transaction $sale): void
    {
        $sale->refresh();
        $this->assertSame(['bank_transfer', 'unpaid'], [$sale->payment_method, $sale->payment_status]);
        $this->assertNull($sale->transfer_received_amount);
        $this->assertSame(0, $sale->tenders()->count());
    }
}
