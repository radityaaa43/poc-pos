<?php

namespace App\Services;

use App\Models\Profit;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\TransactionDetail;

/**
 * A completed return takes back the profit its items made: their net revenue (the refund base of #545),
 * less the cost of the units that went back to stock. Cost is reversed only for restocked units, as a
 * running share per sale line, so all returns of a line add up to its cost exactly. One ledger row per
 * return; every report sums the ledger by sale.
 */
class SalesReturnProfitService
{
    /** Call inside the return's transaction, after forReturn(lock: true) and before any stock row. */
    public function reverse(SalesReturn $salesReturn, int $netRevenue): void
    {
        // items() and a query, not the property: Larastan cannot see the untyped SalesReturn relations.
        $restockedItems = $salesReturn->items()
            ->with('transactionDetail')
            ->where('restock_to_inventory', true)
            ->get();

        // A draft may hold the same sale line twice: one cost share per line.
        $restocked = $restockedItems
            ->groupBy('transaction_detail_id')
            ->map(fn ($items) => (int) $items->sum('qty_return'));

        $cost = 0;

        if ($restocked->isNotEmpty()) {
            $unitsBefore = $this->unitsRestockedBefore($salesReturn, $restocked->keys()->all());

            foreach ($restocked as $transactionDetailId => $unitsNow) {
                $detail = $restockedItems->firstWhere('transaction_detail_id', $transactionDetailId)?->transactionDetail;

                if (! $detail) {
                    continue;
                }

                // A line frozen before REQ-002 has no cost_total; only then does the buy-price fallback apply.
                $costTotal = $detail->cost_total ?? $this->legacyCost($detail);
                $before = (int) ($unitsBefore[$transactionDetailId] ?? 0);

                $cost += TransactionDetail::costOfUnits($costTotal, (int) $detail->qty, $before + $unitsNow)
                    - TransactionDetail::costOfUnits($costTotal, (int) $detail->qty, $before);
            }
        }

        Profit::create([
            'transaction_id' => $salesReturn->transaction_id,
            'total' => -($netRevenue - $cost),
        ]);
    }

    /**
     * Units of these sale lines already put back by completed returns. The current return is still a draft,
     * so it is left out without a `where id !=` (that pattern deadlocked on MySQL, #486).
     *
     * @param  array<int, int|string>  $transactionDetailIds
     * @return array<int, int>
     */
    // Plan §5: read without a lock. Two returns of one line at the same moment can disagree by at most Rp 1 of
    // rounding on its cumulative cost share — accepted rather than serialising every return.
    private function unitsRestockedBefore(SalesReturn $salesReturn, array $transactionDetailIds): array
    {
        return SalesReturnItem::query()
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->where('sales_returns.transaction_id', $salesReturn->transaction_id)
            ->where('sales_returns.status', 'completed')
            ->where('sales_return_items.restock_to_inventory', true)
            ->whereIn('sales_return_items.transaction_detail_id', $transactionDetailIds)
            ->groupBy('sales_return_items.transaction_detail_id')
            ->selectRaw('sales_return_items.transaction_detail_id, SUM(sales_return_items.qty_return) AS qty')
            ->pluck('qty', 'transaction_detail_id')
            ->mapWithKeys(fn ($qty, $id) => [(int) $id => (int) $qty])
            ->all();
    }

    /** A pre-REQ-002 line's cost, as the pre-release profit reversal read it: the product's buy price at sale time. */
    private function legacyCost(TransactionDetail $detail): int
    {
        $buyPrice = (int) ($detail->product()->value('buy_price') ?? 0);

        return (int) round($buyPrice * (float) ($detail->conversion_factor ?? 1)) * (int) $detail->qty;
    }
}
