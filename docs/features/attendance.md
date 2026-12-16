# Staff attendance (Absen)

Back to the docs index: `docs/README.md`

## Purpose

Staff tap **Absen masuk** and **Absen pulang** in the top bar, at the dashboard and at the POS. **Absensi saya** lists their own entries for a month. Requirement: `backlog/REQ-015-absensi-staf.md` (this page covers T1 to T4: clock in and out, the weekly schedule, the manager's corrections, and the monthly summary).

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
## Corrections (Absensi)
A manager lists, corrects, adds and voids the entries of the active outlet (REQ-015, ticket T3). Needs `attendance-manage`; `manager` and `super-admin` get it from `RoleSeeder`'s syncs, nobody else by default.
### What it shows
- Page: `/dashboard/attendance/entries` (route `attendance.entries.index`), menu entry "Absensi" / "Attendance" in the operations group, shown only with `attendance-manage`. `?from=&to=` (`Y-m-d`, WIB) is the range, by default Monday to Sunday of this week; `?user_id=` and `?status=` (`open`, `done`, `missed`, `voided`) filter. An entry belongs to the WIB day it clocked in on, and day bounds are built in `Asia/Jakarta`, never in the app time zone.
- One row per entry: staff name (the name stored at clock-in), date, in, out, duration, status with the **Dikoreksi** / **Ditambahkan manajer** marks, and the reason. The staff filter and the add form list the users of the outlet who hold `attendance-clock`.
### Rules
- **Correct** (`PUT attendance/entries/{entry}`): new clock-in and clock-out and a reason (3 to 200 characters). The entry is marked corrected (`corrected_at`, `corrected_by`, `reason`) and its status follows the new times. A clock-out can be changed, not removed.
- **Add** (`POST attendance/entries`): a staff member of the active outlet, a clock-in, an optional clock-out and a reason. `source` is `manager`.
- **Void** (`POST attendance/entries/{entry}/void`): a reason. The entry stays in the list as **Dibatalkan**, counts nowhere and can't be changed or voided again.
- **Refusals** for a correction or addition (one message each): clock-out not after clock-in, longer than 24 hours, a time in the future, or overlapping another entry of the same person that is not voided. An entry with no clock-out counts as running until now.
- **Own entries**: a manager who is not a super-admin can't correct, add or void their own; the answer is a validation message, not a 403.
- **Access**: no `attendance-manage` is a 403 on every route; an entry of an outlet the user can't reach is a 403 too. Without an active outlet the list is empty and an add answers 404.
- **Locking**: a change locks the staff member's `users` row first, then the entry, the same order as clock-in and clock-out, so it can't race them. Nothing is backfilled: entries from before this page can be corrected like any other.
- **Audit**: `attendance.corrected`, `attendance.added`, `attendance.voided` (module `attendance`) with the actor, time, outlet id, entry id and the WIB times before and after. The staff name and the reason text are never written, and the log has no target model.

## Monthly summary (Rekap absensi)

One row per staff member for one month of the active outlet (REQ-015, ticket T4). Read-only, no export, no money.

### What it shows

- Page: `/dashboard/attendance/summary` (route `attendance.summary.index`), menu entry "Rekap absensi" / "Attendance summary" in the operations group. Same access rule as the entries list: `attendance-manage` on the route and in the menu, the active outlet only, no active outlet means no rows. `?month=Y-m` (WIB) picks the month, by default this month. The page has no links.
- Columns: staff, **Hari hadir** / Days present, **Total jam** / Total hours (`{h} jam {m} menit`), **Terlambat** / Late (`{n} kali, {m} menit`), **Tidak hadir** / Absent, **Lupa absen pulang** / Missed clock-outs, and a **Total** row that adds each column. Rows are sorted by name.
- A row exists for every staff member with a not-voided entry or a schedule in the month at this outlet, even if their access to the outlet was removed since. A voided entry gives no row on its own. A staff member of two outlets shows in each outlet's summary with that outlet's records only.
- Nothing in the month: "Belum ada absen atau jadwal di bulan ini." / "No attendance or schedule this month." and no table.

### Rules (`AttendanceSummaryService`)

- **Days present**: distinct WIB clock-in dates with at least one finished entry. **Total hours**: the sum of finished entries' minutes (`AttendanceEntry::minutes()`), so open and missed entries add none. An entry belongs to the WIB date and month it clocked in on, so a night shift stays on its first day.
- **Late**: a schedule whose first not-voided clock-in on that date at this outlet is more than 300 seconds after the schedule's start (`GRACE_SECONDS`); the minutes run from the start, whole minutes. An entry without a schedule is never late.
- **Absent**: a schedule dated before today (WIB) with no not-voided entry of any status on that date at this outlet. This month that means up to yesterday; a later month has none.
- **Missed clock-outs**: not-voided entries whose status is `missed`. Voided entries count nowhere.
- **Deleted staff**: the row keeps the name stored on their latest entry (or schedule) with "(dihapus)" / "(deleted)".
