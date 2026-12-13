# Staff Attendance

Back to the docs index: `docs/README.md`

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
