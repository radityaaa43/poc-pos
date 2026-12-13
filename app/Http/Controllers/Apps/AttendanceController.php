<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\AttendanceEntry;
use App\Services\AttendanceService;
use App\Services\OutletAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    public function clockIn(Request $request, OutletAccessService $outlets, AttendanceService $service): RedirectResponse
    {
        $outlet = $outlets->activeOutlet($request);

        if (! $outlet) {
            return $this->flash('error', __('messages.attendance.no_outlet'));
        }

        $result = $service->clockIn($request->user(), $outlet);

        return $result instanceof AttendanceEntry
            ? $this->flash('success', __('messages.attendance.clocked_in', ['time' => AttendanceService::wibTime($result->clock_in_at)]))
            : $this->flash('error', $result);
    }

    public function clockOut(Request $request, AttendanceService $service): RedirectResponse
    {
        $result = $service->clockOut($request->user());

        return $result instanceof AttendanceEntry
            ? $this->flash('success', __('messages.attendance.clocked_out', [
                'time' => AttendanceService::wibTime($result->clock_out_at),
                'duration' => AttendanceService::duration($result->minutes()),
            ]))
            : $this->flash('error', $result);
    }

    /**
     * The clock button sits in every layout and toasts this itself. A page that toasts `flash.success` or
     * `flash.error` would show the same message twice, so it has its own flash key.
     */
    private function flash(string $type, string $message): RedirectResponse
    {
        return back()->with('attendance', ['type' => $type, 'message' => $message]);
    }

    /** Absensi saya: the signed-in user's entries for one WIB month (AC-07). */
    public function mine(Request $request): Response
    {
        $input = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        // The month is WIB whatever the app timezone is; stored timestamps are in the app timezone.
        $month = $input['month'] ?? now('Asia/Jakarta')->format('Y-m');
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01', 'Asia/Jakarta')->startOfDay();
        $timezone = config('app.timezone');

        $entries = AttendanceEntry::where('user_id', $request->user()->id)
            ->where('clock_in_at', '>=', $start->copy()->setTimezone($timezone))
            ->where('clock_in_at', '<', $start->copy()->addMonth()->setTimezone($timezone))
            ->with('outlet:id,name')
            ->orderByDesc('clock_in_at')
            ->get()
            ->map(fn (AttendanceEntry $entry) => [
                'id' => $entry->id,
                'date' => $entry->clock_in_at->copy()->setTimezone('Asia/Jakarta')->format('Y-m-d'),
                'outlet' => $entry->outlet->name,
                'in' => AttendanceService::wibTime($entry->clock_in_at),
                'out' => $entry->clock_out_at ? AttendanceService::wibTime($entry->clock_out_at) : null,
                'minutes' => $entry->minutes(),
                'status' => $entry->status(),
                'corrected' => $entry->corrected_at !== null,
                'added' => $entry->source === 'manager',
            ]);

        return Inertia::render('Dashboard/Attendance/Mine', [
            'filters' => ['month' => $month],
            'entries' => $entries,
        ]);
    }
}
