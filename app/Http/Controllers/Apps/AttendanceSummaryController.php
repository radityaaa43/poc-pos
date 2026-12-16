<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Services\AttendanceRosterService;
use App\Services\AttendanceSummaryService;
use App\Services\OutletAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Rekap absensi (manager): one month of the active outlet, per staff member. Needs `attendance-manage`, like the entries. */
class AttendanceSummaryController extends Controller
{
    public function __construct(
        private readonly AttendanceSummaryService $summary,
        private readonly OutletAccessService $outletAccessService,
    ) {}

    public function index(Request $request): Response
    {
        $input = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        $month = $input['month'] ?? now(AttendanceRosterService::TIMEZONE)->format('Y-m');
        $outlet = $this->outletAccessService->activeOutlet($request);
        $result = $outlet
            ? $this->summary->month($outlet, CarbonImmutable::createFromFormat('!Y-m', $month, AttendanceRosterService::TIMEZONE))
            : ['rows' => [], 'totals' => $this->summary->totals(collect())];

        return Inertia::render('Dashboard/Attendance/Summary', [
            'outlet' => $outlet?->only(['id', 'name']),
            'filters' => ['month' => $month],
        ] + $result);
    }
}
