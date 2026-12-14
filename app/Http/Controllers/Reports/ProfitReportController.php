<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Profit;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Services\OutletAccessService;
use App\Services\ProfitCost\ProfitCostLines;
use App\Services\ProfitCost\ProfitCostScope;
use App\Services\StockWasteReportService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ProfitReportController extends Controller
{
    public function index(Request $request, OutletAccessService $outletAccessService)
    {
        return Inertia::render('Dashboard/Reports/Profit', $this->reportData($request, $outletAccessService));
    }

    /**
     * Compute the profit report data.
     */
    public function reportData(Request $request, OutletAccessService $outletAccessService): array
    {
        $warehouseIds = $outletAccessService->warehousesFor($request->user())->pluck('id');
        $activeOutlet = $outletAccessService->activeOutlet($request);
        if ($activeOutlet) {
            $warehouseIds = $outletAccessService->warehousesFor($request->user())
                ->where('outlet_id', $activeOutlet->id)
                ->pluck('id');
        }
        $filters = [
            'start_date' => $request->input('start_date'),
            'end_date' => $request->input('end_date'),
            'invoice' => $request->input('invoice'),
            'cashier_id' => $request->input('cashier_id'),
            'customer_id' => $request->input('customer_id'),
            'warehouse_id' => $warehouseIds->contains((int) $request->input('warehouse_id')) ? $request->input('warehouse_id') : null,
        ];

        $baseQuery = $this->applyFilters(
            Transaction::query()
                ->with(['cashier:id,name', 'customer:id,name', 'warehouse:id,code,name'])
                ->withSum('profits as total_profit', 'total')
                ->withSum('details as total_items', 'qty'),
            $filters,
            $warehouseIds
        )->orderByDesc('created_at');

        $transactions = (clone $baseQuery)
            ->paginate(10)
            ->withQueryString();

        $transactionIds = (clone $baseQuery)->pluck('id');

        $profitTotal = $transactionIds->isNotEmpty()
            ? Profit::whereIn('transaction_id', $transactionIds)->sum('total')
            : 0;

        $revenueTotal = (clone $baseQuery)->sum('grand_total');

        $ordersCount = (clone $baseQuery)->count();

        $itemsSold = $transactionIds->isNotEmpty()
            ? TransactionDetail::whereIn('transaction_id', $transactionIds)->sum('qty')
            : 0;

        $bestTransaction = (clone $baseQuery)->get()->sortByDesc('total_profit')->first();

        $summary = [
            'profit_total' => (int) $profitTotal,
            'revenue_total' => (int) $revenueTotal,
            'orders_count' => (int) $ordersCount,
            'items_sold' => (int) $itemsSold,
            'average_profit' => $ordersCount > 0 ? (int) round($profitTotal / $ordersCount) : 0,
            'margin' => $revenueTotal > 0 ? round(($profitTotal / $revenueTotal) * 100, 2) : 0,
            'best_invoice' => $bestTransaction?->invoice,
            'best_profit' => (int) ($bestTransaction?->total_profit ?? 0),
        ];

        // Waste has no invoice, cashier or customer: under those filters the line would be a wrong number.
        $wasteHidden = filled($filters['invoice']) || filled($filters['cashier_id']) || filled($filters['customer_id']);
        $waste = $wasteHidden ? null : app(StockWasteReportService::class)->costTotal(
            $warehouseIds->all(),
            $filters['warehouse_id'] !== null ? (int) $filters['warehouse_id'] : null,
            $filters['start_date'],
            $filters['end_date'],
        );
        // Kept out of profit_total and margin: waste is its own line, never part of sales cost.
        $summary['waste_cost_total'] = $waste;
        $summary['profit_after_waste'] = $waste === null ? null : $summary['profit_total'] - $waste;

        // REQ-013: the cost lines after waste, and the net profit that is left when every one of them can be shown.
        $costs = app(ProfitCostLines::class)->compute(new ProfitCostScope(
            // The report's one active outlet; never a total across outlets (REQ-013 AC-30).
            outletIds: $activeOutlet ? [$activeOutlet->id] : [],
            start: $filters['start_date'] ?: null,
            end: $filters['end_date'] ?: null,
            // Without an outlet there is nothing to cost: the lines hide rather than read as 0.
            wholeOutlet: $activeOutlet !== null && ! $wasteHidden && ! filled($filters['warehouse_id']),
            transactionIds: $transactionIds,
        ));
        $summary['cost_lines'] = $costs['lines'];
        foreach ($costs['lines'] as $line) {
            $summary[$line['key'].'_total'] = $line['amount'];
        }
        $summary['net_profit'] = $summary['profit_after_waste'] === null || $costs['total'] === null
            ? null
            : $summary['profit_after_waste'] - $costs['total'];

        return [
            'transactions' => $transactions,
            'summary' => $summary,
            'filters' => $filters,
            'cashiers' => User::select('id', 'name')->orderBy('name')->get(),
            'customers' => Customer::select('id', 'name')->orderBy('name')->get(),
            'warehouses' => $outletAccessService->warehousesFor($request->user()),
        ];
    }

    protected function applyFilters($query, array $filters, $warehouseIds = null)
    {
        return $query->when($warehouseIds !== null, fn ($q) => $q->whereIn('warehouse_id', $warehouseIds))
            ->when($filters['invoice'] ?? null, fn ($q, $invoice) => $q->where('invoice', 'like', '%'.$invoice.'%'))
            ->when($filters['cashier_id'] ?? null, fn ($q, $cashier) => $q->where('cashier_id', $cashier))
            ->when($filters['customer_id'] ?? null, fn ($q, $customer) => $q->where('customer_id', $customer))
            ->when($filters['start_date'] ?? null, fn ($q, $start) => $q->whereDate('created_at', '>=', $start))
            ->when($filters['end_date'] ?? null, fn ($q, $end) => $q->whereDate('created_at', '<=', $end))
            ->when($filters['warehouse_id'] ?? null, fn ($q, $warehouse) => $q->where('warehouse_id', $warehouse));
    }
}
