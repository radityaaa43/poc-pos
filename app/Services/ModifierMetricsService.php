<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * REQ-008 success metrics: "Pemakaian" (BR-1) and "Nilai baris" (BR-2) of the modifier report.
 *
 * Read-only. Both metrics read the counted sales the option report already builds (#485) and three stored row
 * sets: counted lines (transaction_details), the day a menu first got a modifier (product_modifier_group.created_at,
 * after the #609 migration) and completed returns (sales_return_items) to net a returned line (BR-4).
 */
class ModifierMetricsService
{
    /**
     * BR-1: per month (stored wall time), of the counted lines of menus that had modifier groups when sold, how many
     * carry a paid option. The denominator includes a line of such a menu with no option chosen; an undated link
     * counts the line when the menu still has a link today (BR-6, A1).
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder<*>  $returned  per-line completed returns: transaction_detail_id, qty, value
     * @param  list<string>  $months  Y-m, oldest first
     * @return list<array{month: string, total: int, paid: int}>
     */
    public function usage(Builder $countedSales, $returned, array $months): array
    {
        if ($months === []) {
            return [];
        }

        $rows = DB::table('transaction_details as line')
            ->join('transactions as sale', 'sale.id', '=', 'line.transaction_id')
            ->leftJoinSub($returned, 'returned', 'returned.transaction_detail_id', '=', 'line.id')
            ->whereIn('line.transaction_id', $countedSales)
            // BR-4: a fully returned line is not counted (a part-returned one still is).
            ->whereRaw('line.qty > COALESCE(returned.qty, 0)')
            ->whereRaw('SUBSTR(sale.created_at, 1, 7) BETWEEN ? AND ?', [$months[0], end($months)])
            ->where(fn ($line) => $line
                // A line that carries chosen options is always a line of a modifier menu.
                ->whereExists(fn ($sold) => $sold->select(DB::raw(1))->from('transaction_detail_modifiers')
                    ->whereColumn('transaction_detail_modifiers.transaction_detail_id', 'line.id'))
                // Otherwise the menu had groups when it was sold, or has an undated link from before the migration.
                ->orWhereExists(fn ($link) => $link->select(DB::raw(1))->from('product_modifier_group as link')
                    ->whereColumn('link.product_id', 'line.product_id')
                    ->where(fn ($dated) => $dated->whereNull('link.created_at')
                        ->orWhereColumn('link.created_at', '<=', 'sale.created_at'))))
            ->groupByRaw('SUBSTR(sale.created_at, 1, 7)')
            ->selectRaw('SUBSTR(sale.created_at, 1, 7) as month, COUNT(*) as total, SUM(CASE WHEN line.modifier_total > 0 THEN 1 ELSE 0 END) as paid')
            ->get()
            ->keyBy('month');

        return array_map(fn (string $month) => [
            'month' => $month,
            'total' => (int) ($rows[$month]->total ?? 0),
            'paid' => (int) ($rows[$month]->paid ?? 0),
        ], $months);
    }

    /**
     * BR-2: the average line value of each menu with modifier groups, over the 30 whole days before and after the
     * day its first modifier was set up, weighted by lines (not by menus). A line counts at its stored
     * transaction_details.price (the line total, option prices included, before bill-level discounts) minus a
     * completed return's value; a fully returned line drops out (BR-4). Links without a set-up date are skipped.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder<*>  $returned  per-line completed returns: transaction_detail_id, qty, value
     * @return array{menus: list<array<string, mixed>>, total: array{before: array{lines: int, average: int|null}, after: array{lines: int, average: int|null}}}
     */
    public function lineValue(Builder $countedSales, $returned): array
    {
        $setups = DB::table('product_modifier_group')
            ->whereNotNull('created_at')
            ->groupBy('product_id')
            ->selectRaw('product_id, MIN(created_at) as setup_at')
            ->get()
            ->keyBy('product_id');

        if ($setups->isEmpty()) {
            return ['menus' => [], 'total' => ['before' => $this->window(0, 0), 'after' => $this->window(0, 0)]];
        }

        $tz = config('app.timezone');
        $today = Carbon::now($tz)->toDateString();
        $earliest = $setups
            ->map(fn (object $row) => Carbon::parse($row->setup_at, $tz)->startOfDay()->subDays(30)->toDateString())
            ->sort()->first();

        // Q3: a menu's counted lines per day, in rupiah net of completed returns.
        $lines = DB::table('transaction_details as line')
            ->join('transactions as sale', 'sale.id', '=', 'line.transaction_id')
            ->join('products as menu', 'menu.id', '=', 'line.product_id')
            ->leftJoinSub($returned, 'returned', 'returned.transaction_detail_id', '=', 'line.id')
            ->whereIn('line.transaction_id', $countedSales)
            ->whereIn('line.product_id', $setups->keys()->all())
            ->whereRaw('line.qty > COALESCE(returned.qty, 0)')
            ->whereRaw('SUBSTR(sale.created_at, 1, 10) BETWEEN ? AND ?', [$earliest, $today])
            ->groupByRaw('line.product_id, menu.title, SUBSTR(sale.created_at, 1, 10)')
            // `lines` is a reserved word on MySQL 8 (LOAD DATA), so the aliases are line_count/amount.
            ->selectRaw('line.product_id, menu.title, SUBSTR(sale.created_at, 1, 10) as day, COUNT(*) as line_count, SUM(line.price - COALESCE(returned.value, 0)) as amount')
            ->get()
            ->groupBy('product_id');

        $menus = [];
        $total = ['before' => [0, 0], 'after' => [0, 0]];

        foreach ($setups as $productId => $setup) {
            $day = Carbon::parse($setup->setup_at, $tz)->startOfDay();
            $beforeStart = $day->copy()->subDays(30)->toDateString();
            $beforeEnd = $day->copy()->subDay()->toDateString();
            $afterEnd = $day->copy()->addDays(29)->toDateString();

            $before = ['lines' => 0, 'value' => 0];
            $after = ['lines' => 0, 'value' => 0];
            foreach ($lines->get($productId, []) as $row) {
                $count = (int) $row->line_count;
                $value = (int) $row->amount;
                if ($row->day >= $beforeStart && $row->day <= $beforeEnd) {
                    $before['lines'] += $count;
                    $before['value'] += $value;
                } elseif ($row->day >= $day->toDateString() && $row->day <= $afterEnd) {
                    $after['lines'] += $count;
                    $after['value'] += $value;
                }
            }
            if ($before['lines'] === 0 && $after['lines'] === 0) {
                continue;
            }

            $total['before'][0] += $before['lines'];
            $total['before'][1] += $before['value'];
            $total['after'][0] += $after['lines'];
            $total['after'][1] += $after['value'];

            $menus[] = [
                'product_id' => (int) $productId,
                'name' => (string) data_get($lines->get($productId)?->first(), 'title', ''),
                'before' => $this->window($before['lines'], $before['value']),
                'after' => $this->window($after['lines'], $after['value']),
            ];
        }

        usort($menus, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        return [
            'menus' => $menus,
            'total' => [
                'before' => $this->window($total['before'][0], $total['before'][1]),
                'after' => $this->window($total['after'][0], $total['after'][1]),
            ],
        ];
    }

    /** @return array{lines: int, average: int|null} */
    private function window(int $lines, int $value): array
    {
        return ['lines' => $lines, 'average' => $lines === 0 ? null : (int) round($value / $lines)];
    }
}
