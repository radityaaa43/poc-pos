### Added

- **Daily operating expenses** (#685): record an outlet's daily spending (dated from the 1st of last month to today, 8 categories, whole rupiah, optional note) and list a month with **Total bulan** on `dashboard/expenses`. New permissions `expenses-record` and `expenses-void` (`manager` and `super-admin` get both); an outlet with expenses can't be deleted. Run `php artisan migrate`, then `db:seed --class=PermissionSeeder` and `--class=RoleSeeder`. Cancelling and the profit report line come later (#674). `OperatingExpenseService`, `REQ-013 AC-01`.
