<?php

namespace App\Http\Controllers\Reports;

use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Services\ModifierMetricsService;
use App\Services\OutletAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** Sales per modifier option (REQ-008 AC-19) and its success metrics (REQ-008 BR-1..BR-6), with the sales report's scope. */
class ModifierSalesReportController extends SalesReportController
{
    public function index(Request $request, OutletAccessService $outletAccessService)
    {
        $metrics = app(ModifierMetricsService::class);
        $filters = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]) + ['start_date' => null, 'end_date' => null];

        $countedSales = $this->countedSales($request, $outletAccessService, $filters);
        $returned = $this->returnedByLine($countedSales);

        // BR-2 ignores the date filter: its windows are the fixed 30 days around each menu's set-up day.
        $valueSales = $this->countedSales($request, $outletAccessService, $filters, withDates: false);
        $valueReturned = $this->returnedByLine($valueSales);

        // Grouped by the names sold under, never the master, so a renamed or deleted option stays as it was.
        $rows = DB::table('transaction_detail_modifiers as sold')
            ->join('transaction_details as line', 'line.id', '=', 'sold.transaction_detail_id')
            ->leftJoinSub($returned, 'returned', 'returned.transaction_detail_id', '=', 'line.id')
            ->whereIn('line.transaction_id', $countedSales)
            ->groupBy('modifier_option_id', 'group_name', 'option_name')
            ->selectRaw('modifier_option_id, group_name, option_name,
                SUM(line.qty - COALESCE(returned.qty, 0)) as qty,
                SUM(sold.price_delta * (line.qty - COALESCE(returned.qty, 0))) as revenue')
            ->orderByDesc('revenue')->orderByDesc('qty')
            ->orderBy('group_name')->orderBy('option_name')->orderBy('modifier_option_id')
            ->paginate($this->perPage(50))
            ->withQueryString()
            ->through(fn (object $row) => [...(array) $row, 'qty' => (int) $row->qty, 'revenue' => (int) $row->revenue]);

        return Inertia::render('Dashboard/Reports/ModifierSales', [
            'rows' => $rows,
            'filters' => $filters,
            'usage' => $metrics->usage($countedSales, $returned, $this->metricMonths($filters)),
            'lineValue' => $metrics->lineValue($valueSales, $valueReturned),
        ]);
    }

    /**
     * The sales both the option table and the success metrics count: paid, and sales on credit from the moment
     * they are made; a failed or expired one was cancelled (BR-5).
     */
    protected function countedSales(Request $request, OutletAccessService $outletAccessService, array $filters, bool $withDates = true): Builder
    {
        return $this->applyFilters(
            Transaction::query()->where(fn ($sale) => $sale->where('payment_status', 'paid')
                ->orWhere(fn ($credit) => $credit->whereHas('receivable')->whereNotIn('payment_status', ['failed', 'expired']))),
            $withDates ? $filters : [],
            $this->scopedWarehouseIds($request, $outletAccessService)
        )->select('id'); // one column: it is also a subquery in every metric and the option table
    }

    /**
     * Per line, the completed returns of the counted sales: the quantity and the money a return took back.
     *
     * @return Builder<SalesReturnItem>
     */
    protected function returnedByLine(Builder $countedSales): Builder
    {
        return SalesReturnItem::query()
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->where('sales_returns.status', 'completed')
            ->whereIn('sales_returns.transaction_id', $countedSales)
            ->groupBy('transaction_detail_id')
            ->selectRaw('transaction_detail_id, SUM(qty_return) as qty, SUM(subtotal) as value');
    }

    /**
     * BR-1 shows whole months of the filter (WIB), or the current month and the five before; capped to the 24
     * newest months so a wide range never builds an unbounded list.
     *
     * @return list<string> Y-m, oldest first
     */
    protected function metricMonths(array $filters): array
    {
        $tz = config('app.timezone');
        $end = Carbon::parse($filters['end_date'] ?? 'now', $tz)->startOfMonth();
        $start = $filters['start_date'] !== null
            ? Carbon::parse($filters['start_date'], $tz)->startOfMonth()
            : $end->copy()->subMonths(5);
        if ($start->diffInMonths($end) > 23) {
            $start = $end->copy()->subMonths(23);
        }

        $months = [];
        for ($month = $start->copy(); $month->lessThanOrEqualTo($end); $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        return $months;
    }
}
