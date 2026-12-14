# 82-stock-waste

| Steps | Roles |
|---|---|
| `01-record-raw-material`: value before saving, recorded at once; `02-menu-waste`: recipe ingredients taken; `03-short-stock-refused`; `04-no-permission`: no menu, 403 | manager, cashier |
| `05-above-limit-pending`: above the limit waits, stock untouched; `06-approve-reject-cancel`: approve/reject/cancel from the list; `07-recorder-cannot-approve`: the recorder sees "Menunggu persetujuan orang lain" and no Setujui (REQ-011 AC-07); `08-outlet-waste-limit`: the owner edits the outlet's approval limit in the outlet settings (REQ-011 AC-12); `09-no-approve-actions`: a recorder without stock-waste-approve sees no actions (REQ-011 AC-13); `10-approve-refused-short-stock`: the refusal names the item and stock left (REQ-011 AC-03) | manager, super admin, waste recorder |
| `05-waste-report`: qty/value per item and reason, cancellation subtracted; `06-recorder-and-percent`: waste per recorder and day with near-limit counts, and waste percent of sales cost | manager, cashier |
| `11-second-approver` (`@BR-1`, `@BR-2`): a second approver is told the record was already handled and nothing moves | manager, second approver |
| `12-english-labels` (@REQ-011-AC-14): the approve list is also in English | manager |
