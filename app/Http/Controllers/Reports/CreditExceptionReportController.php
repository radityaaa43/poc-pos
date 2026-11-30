<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Warehouse;
use App\Services\CreditExceptionReportService;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class CreditExceptionReportController extends Controller
{
    /**
     * Approved credit exceptions of one outlet and month (#543, the REQ-007 exception metric).
     */
    public function index(Request $request, OutletAccessService $outletAccessService, CreditExceptionReportService $service)
    {
        $user = $request->user();
        $outlets = $outletAccessService->accessibleOutlets($user);
        $input = $request->validate([
            'outlet_id' => ['nullable', Rule::in($outlets->pluck('id'))],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        /** @var Outlet|null $outlet accessibleOutlets() returns an untyped Eloquent collection of outlets */
        $outlet = isset($input['outlet_id'])
            ? $outlets->firstWhere('id', (int) $input['outlet_id'])
            : $outletAccessService->activeOutlet($request);
        // A deactivated warehouse of an accessible outlet still holds past exceptions.
        $warehouseIds = $outlet
            ? Warehouse::where('outlet_id', $outlet->id)->pluck('id')->all()
            : $outletAccessService->warehousesFor($user)->pluck('id')->all();

        // "Outlet local time" is the app timezone: outlets have no timezone of their own.
        $timezone = config('app.timezone');
        $month = $input['month'] ?? now($timezone)->format('Y-m');
        $from = Carbon::parse($month.'-01', $timezone)->startOfMonth();
        $exceptions = $service->forMonth($warehouseIds, $from, $from->copy()->endOfMonth(), $this->perPage(20));

        return Inertia::render('Dashboard/Reports/CreditExceptions', [
            'filters' => ['outlet_id' => $outlet?->id, 'month' => $month],
            'outlets' => $outlets->map(fn ($accessible) => $accessible->only(['id', 'code', 'name']))->values(),
            'count' => $exceptions->total(),
            'exceptions' => $exceptions,
            // The page formats each decision in the app timezone, not the browser's.
            'timezone' => $timezone,
        ]);
    }
}
