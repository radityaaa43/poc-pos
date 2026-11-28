# 82-stock-waste

| Steps | Roles |
|---|---|
| `01-record-raw-material`: value before saving, recorded at once; `02-menu-waste`: recipe ingredients taken; `03-short-stock-refused`; `04-no-permission`: no menu, 403 | manager, cashier |
| `05-above-limit-pending`: above the limit waits, stock untouched; `06-approve-reject-cancel`: approve/reject/cancel from the list | manager |
| `01-record-raw-material`: value before saving, recorded at once; `02-menu-waste`: recipe ingredients taken; `03-short-stock-refused`; `04-no-permission`: no menu, 403; `05-waste-report`: qty/value per item and reason, cancellation subtracted; `06-recorder-and-percent`: waste per recorder and day with near-limit counts, and waste percent of sales cost | manager, cashier |
