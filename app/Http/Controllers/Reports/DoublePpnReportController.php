<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Warehouse;
use App\Services\DoublePpnReportService;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class DoublePpnReportController extends Controller
{
    /**
     * Display the double PPN report (#577). Read-only: the page lists the sales and writes nothing.
     */
    public function index(Request $request, OutletAccessService $outletAccessService, DoublePpnReportService $service)
    {
        $user = $request->user();
        $outlets = $outletAccessService->accessibleOutlets($user);
        $input = $request->validate([
            'outlet_id' => ['nullable', Rule::in($outlets->pluck('id'))],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50])],
        ]);

        /** @var Outlet|null $outlet accessibleOutlets() returns an untyped Eloquent collection of outlets */
        $outlet = isset($input['outlet_id'])
            ? $outlets->firstWhere('id', (int) $input['outlet_id'])
            : $outletAccessService->activeOutlet($request);
        // The outlet was checked against the user's access above; a deactivated warehouse of it still holds past data.
        $warehouseIds = $outlet
            ? Warehouse::where('outlet_id', $outlet->id)->pluck('id')->all()
            : $outletAccessService->warehousesFor($user)->pluck('id')->all();

        // "Month" is the app timezone, the "WIB" the other reports use; no dates means all history.
        $timezone = config('app.timezone');
        $startDate = $input['start_date'] ?? null;
        $endDate = $input['end_date'] ?? null;
        $report = $service->build(
            $warehouseIds,
            $startDate ? Carbon::parse($startDate, $timezone)->startOfDay() : null,
            $endDate ? Carbon::parse($endDate, $timezone)->endOfDay() : null,
        );

        $perPage = (int) ($input['per_page'] ?? 25);
        $page = max(1, (int) $request->input('page', 1));
        $sales = new LengthAwarePaginator(
            array_slice($report['rows'], ($page - 1) * $perPage, $perPage),
            count($report['rows']),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return Inertia::render('Dashboard/Reports/DoublePpn', [
            'filters' => ['outlet_id' => $outlet?->id, 'start_date' => $startDate, 'end_date' => $endDate],
            'outlets' => $outlets->map(fn ($accessible) => $accessible->only(['id', 'code', 'name']))->values(),
            'summary' => $report['summary'],
            'totals' => $report['totals'],
            'sales' => $sales,
        ]);
    }
}
