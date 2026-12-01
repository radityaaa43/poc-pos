# 16-settings

| Steps | Roles |
|---|---|
| `01-store-profile` (+ tax rate; new-product default rate in `06`), `02-sales-target`, `03-printer-loyalty`, `04-payments` (gateway keys, bank accounts), `05-whatsapp`. Real USB printer and real WhatsApp pairing are Manual | manager, super-admin |
| `07-settings-manage` (#650 BR-1, BR-2, TC-1): without `settings-manage` the four settings pages are read-only with no save button; the role editor offers the permission. The 403s are `SettingsManagePermissionTest` | cashier, super-admin |
