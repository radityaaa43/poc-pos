# Staff attendance (Absen)

Back to the docs index: `docs/README.md`

## Purpose

Staff tap **Absen masuk** and **Absen pulang** in the top bar, at the dashboard and at the POS. **Absensi saya** lists their own entries for a month. Requirement: `backlog/REQ-015-absensi-staf.md` (this page covers T1: clock in and out; the weekly schedule and the manager screens come with T2 to T4).

## Data

| Table | Notes |
|---|---|
| `attendance_entries` | One clock-in. `outlet_id` is a restrict FK, so an outlet with entries can't be deleted. `user_id`, `corrected_by` and `voided_by` have **no FK**: users are hard-deleted and the history must survive, so `user_name` is copied at clock-in. `source` is `clock` or `manager`; `corrected_at`, `reason`, `voided_at` are written by the manager screens |
| `attendance_rosters` | One planned shift per staff member, outlet and date (unique). `outlet_id` is a restrict FK, so an outlet with schedules can't be deleted. `user_id` and `updated_by` have no FK; `user_name` is copied on every save. Times are stored as `H:i:s`; an end earlier than the start means the shift ends the next day. |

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

## Work schedule (Jadwal kerja)

A weekly grid of who works when at the active outlet (REQ-015, ticket T2). Staff clock in and out against it in a later ticket; this page only holds the plan.

### What it shows

- Page: `/dashboard/attendance/roster` (route `attendance.roster.index`), menu entry "Jadwal kerja" / "Work schedule" in the operations group. `?week=<any Y-m-d>` opens the week holding that date; without it, this week. Weeks start on Monday and are read in `Asia/Jakarta` (WIB), never in the app time zone.
- One row per staff member of the **active outlet** who holds `attendance-clock`, plus anyone scheduled at this outlet that week even if their outlet access was removed since (the manager clears those cells by hand). A deleted user drops out of the grid. Rows are sorted by name.
- A cell reads `{start}–{end}`, with ` (+1)` when the end is earlier than the start (the shift ends the next day). An empty cell reads `-`.
- No outlet: an empty grid. No staff: "Belum ada staf untuk outlet ini." / "No staff for this outlet yet."

### Who may do what

| Permission | Sees | Can edit |
|---|---|---|
| `attendance-roster-manage` | the whole outlet | today and later days |
| `attendance-clock` only | their own row | nothing: no control, and `PUT`/`DELETE` answer 403 |
| neither | nothing: 403 | nothing |

`attendance-clock`, `attendance-roster-manage` and `attendance-manage` are created by `PermissionSeeder` and by the migration of the `attendance_rosters` table, so either of the two attendance tickets can ship first. The roster ticket grants none of them: `manager` and `super-admin` get `attendance-roster-manage` from `RoleSeeder`'s syncs.

### Rules

- One schedule per staff member, outlet and date (unique index). Saving a cell is one `upsert` on that key, so two managers saving the same cell leave one row and the last save wins.
- A day before today (WIB) cannot be added, changed or cleared: `Jadwal hari yang sudah lewat tidak bisa diubah.` / `A schedule for a past day can't be changed.` The grid shows no control on those cells either.
- Equal start and end are refused: `Jam selesai harus berbeda dari jam mulai.` / `The end time must differ from the start time.`
- A manager cannot schedule a user who has no access to the outlet and no row there.
- `attendance_rosters.user_id` and `updated_by` carry no foreign key (users are hard-deleted); `user_name` is the name at the last save.
- Each save or clear logs `attendance_roster.updated` (module `attendance`) with the actor, outlet, date and staff **id**. The staff name is never written, and the log has no target model. Clearing an empty cell logs nothing.
