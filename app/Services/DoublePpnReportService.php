<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Read-only double PPN report (#577): paid sales made before the fixed code that were charged PPN on top of a
 * tax-inclusive price. The PPN is reconstructed from the tax type frozen on each line (the product's own for a line
 * from before the snapshot) and reconciled with the stored tax_total; a sale that does not reconcile is listed as
 * "needs checking", never counted.
 */
class DoublePpnReportService
{
    public function __construct(private readonly TaxService $taxService) {}

    /**
     * @param  array<int, int>  $warehouseIds
     * @return array{rows: array<int, array<string, mixed>>, summary: array<int, array<string, mixed>>, totals: array{confirmed: int, overcharge: int, needs_checking: int}}
     */
    public function build(array $warehouseIds, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        // Sales with tax_included > 0 come only from the fixed code, so the first one marks the cutoff (#576).
        $cutoff = Transaction::query()->where('tax_included', '>', 0)->min('created_at');

        $query = Transaction::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('payment_status', 'paid')
            ->where('tax_total', '>', 0)
            ->where('tax_included', 0)
            ->where(fn ($query) => $query->whereNull('tax_kind')->orWhere('tax_kind', '<>', 'pb1'))
            ->with([
                'details:id,transaction_id,product_id,price,tax_type,tax_rate',
                'details.product:id,tax_type,tax_rate',
                'warehouse:id,outlet_id',
            ])
            ->withExists(['salesReturns as returned' => fn ($query) => $query->where('status', 'completed')]);

        if ($cutoff !== null) {
            $query->where('created_at', '<', $cutoff);
        }
        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }
        if ($to !== null) {
            $query->where('created_at', '<=', $to);
        }

        $rows = [];
        $summary = [];
        $totals = ['confirmed' => 0, 'overcharge' => 0, 'needs_checking' => 0];

        // shortcut: affected rows held in memory (about 200 bytes each), chunk or push to SQL beyond roughly 100k affected sales.
        $query->chunkById(500, function ($sales) use (&$rows, &$summary, &$totals) {
            // Transaction::customer() carries no relation return type, so Larastan cannot see it; load the names here.
            $customers = Customer::whereIn('id', $sales->pluck('customer_id')->filter()->unique())
                ->pluck('name', 'id');
            foreach ($sales as $sale) {
                $row = $this->row($sale, $customers);
                if ($row === null) {
                    continue;
                }
                $rows[] = $row;

                if ($row['needs_checking']) {
                    $totals['needs_checking']++;

                    continue;
                }

                $totals['confirmed']++;
                $totals['overcharge'] += $row['overcharge'];
                $month = substr($row['date'], 0, 7);
                $key = $row['outlet_id'].'|'.$month;
                $summary[$key] ??= ['outlet_id' => $row['outlet_id'], 'month' => $month, 'sales' => 0, 'overcharge' => 0];
                $summary[$key]['sales']++;
                $summary[$key]['overcharge'] += $row['overcharge'];
            }
        });

        usort($rows, fn (array $a, array $b) => [$b['date'], $b['id']] <=> [$a['date'], $a['id']]);
        usort($summary, fn (array $a, array $b) => [$a['outlet_id'], $a['month']] <=> [$b['outlet_id'], $b['month']]);

        return ['rows' => $rows, 'summary' => $summary, 'totals' => $totals];
    }

    /**
     * One sale, classified: a confirmed double charge (exact overcharge) or one that needs checking (no amount).
     *
     * @param  Collection<int, string>  $customers  customer id => name for this chunk
     * @return array<string, mixed>|null null when the sale was not charged PPN twice
     */
    private function row(Transaction $sale, Collection $customers): ?array
    {
        $createdAt = $sale->created_at;
        if ($createdAt === null) {
            return null;
        }

        $rate = (float) $sale->tax_rate;
        $recomputed = 0;
        $allExclusive = 0;
        $included = 0;
        $hasInclusive = false;

        foreach ($sale->details as $detail) {
            $price = (int) $detail->price;
            if ($price <= 0) {
                continue;
            }
            // The line's own stamp wins (#582): a product edited after the sale cannot change what it was charged.
            $type = $detail->chargedTaxType();
            $lineRate = $detail->chargedTaxRate();
            $recomputed += (int) $this->taxService->calculateLineItem($price, $type, $lineRate)['tax_amount'];
            $allExclusive += (int) $this->taxService->calculateLineItem($price, 'exclusive', $lineRate)['tax_amount'];
            if ($type === 'inclusive') {
                $hasInclusive = true;
                $included += (int) $this->taxService->calculateLineItem($price, 'inclusive', $lineRate)['tax_amount'];
            }
        }

        // Shipping and the service charge were taxed at the sale's stored effective rate.
        $onTop = (int) round((int) $sale->shipping_cost * $rate / 100) + (int) round((int) $sale->service_charge * $rate / 100);
        $recomputed += $onTop;
        $allExclusive += $onTop;
        $stored = (int) $sale->tax_total;

        $confirmed = $stored === $recomputed && $hasInclusive;
        $needsChecking = ! $confirmed && ($hasInclusive || $stored < $allExclusive);
        if (! $confirmed && ! $needsChecking) {
            return null;
        }

        return [
            'id' => $sale->id,
            'date' => $createdAt->format('Y-m-d'),
            'invoice' => $sale->invoice,
            'outlet_id' => (int) $sale->warehouse->outlet_id,
            'customer' => $customers->get((int) $sale->customer_id),
            'grand_total' => (int) $sale->grand_total,
            'overcharge' => $confirmed ? $included : null,
            'should_have_been' => $confirmed ? (int) $sale->grand_total - $included : null,
            'returned' => (bool) $sale->getAttribute('returned'),
            'needs_checking' => $needsChecking,
        ];
    }
}
