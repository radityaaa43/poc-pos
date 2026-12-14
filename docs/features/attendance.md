# Staff attendance (Absen)

Back to the docs index: `docs/README.md`

## Purpose

Staff tap **Absen masuk** and **Absen pulang** in the top bar, at the dashboard and at the POS. **Absensi saya** lists their own entries for a month. Requirement: `backlog/REQ-015-absensi-staf.md` (this page covers T1: clock in and out; the weekly schedule and the manager screens come with T2 to T4).

## Data

| Table | Notes |
|---|---|
| `attendance_entries` | One clock-in. `outlet_id` is a restrict FK, so an outlet with entries can't be deleted. `user_id`, `corrected_by` and `voided_by` have **no FK**: users are hard-deleted and the history must survive, so `user_name` is copied at clock-in. `source` is `clock` or `manager`; `corrected_at`, `reason`, `voided_at` are written by the manager screens |

## Rules

- **Permission** `attendance-clock` guards the three routes (`routes/web/attendance.php`) and the top-bar button (`auth.attendance` shared prop, `null` without it). `attendance-roster-manage` and `attendance-manage` are created with it for the later tickets. A data migration gives `attendance-clock` to every existing role; `RoleSeeder` gives it to every role on the first run and afterwards snapshots its holders before the built-in roles are re-synced, so an owner's revoke sticks.
- **One open entry per user.** `AttendanceService` runs clock-in and clock-out in one transaction that locks the user's `users` row first, then reads the open entry. Lock order for the whole feature: `users` row, then entry row.
- **Status is computed on read** (`AttendanceEntry::status()` and the `open()` scope), never stored and never set by a job: voided, then done (has a clock-out), then **missed** (open for 16 hours or more, `MISSED_AFTER_HOURS`), else open. A missed entry counts no hours and no longer blocks a new clock-in.
- **Clock-out** works from any active outlet; the entry keeps the outlet it started at.
- **Time zone.** Shown times and month bounds are `Asia/Jakarta` (WIB) whatever the app timezone is; stored timestamps are in the app timezone.
- **No coupling** to cashier shifts, and plain clock-in and clock-out are not audited.
- The result of a tap is a flash under its own key (`flash.attendance`, `{type, message}`) that `ClockButton` toasts itself, so pages that toast `flash.success` or `flash.error` don't show it twice.
- Offline taps are refused in the browser (`navigator.onLine`); nothing is queued.
- **Outlet delete** is refused when the outlet has entries (or schedules), after the existing refusal for used outlets.
