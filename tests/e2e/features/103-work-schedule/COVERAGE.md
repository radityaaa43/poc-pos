# 103-work-schedule

| Steps | Roles |
|---|---|
| `01-grid`: Senin to Minggu grid, the outlet's two staff and not another outlet's, previous and next week; `02-save`: `08:00–16:00`, `22:00–06:00 (+1)`, equal times refused; `03-clear`: Hapus empties the cell; `04-past-day`: no control on yesterday, a direct PUT and DELETE refused; `06-same-cell`: two saves at once leave one row; `07-english`: the page and both refusals in English; `08-empty-state`: `-` opens the form today only, the no-staff message | own manager with `attendance-roster-manage` |
| `05-staff-view`: only the own row, no control, direct PUT and DELETE answer 403 | own staff member with `attendance-clock` only |

The role matrix (`01-role-matrix`) lists `/dashboard/attendance/roster` and the "Jadwal kerja" entry for every role.

Manual checks: none (owner rule 2026-11-29).
