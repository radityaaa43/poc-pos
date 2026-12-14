<?php

namespace App\Services\ProfitCost;

use App\Models\BillPayment;
use App\Models\Transaction;
use App\Models\TransactionTender;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The money actually received, by outlet, method, day and amount (REQ-013, #690, #676). A paid tender row owns its
 * money; a sale without any tender row owns its own; a table-bill ledger payment and a receivable payment are their own
 * rows, and the sales they pay carry a method that is not money. Plain reads only: a report never locks.
 */
final class PaymentReceipts
{
    /** Sale methods that are not money of their own: it is in tenders, the dine-in ledger or receivables, or not in yet. */
    private const NOT_OWN_MONEY = ['split', 'pay_later', Transaction::METHOD_OPEN_BILL, Transaction::METHOD_BILL_SPLIT];

    /**
     * Six grouped reads whatever the number of sales. The day is the one the money arrived on: `paid_at`, else the
     * sale's own `created_at` (sales from before the column, and tenders paid at checkout, have none).
     *
     * @param  array<int, int>  $outletIds
     * @param  ?string  $start  Y-m-d, null = from the first payment
     * @param  ?string  $end  Y-m-d, null = until today
     * @return Collection<int, array{outlet_id: int, method: string, day: string, amount: int, count: int}>
     */
    public function between(array $outletIds, ?string $start, ?string $end): Collection
    {
        // A date that is not one matches nothing, as the report's own date filter does.
        foreach (array_filter([$start, $end]) as $date) {
            if (! CarbonImmutable::hasFormat($date, 'Y-m-d')) {
                return collect();
            }
        }

        // Inactive warehouses included: they hold history.
        $outlets = DB::table('warehouses')->whereIn('outlet_id', $outletIds)->pluck('outlet_id', 'id');
        // Half-open string bounds keep the date columns' indexes usable.
        $from = $start ? "{$start} 00:00:00" : null;
        $to = CarbonImmutable::parse($end ?: now()->toDateString())->addDay()->format('Y-m-d 00:00:00');

        $sales = fn (): Builder => DB::table('transactions as t')
            ->whereIn('t.warehouse_id', $outlets->keys())
            ->where('t.payment_status', 'paid')
            ->whereNotIn('t.payment_method', self::NOT_OWN_MONEY)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('transaction_tenders as x')->whereColumn('x.transaction_id', 't.id'));
        $tenders = fn (): Builder => DB::table('transaction_tenders as tt')
            ->join('transactions as t', 't.id', '=', 'tt.transaction_id')
            ->whereIn('t.warehouse_id', $outlets->keys())
            ->where('tt.payment_status', TransactionTender::STATUS_PAID);
        $saleAmount = 'coalesce(t.transfer_received_amount, t.grand_total)';
        // The warehouse of the shift that took it. One payment over several bills is one payment.
        $ledger = DB::table('bill_payments as bp')
            ->join('cashier_shifts as cs', 'cs.id', '=', 'bp.cashier_shift_id')
            ->whereIn('cs.warehouse_id', $outlets->keys())
            ->where('bp.status', BillPayment::STATUS_PAID);
        $settlements = DB::table('receivable_payments as rp')
            ->join('receivables as r', 'r.id', '=', 'rp.receivable_id')
            ->join('transactions as t', 't.id', '=', 'r.transaction_id')
            ->whereIn('t.warehouse_id', $outlets->keys());
        // Its day is typed by the user, in a date column: date-only bounds, and a day still to come waits.
        $typedTo = min(substr($to, 0, 10), now()->addDay()->toDateString());

        return collect([
            [$sales(), 't.paid_at', 't.payment_method', $saleAmount],
            [$sales()->whereNull('t.paid_at'), 't.created_at', 't.payment_method', $saleAmount],
            [$tenders(), 'tt.paid_at', 'tt.method', 'tt.amount'],
            [$tenders()->whereNull('tt.paid_at'), 't.created_at', 'tt.method', 'tt.amount'],
        ])->flatMap(fn (array $source) => $this->grouped($from, $to, ...$source))
            ->concat($this->grouped($from, $to, $ledger, 'bp.paid_at', 'bp.method', 'bp.amount', 'cs.warehouse_id'))
            ->concat($this->grouped($start ?: null, $typedTo, $settlements, 'rp.paid_at', 'rp.method', 'rp.amount'))
            // No money, no fee: a fixed fee must not be charged on a sale of nothing.
            ->filter(fn (object $row) => round((float) $row->pay_amount) > 0)
            ->map(fn (object $row) => [
                'outlet_id' => (int) $outlets[$row->warehouse_id],
                // A receivable's method is free text, and its amount has two decimals.
                'method' => strtolower(trim((string) $row->m)),
                'day' => (string) $row->pay_day,
                'amount' => (int) round((float) $row->pay_amount),
                'count' => (int) $row->pay_count,
            ])
            ->values();
    }

    /** One source, grouped so that SQL never rounds: the fee is worked out per payment in PHP. Column names are ours. */
    private function grouped(?string $from, string $to, Builder $query, string $date, string $method, string $amount, string $warehouse = 't.warehouse_id'): Collection
    {
        return $query
            ->when($from, fn (Builder $query) => $query->where($date, '>=', $from))
            ->where($date, '<', $to)
            ->selectRaw("{$warehouse} as warehouse_id, {$method} as m, date({$date}) as pay_day, {$amount} as pay_amount, count(*) as pay_count")
            ->groupByRaw("{$warehouse}, {$method}, date({$date}), {$amount}")
            ->get();
    }
}
