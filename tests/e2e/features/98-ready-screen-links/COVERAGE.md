# 98-ready-screen-links

| Steps | Roles |
|---|---|
| `01-add-screen` (REQ-012 AC-03): from the outlet's row an owner adds "TV depan", the link shows once and is copied, the list shows name, Aktif and "Belum pernah"; **Buat ulang tautan** gives another link, **Cabut** revokes it, all three are audited without the token; a taken name is refused | super-admin |
| `02-limits` (REQ-012 AC-03): an eleventh active screen is refused; with the display off the add button is disabled; a role without `outlets-update` gets no link and a 403 | super-admin, outlet viewer |

The public page behind the link, and the cut-off within 10 seconds, arrive with PR B of #667.
