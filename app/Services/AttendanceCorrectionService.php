<?php

namespace App\Services;

use App\Models\AttendanceEntry;
use App\Models\Outlet;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Managers correct, add and void attendance entries (REQ-015 T3). Same lock order as AttendanceService: the staff
 * member's `users` row first, then the entry, so a correction can't race their clock-in or clock-out.
 */
class AttendanceCorrectionService
{
    /** The `datetime-local` value a manager sends: WIB wall clock. */
    public const INPUT_FORMAT = 'Y-m-d\TH:i';

    private const MAX_MINUTES = 24 * 60;

    public function __construct(private readonly AuditLogService $auditLogService) {}

    /** A manager's WIB input as a time in the app time zone, which is how timestamps are stored. */
    public static function parse(string $value): Carbon
    {
        return Carbon::createFromFormat(self::INPUT_FORMAT, $value, 'Asia/Jakarta')->setTimezone(config('app.timezone'));
    }

    public function add(Outlet $outlet, User $actor, int $userId, string $in, ?string $out, string $reason): AttendanceEntry
    {
        $staff = User::whereKey($userId)->whereIn('users.id', $outlet->users()->select('users.id'))->first()
            ?? throw ValidationException::withMessages(['user_id' => __('messages.attendance.foreign_user')]);
        $this->refuseOwn($actor, $staff->id, 'user_id');

        return DB::transaction(function () use ($outlet, $actor, $staff, $in, $out, $reason) {
            User::whereKey($staff->id)->lockForUpdate()->first();

            [$start, $end] = $this->checked($staff->id, $in, $out);

            $entry = AttendanceEntry::create([
                'outlet_id' => $outlet->id, 'user_id' => $staff->id, 'user_name' => $staff->name,
                'clock_in_at' => $start, 'clock_out_at' => $end, 'source' => 'manager', 'reason' => $reason,
            ]);
            $this->audit('attendance.added', $actor, $entry, null, $this->times($entry));

            return $entry;
        });
    }

    public function correct(AttendanceEntry $entry, User $actor, string $in, ?string $out, string $reason): void
    {
        $this->refuseOwn($actor, $entry->user_id, 'entry');

        DB::transaction(function () use ($entry, $actor, $in, $out, $reason) {
            $entry = $this->lock($entry);
            // A correction fixes a time; taking the clock-out away would reopen a closed entry.
            if ($entry->clock_out_at && $out === null) {
                throw ValidationException::withMessages(['clock_out_at' => __('messages.attendance.clock_out_kept')]);
            }

            [$start, $end] = $this->checked($entry->user_id, $in, $out, $entry->id);

            $before = $this->times($entry);
            $entry->update([
                'clock_in_at' => $start, 'clock_out_at' => $end,
                'corrected_at' => now(), 'corrected_by' => $actor->id, 'reason' => $reason,
            ]);
            $this->audit('attendance.corrected', $actor, $entry, $before, $this->times($entry));
        });
    }

    public function void(AttendanceEntry $entry, User $actor, string $reason): void
    {
        $this->refuseOwn($actor, $entry->user_id, 'entry');

        DB::transaction(function () use ($entry, $actor, $reason) {
            $entry = $this->lock($entry);

            $entry->update(['voided_at' => now(), 'voided_by' => $actor->id, 'reason' => $reason]);
            $this->audit('attendance.voided', $actor, $entry, $this->times($entry), null);
        });
    }

    /** Locks the staff member's row, then the entry; a voided entry is final. */
    private function lock(AttendanceEntry $entry): AttendanceEntry
    {
        User::whereKey($entry->user_id)->lockForUpdate()->first();
        $entry = AttendanceEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();

        if ($entry->voided_at) {
            throw ValidationException::withMessages(['entry' => __('messages.attendance.voided_locked')]);
        }

        return $entry;
    }

    /** Only a super-admin may touch their own entries (REQ-015 AC-20). */
    private function refuseOwn(User $actor, int $staffId, string $field): void
    {
        if ($actor->id === $staffId && ! $actor->isSuperAdmin()) {
            throw ValidationException::withMessages([$field => __('messages.attendance.own_entry')]);
        }
    }

    /**
     * Refuses an impossible pair of times (AC-18) and returns them in the app time zone. An entry with no clock-out
     * counts as running until now, so it can't hide behind another entry.
     *
     * @return array{0: Carbon, 1: ?Carbon}
     */
    private function checked(int $userId, string $in, ?string $out, ?int $ignoreId = null): array
    {
        $start = self::parse($in);
        $end = $out ? self::parse($out) : null;

        if ($end && $end->lte($start)) {
            throw ValidationException::withMessages(['clock_out_at' => __('messages.attendance.clock_out_not_after')]);
        }
        if ($end && $start->diffInMinutes($end) > self::MAX_MINUTES) {
            throw ValidationException::withMessages(['clock_out_at' => __('messages.attendance.too_long')]);
        }
        if ($start->gt(now()) || $end?->gt(now())) {
            throw ValidationException::withMessages([$start->gt(now()) ? 'clock_in_at' : 'clock_out_at' => __('messages.attendance.future')]);
        }

        $other = AttendanceEntry::where('user_id', $userId)
            ->whereNull('voided_at')
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->where('clock_in_at', '<', $end ?? now())
            ->where(fn ($query) => $query->whereNull('clock_out_at')->orWhere('clock_out_at', '>', $start))
            ->orderBy('clock_in_at')
            ->first();

        if ($other) {
            throw ValidationException::withMessages(['clock_in_at' => __('messages.attendance.overlap', [
                'name' => $other->user_name,
                'date' => $other->clock_in_at->copy()->setTimezone('Asia/Jakarta')->format('Y-m-d'),
            ])]);
        }

        return [$start, $end];
    }

    /** @return array{clock_in_at: string, clock_out_at: ?string} WIB, for the audit row. */
    private function times(AttendanceEntry $entry): array
    {
        $wib = fn (?CarbonInterface $time) => $time?->copy()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i');

        return ['clock_in_at' => $wib($entry->clock_in_at), 'clock_out_at' => $wib($entry->clock_out_at)];
    }

    /** Ids and times only: the audit row carries neither the staff name nor the reason text (BR-1). */
    private function audit(string $event, User $actor, AttendanceEntry $entry, ?array $before, ?array $after): void
    {
        $this->auditLogService->log(
            event: $event,
            module: 'attendance',
            auditable: null,
            description: __("audit.{$event}"),
            before: $before,
            after: $after,
            meta: ['outlet_id' => $entry->outlet_id, 'entry_id' => $entry->id],
            actor: $actor,
        );
    }
}
