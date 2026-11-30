<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Profit;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;

class SalesReportController extends Controller
{
    /**
     * Display the sales report.
     */
    public function index(Request $request, OutletAccessService $outletAccessService)
    {
        return Inertia::render('Dashboard/Reports/Sales', $this->reportData($request, $outletAccessService));
    }

    /**
     * Compute the sales report data.
     */
    public function reportData(Request $request, OutletAccessService $outletAccessService): array
    {
        $warehouseIds = $this->scopedWarehouseIds($request, $outletAccessService);
        $filters = [
            'start_date' => $request->input('start_date'),
            'end_date' => $request->input('end_date'),
            'invoice' => $request->input('invoice'),
            'cashier_id' => $request->input('cashier_id'),
            'customer_id' => $request->input('customer_id'),
            'warehouse_id' => $warehouseIds->contains((int) $request->input('warehouse_id')) ? $request->input('warehouse_id') : null,
        ];

        $baseListQuery = $this->applyFilters(
            Transaction::query()
                ->with(['cashier:id,name', 'customer:id,name', 'warehouse:id,code,name'])
                ->withSum('details as total_items', 'qty')
                ->withSum('profits as total_profit', 'total'),
            $filters,
            $warehouseIds
        )->orderByDesc('created_at');

        $transactions = (clone $baseListQuery)
            ->paginate(10)
            ->withQueryString();

        $aggregateQuery = $this->applyFilters(Transaction::query(), $filters, $warehouseIds);

        $totals = (clone $aggregateQuery)
            ->selectRaw('
                COUNT(*) as orders_count,
                COALESCE(SUM(grand_total), 0) as revenue_total,
                COALESCE(SUM(discount), 0) as discount_total
            ')
            ->first();

        // Sales paid after their shift closed, whatever the method: a breakdown inside the totals above, by the sale's own date.
        // The late amount is stored per sale (#531); an older row without it counts at its grand total and is an estimate.
        $paidAfterClose = (clone $aggregateQuery)
            ->where('payment_status', 'paid')
            ->whereNotNull('paid_after_close_at')
            ->selectRaw('COUNT(*) as bills_count, COALESCE(SUM(COALESCE(paid_after_close_amount, grand_total)), 0) as bills_total, COALESCE(SUM(CASE WHEN paid_after_close_amount IS NULL THEN 1 ELSE 0 END), 0) as estimated_count')
            ->first();

        $transactionIds = (clone $aggregateQuery)->pluck('id');

        $itemsSold = $transactionIds->isNotEmpty()
            ? TransactionDetail::whereIn('transaction_id', $transactionIds)->sum('qty')
            : 0;

        $profitTotal = $transactionIds->isNotEmpty()
            ? Profit::whereIn('transaction_id', $transactionIds)->sum('total')
            : 0;

        $summary = [
            'orders_count' => (int) ($totals->orders_count ?? 0),
            'revenue_total' => (int) ($totals->revenue_total ?? 0),
            'discount_total' => (int) ($totals->discount_total ?? 0),
            'items_sold' => (int) $itemsSold,
            'profit_total' => (int) $profitTotal,
            'average_order' => ($totals->orders_count ?? 0) > 0
                ? (int) round($totals->revenue_total / $totals->orders_count)
                : 0,
            'paid_after_close_count' => (int) ($paidAfterClose->bills_count ?? 0),
            'paid_after_close_total' => (int) ($paidAfterClose->bills_total ?? 0),
            'paid_after_close_estimated_count' => (int) ($paidAfterClose->estimated_count ?? 0),
        ];

        return [
            'transactions' => $transactions,
            'summary' => $summary,
            'filters' => $filters,
            'cashiers' => User::select('id', 'name')->orderBy('name')->get(),
            'customers' => Customer::select('id', 'name')->orderBy('name')->get(),
            'warehouses' => $outletAccessService->warehousesFor($request->user()),
        ];
    }

    /** The user's warehouses, narrowed to the active outlet. */
    protected function scopedWarehouseIds(Request $request, OutletAccessService $outletAccessService): Collection
    {
        $warehouses = $outletAccessService->warehousesFor($request->user());
        $activeOutlet = $outletAccessService->activeOutlet($request);

        return ($activeOutlet ? $warehouses->where('outlet_id', $activeOutlet->id) : $warehouses)->pluck('id');
    }

    /**
     * Apply table filters.
     */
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
