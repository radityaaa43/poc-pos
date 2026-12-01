<?php

namespace App\Services\ProfitCost;

use Illuminate\Support\Collection;

/** What a profit report covers, as a cost line needs it. */
final class ProfitCostScope
{
    /**
     * @param  array<int, int>  $outletIds  the same outlet(s) the profit lines use
     * @param  ?string  $start  Y-m-d from the report filter, null = open
     * @param  ?string  $end  Y-m-d from the report filter, null = open
     * @param  bool  $wholeOutlet  false when an invoice, cashier, customer or warehouse filter is set
     * @param  Collection<int, int>  $transactionIds  the filtered sales
     */
    public function __construct(
        public readonly array $outletIds,
        public readonly ?string $start,
        public readonly ?string $end,
        public readonly bool $wholeOutlet,
        public readonly Collection $transactionIds,
    ) {}
}
