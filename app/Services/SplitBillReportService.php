<?php

namespace App\Services;

use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * REQ-009 success metric "Split bill": per outlet and month, of the paid dine-in table bills, how many were paid
 * with a split. Read-only; two count queries.
 */
class SplitBillReportService
{
    /**
     * @param  list<int>  $warehouseIds  the outlet's warehouses, deactivated ones included (they hold history)
     * @return array{month: string, paid_bills: int, split_bills: int, split_equal: int, split_item: int, split_percent: float|null}
     */
    public function monthSummary(array $warehouseIds, CarbonInterface $day): array
    {
        $timezone = config('app.timezone');
        $start = Carbon::parse($day->toDateString(), $timezone)->startOfMonth();
        $end = $start->copy()->addMonth();

        // BR-2: the bill's last paid moment. A cash or EDC tender has no paid_at by design, so updated_at is the
        // moment it was taken; a bill paid through #427's ledger has no tender and reads its paid allocations.
        // Two grouped derived tables instead of correlated scalar subqueries: portable and one pass each.
        $tenderMoment = DB::table('transaction_tenders')
            ->where('payment_status', 'paid')
            ->groupBy('transaction_id')
            ->selectRaw('transaction_id, max(coalesce(paid_at, updated_at)) as moment');
        $ledgerMoment = DB::table('bill_payment_allocations as allocation')
            ->join('bill_payments as payment', 'payment.id', '=', 'allocation.bill_payment_id')
            ->where('payment.status', 'paid')
            ->groupBy('allocation.transaction_id')
            ->selectRaw('allocation.transaction_id, max(coalesce(payment.paid_at, payment.updated_at)) as moment');
        $moment = 'case when tender.moment is null then ledger.moment when ledger.moment is null then tender.moment '
            .'when tender.moment >= ledger.moment then tender.moment else ledger.moment end';

        $bills = Transaction::query()
            ->leftJoinSub($tenderMoment, 'tender', 'tender.transaction_id', '=', 'transactions.id')
            ->leftJoinSub($ledgerMoment, 'ledger', 'ledger.transaction_id', '=', 'transactions.id')
            ->whereIn('transactions.warehouse_id', $warehouseIds)
            ->whereExists(fn ($dine) => $dine->select(DB::raw(1))->from('dine_orders')
                ->whereColumn('dine_orders.transaction_id', 'transactions.id'))
            ->where('transactions.payment_status', 'paid')
            // Bounds the scan: a bill is created before the month it is paid in.
            ->where('transactions.created_at', '<', $end)
            ->whereRaw("{$moment} >= ? and {$moment} < ?", [$start->toDateTimeString(), $end->toDateTimeString()]);

        $paid = (int) (clone $bills)->count();

        // A1 (#557): a bill counts as split when any of its splits has a paid part, whatever the split's status is
        // now — a cancel after a paid part keeps that part paid. #639: with item splits it may hold both kinds, so each
        // bill is classified once — per item if any paid part was an item part, else Bagi rata — inside one aggregate.
        $counts = DB::table('transactions as t')
            ->join('bill_split_transactions as link', 'link.transaction_id', '=', 't.id')
            ->join('bill_splits as split', 'split.id', '=', 'link.bill_split_id')
            ->join('bill_split_parts as part', 'part.bill_split_id', '=', 'split.id')
            ->where('part.status', 'paid')
            ->whereIn('t.id', (clone $bills)->select('transactions.id'))
            ->selectRaw("count(distinct t.id) as bills, count(distinct case when split.type = 'item' then t.id end) as item_bills")
            ->first();

        $split = (int) $counts->bills;
        $item = (int) $counts->item_bills;
        $equal = $split - $item;

        return [
            'month' => $start->format('Y-m'),
            'paid_bills' => $paid,
            'split_bills' => $split,
            'split_equal' => $equal,
            'split_item' => $item,
            'split_percent' => $paid === 0 ? null : round(100 * $split / $paid, 1),
        ];
    }
}
