<?php

namespace App\Services;

use App\Models\SalesReturn;
use App\Models\Transaction;
use Carbon\CarbonInterface;

/**
 * Read-only tax report (#454, REQ-010 J3): for one outlet-month the tax base, service charge and tax
 * collected per kind (PPN, PB1), less what completed returns gave back.
 *
 * The base is the amount the tax was computed on, stored in `transactions.tax_base` (BR-2). Sales from
 * before release have none: they get their own row with the base derived from the stored totals, so a
 * mixed month stays honest (plan A1). Every figure comes from stored columns; nothing is recomputed
 * from products or settings, so changing a setting cannot move a past month.
 */
class TaxReportService
{
    /** The report keys in display order; `preRelease` rows are old PPN sales without a stored base. */
    public const ROWS = ['ppn', 'preRelease', 'pb1', 'total'];

    /**
     * @param  array<int, int>  $warehouseIds
     * @return array{report: array<string, array<string, int>>, empty: bool, inclusive_returns: int}
     */
    public function build(array $warehouseIds, CarbonInterface $from, CarbonInterface $to): array
    {
        $sales = Transaction::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('payment_status', 'paid')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->selectRaw("COALESCE(tax_kind, 'ppn') as kind")
            ->selectRaw('CASE WHEN tax_base IS NULL THEN 1 ELSE 0 END as pre_release')
            ->selectRaw('COUNT(*) as bills')
            ->selectRaw("SUM(CASE WHEN tax_base IS NULL
                THEN grand_total - tax_total - COALESCE(service_charge, 0)
                    - CASE WHEN tax_kind = 'pb1' THEN COALESCE(shipping_cost, 0) ELSE 0 END
                ELSE tax_base END) as base")
            ->selectRaw('SUM(COALESCE(service_charge, 0)) as service')
            ->selectRaw('SUM(tax_total) as tax')
            ->groupByRaw("COALESCE(tax_kind, 'ppn'), CASE WHEN tax_base IS NULL THEN 1 ELSE 0 END")
            ->get();

        $returns = SalesReturn::query()
            ->join('transactions', 'transactions.id', '=', 'sales_returns.transaction_id')
            ->whereIn('transactions.warehouse_id', $warehouseIds)
            ->where('transactions.payment_status', 'paid')
            ->where('sales_returns.status', 'completed')
            ->where('sales_returns.completed_at', '>=', $from)
            ->where('sales_returns.completed_at', '<', $to)
            ->selectRaw("COALESCE(transactions.tax_kind, 'ppn') as kind")
            ->selectRaw('CASE WHEN transactions.tax_base IS NULL THEN 1 ELSE 0 END as pre_release')
            // #453 stores total_return_amount as items - discount_deducted + service_refunded + tax_refunded. Service is
            // subtracted only for pre-release rows (whose derived base is after service), because stored-PPN and PB1
            // bases include the service. The discount is added back only for the stored-ppn row (its base is
            // pre-discount), else a fully returned discounted sale leaves net_base = the discount.
            ->selectRaw("SUM(sales_returns.total_return_amount - COALESCE(sales_returns.tax_refunded, 0)
                - COALESCE(sales_returns.tax_included_refunded, 0)
                - CASE WHEN transactions.tax_base IS NULL THEN COALESCE(sales_returns.service_refunded, 0) ELSE 0 END
                + CASE WHEN transactions.tax_base IS NOT NULL AND COALESCE(transactions.tax_kind, 'ppn') = 'ppn'
                    THEN COALESCE(sales_returns.discount_deducted, 0) ELSE 0 END) as returned_base")
            ->selectRaw('SUM(COALESCE(sales_returns.service_refunded, 0)) as returned_service')
            ->selectRaw('SUM(COALESCE(sales_returns.tax_refunded, 0) + COALESCE(sales_returns.tax_included_refunded, 0)) as returned_tax')
            ->groupByRaw("COALESCE(transactions.tax_kind, 'ppn'), CASE WHEN transactions.tax_base IS NULL THEN 1 ELSE 0 END")
            ->get();

        // BR-3: only returns recorded before #611 lack tax_included_refunded, so only they warn; #613 nets the rest.
        $inclusiveReturns = SalesReturn::query()
            ->join('transactions', 'transactions.id', '=', 'sales_returns.transaction_id')
            ->whereIn('transactions.warehouse_id', $warehouseIds)
            ->where('transactions.payment_status', 'paid')
            ->where('sales_returns.status', 'completed')
            ->where('sales_returns.completed_at', '>=', $from)
            ->where('sales_returns.completed_at', '<', $to)
            ->where('transactions.tax_included', '>', 0)
            ->whereNull('sales_returns.tax_included_refunded')
            ->count();

        $rows = ['ppn' => $this->blank(), 'preRelease' => $this->blank(), 'pb1' => $this->blank()];
        foreach ($sales->toArray() as $sale) {
            $row = &$rows[$this->bucket($sale)];
            $row['bills'] += (int) $sale['bills'];
            $row['base'] += (int) $sale['base'];
            $row['service'] += (int) $sale['service'];
            $row['tax'] += (int) $sale['tax'];
            unset($row);
        }
        foreach ($returns->toArray() as $return) {
            $row = &$rows[$this->bucket($return)];
            $row['returned_base'] += (int) $return['returned_base'];
            $row['returned_service'] += (int) $return['returned_service'];
            $row['returned_tax'] += (int) $return['returned_tax'];
            unset($row);
        }
        foreach ($rows as $key => $row) {
            $rows[$key]['net_base'] = $row['base'] - $row['returned_base'];
            $rows[$key]['net_service'] = $row['service'] - $row['returned_service'];
            $rows[$key]['net_tax'] = $row['tax'] - $row['returned_tax'];
        }

        $total = $this->blank();
        foreach ($rows as $row) {
            foreach (array_keys($total) as $field) {
                $total[$field] += $row[$field];
            }
        }
        $rows['total'] = $total;

        return [
            'report' => $rows,
            'empty' => $total['bills'] === 0 && $total['returned_base'] === 0
                && $total['returned_service'] === 0 && $total['returned_tax'] === 0,
            'inclusive_returns' => $inclusiveReturns,
        ];
    }

    /** @return array<string, int> */
    private function blank(): array
    {
        return [
            'bills' => 0, 'base' => 0, 'service' => 0, 'tax' => 0,
            'returned_base' => 0, 'returned_service' => 0, 'returned_tax' => 0,
            'net_base' => 0, 'net_service' => 0, 'net_tax' => 0,
        ];
    }

    /** A pre-release sale's own row, whatever its kind; otherwise PPN or PB1. */
    private function bucket(array $row): string
    {
        if ((int) $row['pre_release'] === 1) {
            return 'preRelease';
        }

        return (string) $row['kind'] === 'pb1' ? 'pb1' : 'ppn';
    }
}
