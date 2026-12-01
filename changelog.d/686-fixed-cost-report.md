### Added

- **Biaya tetap on the profit report** (#686): each fixed monthly cost is spread over the days of the period and the report shows **Laba bersih (sebelum pajak penghasilan)** after waste and costs. Run `php artisan migrate`. `ProfitCost/FixedCostLines`, `REQ-013 AC-12`.
