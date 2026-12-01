<?php

namespace App\Services\ProfitCost;

use App\Services\OperatingExpenseService;

/** Biaya harian (REQ-013): the expenses dated in the period minus the ones cancelled in it, as the list totals them. */
final class OperatingExpenseCostLine implements ProfitCostLine
{
    public function __construct(private readonly OperatingExpenseService $expenses) {}

    public function key(): string
    {
        return 'operating_expense';
    }

    public function amount(ProfitCostScope $scope): ?int
    {
        return $scope->wholeOutlet ? $this->expenses->netTotal($scope->outletIds, $scope->start, $scope->end) : null;
    }
}
