<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Services\OutletAccessService;
use App\Services\TaxReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class TaxReportController extends Controller
{
    /**
     * Display the tax report (#454): one outlet and one month in Asia/Jakarta (WIB).
     */
    public function index(Request $request, OutletAccessService $outletAccessService, TaxReportService $service)
    {
        $user = $request->user();
        $outlets = $outletAccessService->accessibleOutlets($user);
        $input = $request->validate([
            'outlet_id' => ['nullable', Rule::in($outlets->pluck('id'))],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        // The report is per outlet; there is no "all outlets" view.
        /** @var Outlet|null $outlet accessibleOutlets() returns an untyped Eloquent collection of outlets */
        $outlet = isset($input['outlet_id'])
            ? $outlets->firstWhere('id', (int) $input['outlet_id'])
            : $outletAccessService->activeOutlet($request);
        $warehouses = $outletAccessService->warehousesFor($user);
        $warehouseIds = ($outlet ? $warehouses->where('outlet_id', $outlet->id) : $warehouses)->pluck('id')->all();

        // The month is WIB whatever the app timezone is; stored timestamps are wall-clock in the app timezone.
        $month = $input['month'] ?? now('Asia/Jakarta')->format('Y-m');
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01', 'Asia/Jakarta')->startOfDay();
        $end = $start->copy()->addMonth();
        $timezone = config('app.timezone');
        $report = $service->build($warehouseIds, $start->setTimezone($timezone), $end->setTimezone($timezone));

        return Inertia::render('Dashboard/Reports/Tax', [
            'filters' => ['outlet_id' => $outlet?->id, 'month' => $month],
            'outlets' => $outlets->map(fn ($accessible) => $accessible->only(['id', 'code', 'name']))->values(),
            ...$report,
            'inclusiveReturns' => $report['inclusive_returns'],
        ]);
    }
}
