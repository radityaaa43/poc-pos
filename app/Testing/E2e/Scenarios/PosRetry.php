<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\CashierShift;
use App\Models\StockMutation;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Testing\E2e\Scenarios;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Str;

/**
 * Retrying a failed POS payment. All names are `posretry.*`.
 */
class PosRetry
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        return [
            // A QRIS sale of --arg=qty (default 2) x a new 10.000 product whose payment failed, in the cashier's open shift.
            // --arg=status=failed|expired|paid (default failed). --arg=late=1 marks a late payment of a superseded attempt.
            // Stock was taken at sale and stays taken.
            'posretry.failed-sale' => function (array $options): array {
                $qty = (int) ($options['qty'] ?? 2);
                $total = $qty * 10000;
                $product = Scenarios::registry()['product'](['stock' => (string) (10 - $qty)]);
                $cashier = User::where('email', $options['cashier'] ?? 'cashier@e2e.test')->firstOrFail();

                $transaction = Transaction::create([
                    'cashier_id' => $cashier->id,
                    'cashier_shift_id' => CashierShift::open()->where('user_id', $cashier->id)->value('id'),
                    'warehouse_id' => Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail()->id,
                    'invoice' => 'TRX-E2E'.Str::upper(Str::random(8)),
                    'cash' => 0,
                    'change' => 0,
                    'discount' => 0,
                    'shipping_cost' => 0,
                    'grand_total' => $total,
                    'payment_method' => 'qris',
                    'payment_status' => $options['status'] ?? 'failed',
                    'late_superseded_payment_at' => ($options['late'] ?? null) ? now() : null,
                ]);
                $transaction->details()->create([
                    'product_id' => $product['product_id'],
                    'qty' => $qty,
                    'conversion_factor' => 1,
                    'base_unit_price' => 10000,
                    'unit_price' => 10000,
                    'price' => $total,
                    'cost_total' => $qty * 5000,
                ]);
                $transaction->profits()->create(['total' => $qty * 5000]);

                return $product + ['transaction_id' => $transaction->id, 'invoice' => $transaction->invoice, 'total' => $total];
            },

            // A 20.000 split sale in the cashier's open shift with 5.000 paid in cash and a 15.000 QRIS part that failed
            // (#530): the rest (owed) is still to be collected. Stock was taken at sale.
            'posretry.split-failed-gateway' => function (array $options): array {
                $sale = Scenarios::registry()['posretry.failed-sale']([...$options, 'qty' => '2', 'status' => 'failed']);
                $transaction = Transaction::findOrFail($sale['transaction_id']);
                $transaction->update(['payment_method' => 'split', 'cash' => 5000]);
                $transaction->tenders()->createMany([
                    ['method' => TransactionTender::METHOD_CASH, 'amount' => 5000, 'cash_received' => 5000, 'payment_status' => TransactionTender::STATUS_PAID],
                    ['method' => TransactionTender::METHOD_QRIS, 'amount' => 15000, 'payment_status' => TransactionTender::STATUS_FAILED],
                ]);

                return $sale + ['owed' => 15000];
            },

            // #646: a 10.000 bank transfer sale whose discount was denied (it holds no close and no close cancels it),
            // left on the cashier's shift closed normally, so its confirmation comes late.
            'posretry.late-transfer' => function (array $options): array {
                $shiftId = Scenarios::registry()['pos.open-shift']($options)['shift_id'];
                $sale = Scenarios::registry()['posretry.failed-sale']([...$options, 'qty' => '1', 'status' => 'unpaid']);
                $accountId = Scenarios::registry()['pos.bank-account']([])['bank_account_id'];
                Transaction::findOrFail($sale['transaction_id'])->update([
                    'payment_method' => TransactionTender::METHOD_BANK_TRANSFER,
                    'bank_account_id' => $accountId,
                    'discount_approval_status' => 'denied',
                ]);
                $shift = CashierShift::whereKey($shiftId)->firstOrFail();
                app(CashierShiftService::class)->closeShift($shift, User::findOrFail($shift->user_id), (int) $shift->opening_cash);

                return $sale + ['shift_id' => $shift->id];
            },

            // #647 BR-4: a 10.000 Bayar Belakangan sale in the cashier's open shift whose transfer waits to be confirmed.
            'posretry.pay-later-transfer' => function (array $options): array {
                $sale = Scenarios::registry()['posretry.failed-sale']([...$options, 'qty' => '1', 'status' => 'pending']);
                $accountId = Scenarios::registry()['pos.bank-account']([])['bank_account_id'];
                Transaction::findOrFail($sale['transaction_id'])->update([
                    'payment_method' => TransactionTender::METHOD_BANK_TRANSFER,
                    'bank_account_id' => $accountId,
                    'is_pay_later' => true,
                ]);

                return $sale;
            },

            // Marks --arg=transaction_id as auto-expired and restocked, the way ExpirePendingTransactionsCommand leaves it.
            'posretry.restock' => function (array $options): array {
                $transaction = Transaction::with('details')->findOrFail((int) $options['transaction_id']);
                $detail = $transaction->details->first();

                StockMutation::create([
                    'product_id' => $detail->product_id,
                    'warehouse_id' => $transaction->warehouse_id,
                    'reference_type' => 'transaction_expire',
                    'reference_id' => $transaction->id,
                    'mutation_type' => 'in',
                    'qty' => $detail->qty,
                    'stock_before' => 0,
                    'stock_after' => $detail->qty,
                    'notes' => 'Auto-expire pembayaran '.$transaction->invoice,
                ]);

                return ['transaction_id' => $transaction->id];
            },
        ];
    }
}
