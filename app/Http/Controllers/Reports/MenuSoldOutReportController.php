<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Services\MenuSoldOutMetricService;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

class MenuSoldOutReportController extends Controller
{
    /**
     * Display the sold-out menu report (#709): the active outlet and one month in Asia/Jakarta (WIB).
     */
    public function index(Request $request, OutletAccessService $outletAccessService, MenuSoldOutMetricService $service)
    {
        $input = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $outlet = $outletAccessService->activeOutlet($request);
        $month = $input['month'] ?? now('Asia/Jakarta')->format('Y-m');
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01', 'Asia/Jakarta')->startOfDay();

        return Inertia::render('Dashboard/Reports/MenuSoldOut', [
            'filters' => ['month' => $month],
            'outlet' => $outlet?->only(['id', 'name']),
            'usage' => $outlet ? $service->usage($outlet, $start, $start->copy()->addMonth()) : null,
            'rejections' => $outlet ? $service->rejections($outlet, now()) : null,
        ]);
    }
}
