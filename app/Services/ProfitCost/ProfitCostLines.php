<?php

namespace App\Services\ProfitCost;

use Throwable;

/** The cost lines of a profit report, in display order, and their total. */
final class ProfitCostLines
{
    /** Display order: Biaya harian, Biaya tetap, Biaya transaksi. A source adds one line here. */
    private const PROVIDERS = [];

    /** @param  array<int, class-string<ProfitCostLine>>  $providers  replaced by tests only */
    public function __construct(private readonly array $providers = self::PROVIDERS) {}

    /**
     * A line that fails is reported and marked, so the others still show and no wrong total does.
     *
     * @return array{lines: list<array{key: string, amount: ?int, failed: bool, detail?: array<string, mixed>}>, total: ?int}
     *                                                                                                                          total is null when any line is hidden or failed
     */
    public function compute(ProfitCostScope $scope): array
    {
        $lines = [];

        foreach ($this->providers as $class) {
            $provider = app($class);

            try {
                $line = ['key' => $provider->key(), 'amount' => $provider->amount($scope), 'failed' => false];
                // A hidden line explains nothing.
                if ($provider instanceof ProfitCostDetail && $line['amount'] !== null) {
                    $line['detail'] = $provider->detail($scope);
                }
                $lines[] = $line;
            } catch (Throwable $exception) {
                report($exception);
                $lines[] = ['key' => $provider->key(), 'amount' => null, 'failed' => true];
            }
        }

        $amounts = array_column($lines, 'amount');

        return ['lines' => $lines, 'total' => in_array(null, $amounts, true) ? null : (int) array_sum($amounts)];
    }
}
