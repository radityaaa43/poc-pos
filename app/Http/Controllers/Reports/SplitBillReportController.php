<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Warehouse;
use App\Services\OutletAccessService;
use App\Services\SplitBillReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** REQ-009 success metric "Split bill": the split share of the paid table bills, per outlet and month. */
class SplitBillReportController extends Controller
{
    public function index(Request $request, OutletAccessService $outletAccessService, SplitBillReportService $service)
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
        // The outlet was checked against the user's access above; a deactivated warehouse of it still holds history.
        $warehouseIds = $outlet
            ? Warehouse::where('outlet_id', $outlet->id)->pluck('id')->all()
            : $outletAccessService->warehousesFor($user)->pluck('id')->all();

        // "WIB" is the app timezone: outlets have no timezone of their own.
        $timezone = config('app.timezone');
        $month = isset($input['month'])
            ? Carbon::parse($input['month'].'-01', $timezone)
            : now($timezone);

        return Inertia::render('Dashboard/Reports/SplitBill', [
            'filters' => [
                'month' => $month->format('Y-m'),
                'outlet_id' => $outlet?->id,
            ],
            'outlets' => $outlets->map->only(['id', 'code', 'name'])->values(),
            'summary' => $service->monthSummary($warehouseIds, $month),
        ]);
    }
}
