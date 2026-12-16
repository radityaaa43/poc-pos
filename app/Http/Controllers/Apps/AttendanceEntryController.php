<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\AttendanceEntry;
use App\Models\Outlet;
use App\Services\AttendanceCorrectionService;
use App\Services\AttendanceRosterService;
use App\Services\AttendanceService;
use App\Services\OutletAccessService;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Absensi (manager): every entry of the active outlet, and the corrections to them. Needs `attendance-manage`. */
class AttendanceEntryController extends Controller
{
    private const STATUSES = ['open', 'done', 'missed', 'voided'];

    public function __construct(
        private readonly AttendanceCorrectionService $corrections,
        private readonly AttendanceRosterService $roster,
        private readonly OutletAccessService $outletAccessService,
    ) {}

    public function index(Request $request): Response
    {
        $input = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'user_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
        ]);

        $outlet = $this->outletAccessService->activeOutlet($request);
        $from = Carbon::createFromFormat('!Y-m-d', $input['from'] ?? now('Asia/Jakarta')->startOfWeek()->toDateString(), 'Asia/Jakarta');
        $to = Carbon::createFromFormat('!Y-m-d', $input['to'] ?? $from->copy()->addDays(6)->toDateString(), 'Asia/Jakarta');
        $timezone = config('app.timezone');

        // Day bounds are WIB whatever the app time zone is (BR-3); an entry belongs to the day it clocked in.
        $entries = $outlet ? AttendanceEntry::where('outlet_id', $outlet->id)
            ->where('clock_in_at', '>=', $from->copy()->setTimezone($timezone))
            ->where('clock_in_at', '<', $to->copy()->addDay()->setTimezone($timezone))
            ->when($input['user_id'] ?? null, fn ($query, $id) => $query->where('user_id', $id))
            ->orderByDesc('clock_in_at')
            ->get()
            ->filter(fn (AttendanceEntry $entry) => ! ($input['status'] ?? null) || $entry->status() === $input['status'])
            ->map(fn (AttendanceEntry $entry) => $this->row($entry))
            ->values() : collect();

        return Inertia::render('Dashboard/Attendance/Entries', [
            'outlet' => $outlet?->only(['id', 'name']),
            'filters' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'user_id' => isset($input['user_id']) ? (int) $input['user_id'] : null,
                'status' => $input['status'] ?? null,
            ],
            'entries' => $entries,
            'staff' => $outlet ? $this->roster->staffOf($outlet)->sortBy(fn ($user) => mb_strtolower($user->name))->values()->map->only(['id', 'name']) : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer']] + $this->rules(), $this->messages());

        $this->corrections->add($this->outlet($request), $request->user(), (int) $data['user_id'], $data['clock_in_at'], $data['clock_out_at'] ?? null, $data['reason']);

        return back()->with('success', __('messages.attendance.added'));
    }

    public function update(Request $request, AttendanceEntry $entry): RedirectResponse
    {
        $this->authorizeOutlet($request, $entry);
        $data = $request->validate($this->rules(), $this->messages());

        $this->corrections->correct($entry, $request->user(), $data['clock_in_at'], $data['clock_out_at'] ?? null, $data['reason']);

        return back()->with('success', __('messages.attendance.corrected'));
    }

    public function void(Request $request, AttendanceEntry $entry): RedirectResponse
    {
        $this->authorizeOutlet($request, $entry);
        $data = $request->validate(['reason' => $this->rules()['reason']], $this->messages());

        $this->corrections->void($entry, $request->user(), $data['reason']);

        return back()->with('success', __('messages.attendance.voided'));
    }

    /** @return array<string, list<string>> */
    private function rules(): array
    {
        $format = 'date_format:'.AttendanceCorrectionService::INPUT_FORMAT;

        return [
            'clock_in_at' => ['required', $format],
            'clock_out_at' => ['nullable', $format],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        $text = __('messages.attendance.reason_invalid');

        return ['reason.required' => $text, 'reason.string' => $text, 'reason.min' => $text, 'reason.max' => $text];
    }

    private function outlet(Request $request): Outlet
    {
        return $this->outletAccessService->activeOutlet($request) ?? abort(404);
    }

    /** Not the active outlet but any the manager can reach: an entry of another outlet answers 403 (AC-21). */
    private function authorizeOutlet(Request $request, AttendanceEntry $entry): void
    {
        abort_unless($this->outletAccessService->accessibleOutlets($request->user())->contains('id', $entry->outlet_id), 403);
    }

    private function row(AttendanceEntry $entry): array
    {
        $wib = fn (?CarbonInterface $time) => $time?->copy()->setTimezone('Asia/Jakarta');

        return [
            'id' => $entry->id,
            'user_id' => $entry->user_id,
            'name' => $entry->user_name,
            'date' => $wib($entry->clock_in_at)->format('Y-m-d'),
            'in' => AttendanceService::wibTime($entry->clock_in_at),
            'out' => $entry->clock_out_at ? AttendanceService::wibTime($entry->clock_out_at) : null,
            // The edit form's own values: `datetime-local` wants this shape.
            'in_at' => $wib($entry->clock_in_at)->format(AttendanceCorrectionService::INPUT_FORMAT),
            'out_at' => $wib($entry->clock_out_at)?->format(AttendanceCorrectionService::INPUT_FORMAT),
            'minutes' => $entry->minutes(),
            'status' => $entry->status(),
            'corrected' => $entry->corrected_at !== null,
            'added' => $entry->source === 'manager',
            'reason' => $entry->reason,
        ];
    }
}
