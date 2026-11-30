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
        $paidMoment = 'coalesce('
            .'(select max(coalesce(t.paid_at, t.updated_at)) from transaction_tenders t'
            ." where t.transaction_id = transactions.id and t.payment_status = 'paid'),"
            .'(select max(coalesce(p.paid_at, p.updated_at)) from bill_payment_allocations a'
            .' join bill_payments p on p.id = a.bill_payment_id'
            ." where a.transaction_id = transactions.id and p.status = 'paid'))";

        $bills = Transaction::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereHas('dineOrder')
            ->where('payment_status', 'paid')
            // Bounds the scan: a bill is created before the month it is paid in.
            ->where('created_at', '<', $end)
            ->whereRaw("{$paidMoment} >= ? and {$paidMoment} < ?", [$start->toDateTimeString(), $end->toDateTimeString()]);

        $paid = (int) (clone $bills)->count();

        // A1 (#557): a bill counts as split when any of its splits has a paid part, whatever the split's status is
        // now — a cancel after a paid part keeps that part paid. One group-by gives both types.
        $byType = DB::table('transactions as t')
            ->join('bill_split_transactions as link', 'link.transaction_id', '=', 't.id')
            ->join('bill_splits as split', 'split.id', '=', 'link.bill_split_id')
            ->join('bill_split_parts as part', 'part.bill_split_id', '=', 'split.id')
            ->where('part.status', 'paid')
            ->whereIn('t.id', (clone $bills)->select('id'))
            ->groupBy('split.type')
            ->selectRaw('split.type, count(distinct t.id) as bills')
            ->get()
            ->mapWithKeys(fn (object $row) => [$row->type => (int) $row->bills]);

        $equal = (int) ($byType['equal'] ?? 0);
        $item = (int) ($byType['item'] ?? 0);
        $split = $equal + $item;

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
