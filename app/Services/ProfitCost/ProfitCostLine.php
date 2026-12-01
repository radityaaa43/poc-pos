<?php

namespace App\Services\ProfitCost;

/**
 * One cost the profit report subtracts after waste to reach Laba bersih (REQ-013). A new source is one class and one
 * line in ProfitCostLines::PROVIDERS.
 */
interface ProfitCostLine
{
    /** Names the line in the report, its API field `<key>_total` and its texts `profitReport.costs.<key>`. */
    public function key(): string;

    /** Whole rupiah in the report's period; null when the report's filters would make it a wrong number. */
    public function amount(ProfitCostScope $scope): ?int;
}
