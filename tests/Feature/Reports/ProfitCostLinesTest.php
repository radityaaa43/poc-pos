<?php

namespace Tests\Feature\Reports;

use App\Services\ProfitCost\ProfitCostLine;
use App\Services\ProfitCost\ProfitCostLines;
use App\Services\ProfitCost\ProfitCostScope;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

/** REQ-013: the seam every cost source of the profit report plugs into. */
class ProfitCostLinesTest extends TestCase
{
    public function test_the_lines_are_listed_in_order_and_summed(): void
    {
        $result = $this->compute([RentLine::class, FeeLine::class]);

        $this->assertSame(
            [['key' => 'rent', 'amount' => 700, 'failed' => false], ['key' => 'fee', 'amount' => 30, 'failed' => false]],
            $result['lines'],
        );
        $this->assertSame(730, $result['total']);
    }

    public function test_a_hidden_line_leaves_no_total(): void
    {
        $result = $this->compute([RentLine::class, HiddenLine::class]);

        $this->assertSame(['key' => 'hidden', 'amount' => null, 'failed' => false], $result['lines'][1]);
        $this->assertNull($result['total']);
    }

    public function test_a_failing_line_does_not_hide_the_others(): void
    {
        Exceptions::fake();

        $result = $this->compute([BrokenLine::class, FeeLine::class]);

        $this->assertSame(
            [['key' => 'broken', 'amount' => null, 'failed' => true], ['key' => 'fee', 'amount' => 30, 'failed' => false]],
            $result['lines'],
        );
        $this->assertNull($result['total']);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_without_a_source_the_total_is_zero(): void
    {
        $this->assertSame(['lines' => [], 'total' => 0], $this->compute([]));
    }

    /** @param  array<int, class-string<ProfitCostLine>>  $providers */
    private function compute(array $providers): array
    {
        return (new ProfitCostLines($providers))->compute(new ProfitCostScope([1], null, null, true, collect()));
    }
}

class RentLine implements ProfitCostLine
{
    public function key(): string
    {
        return 'rent';
    }

    public function amount(ProfitCostScope $scope): ?int
    {
        return 700;
    }
}

class FeeLine implements ProfitCostLine
{
    public function key(): string
    {
        return 'fee';
    }

    public function amount(ProfitCostScope $scope): ?int
    {
        return 30;
    }
}

class HiddenLine implements ProfitCostLine
{
    public function key(): string
    {
        return 'hidden';
    }

    public function amount(ProfitCostScope $scope): ?int
    {
        return null;
    }
}

class BrokenLine implements ProfitCostLine
{
    public function key(): string
    {
        return 'broken';
    }

    public function amount(ProfitCostScope $scope): ?int
    {
        throw new RuntimeException('no figure');
    }
}
