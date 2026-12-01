### Added

- **Biaya tetap page** (#687): add an outlet's monthly fixed cost (name, outlet, amount, start month, optional end month) and list costs by outlet and status, in Indonesian and English. Only `fixed-costs-manage` sees the menu and page (`super-admin` by default), and an outlet with fixed costs can no longer be deleted. Run `php artisan db:seed --class=PermissionSeeder` then `--class=RoleSeeder`. `REQ-013 AC-10, AC-11, AC-16, AC-32, AC-33`.
