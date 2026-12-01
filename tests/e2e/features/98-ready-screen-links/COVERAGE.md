# 98-ready-screen-links

| Steps | Roles |
|---|---|
| `01-add-screen` (REQ-012 AC-03): from the outlet's row an owner adds "TV depan", the link shows once and is copied, the list shows name, Aktif and "Belum pernah"; **Buat ulang tautan** gives another link, **Cabut** revokes it, all three are audited without the token; a taken name is refused | super-admin |
| `02-limits` (REQ-012 AC-03): an eleventh active screen is refused; with the display off the add button is disabled; a role without `outlets-update` gets no link and a 403 | super-admin, outlet viewer |
| `03-revoke-regenerate` (REQ-012 AC-03): two open screens go off within 10 seconds, one after **Cabut**, one after **Buat ulang tautan**; the new link opens the screen, the old one does not | super-admin, no login |
| `04-inactive-link` (REQ-012 AC-26): a wrong or revoked link shows only the inactive line, answers 404 with no data and is not cached or indexed; the 11th guess on one link is 429 | no login |
| `05-feature-off` (REQ-012 AC-27): with the display off, the outlet not selling or inactive, an open screen says so without a reload and comes back; Layar Dapur works | no login, super-admin |
| `06-link-scope` (REQ-012 AC-30, AC-26): a link shows its own outlet only and opens no dashboard page or API | no login |
| `07-uptime-heartbeat` (REQ-012 "Layar terhubung", #721): with a shift open and no recorded minute the screens page reads 0%; after the TV asks for its state it reads more than 0% | super-admin, no login |
| `08-uptime-figure` (#721): 30 connected of 60 opening minutes reads 50% with the note; a second, overlapping shift leaves it at 50% | super-admin |
| `09-uptime-empty` (#721): opening time before the first screen is not counted, so the line reads `-` with the note; without any screen there is no line | super-admin |
| `10-uptime-english` (#721): the English figure and note; another outlet's minutes and shift change nothing; with no minute recorded it reads `-` | super-admin |
