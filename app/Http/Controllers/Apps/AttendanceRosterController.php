<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Services\AttendanceRosterService;
use App\Services\OutletAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/** Jadwal kerja (REQ-015): the week grid of the active outlet. Writes need `attendance-roster-manage`. */
class AttendanceRosterController extends Controller
{
    private const MANAGE = 'attendance-roster-manage';

    public function __construct(
        private readonly AttendanceRosterService $rosterService,
        private readonly OutletAccessService $outletAccessService,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $outlet = $this->outletAccessService->activeOutlet($request);
        // Not validate(): a refusal on a GET goes back to the same page. A bad week is this week.
        $week = $request->query('week');
        $monday = AttendanceRosterService::mondayOf(
            is_string($week) && Validator::make(['week' => $week], ['week' => 'date_format:Y-m-d'])->passes() ? $week : null,
        );
        $canEdit = $user->can(self::MANAGE);

        return Inertia::render('Dashboard/Attendance/Roster', [
            'outlet' => $outlet?->only(['id', 'name']),
            'week' => $monday->toDateString(),
            'days' => collect(range(0, 6))->map(fn (int $day) => $monday->addDays($day)->toDateString())->all(),
            'today' => AttendanceRosterService::today(),
            'canEdit' => (bool) ($outlet && $canEdit),
            'rows' => $outlet ? $this->rosterService->rows($outlet, $user, $monday, $canEdit) : [],
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i'],
        ]);

        $this->rosterService->save($this->outlet($request), $request->user(), (int) $data['user_id'], $data['work_date'], $data['start'], $data['end']);

        return back()->with('success', __('messages.attendance_roster.saved'));
    }

    public function clear(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules());

        $this->rosterService->clear($this->outlet($request), $request->user(), (int) $data['user_id'], $data['work_date']);

        return back()->with('success', __('messages.attendance_roster.cleared'));
    }

    /** @return array<string, list<string>> */
    private function rules(): array
    {
        return ['user_id' => ['required', 'integer'], 'work_date' => ['required', 'date_format:Y-m-d']];
    }

    /** Only the active outlet is written to; with none there is nothing to schedule. */
    private function outlet(Request $request): Outlet
    {
        return $this->outletAccessService->activeOutlet($request) ?? abort(404);
    }
}
