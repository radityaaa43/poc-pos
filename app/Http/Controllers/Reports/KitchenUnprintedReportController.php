<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Warehouse;
use App\Services\KitchenPrintTimelinessService;
use App\Services\KitchenUnprintedReportService;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class KitchenUnprintedReportController extends Controller
{
    /**
     * Display the unprinted kitchen tickets report (#555).
     */
    public function index(
        Request $request,
        OutletAccessService $outletAccessService,
        KitchenUnprintedReportService $service,
        KitchenPrintTimelinessService $timeliness,
    ) {
        $user = $request->user();
        $outlets = $outletAccessService->accessibleOutlets($user);
        $input = $request->validate([
            'outlet_id' => ['nullable', Rule::in($outlets->pluck('id'))],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        /** @var Outlet|null $outlet accessibleOutlets() returns an untyped Eloquent collection of outlets */
        $outlet = isset($input['outlet_id'])
            ? $outlets->firstWhere('id', (int) $input['outlet_id'])
            : $outletAccessService->activeOutlet($request);
        // The outlet was checked against the user's access above; a deactivated warehouse of it still holds past data.
        $warehouseIds = $outlet
            ? Warehouse::where('outlet_id', $outlet->id)->pluck('id')->all()
            : $outletAccessService->warehousesFor($user)->pluck('id')->all();

        // "Outlet local time" is the app timezone: outlets have no timezone of their own.
        $timezone = config('app.timezone');
        $startDate = $input['start_date'] ?? now($timezone)->startOfMonth()->toDateString();
        $endDate = $input['end_date'] ?? now($timezone)->endOfMonth()->toDateString();
        $from = Carbon::parse($startDate, $timezone)->startOfDay();
        $to = Carbon::parse($endDate, $timezone)->endOfDay();
        $report = $service->build($warehouseIds, $from, $to);
        // Same tickets, days and grace as the never-printed list, so the two numbers add up (#579).
        $onTime = $timeliness->build($warehouseIds, $from, $to, $report['days']);

        return Inertia::render('Dashboard/Reports/KitchenUnprinted', [
            'filters' => ['outlet_id' => $outlet?->id, 'start_date' => $startDate, 'end_date' => $endDate],
            'outlets' => $outlets->map(fn ($accessible) => $accessible->only(['id', 'code', 'name']))->values(),
            ...$report,
            'onTime' => $onTime,
        ]);
    }
}
