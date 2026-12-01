<?php

namespace App\Services\ProfitCost;

/** A cost line that also explains its figure: the report gets it as the line's `detail`. */
interface ProfitCostDetail
{
    /** @return array<string, mixed> */
    public function detail(ProfitCostScope $scope): array;
}
