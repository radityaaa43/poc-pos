<?php

namespace Tests\Feature\FixedCosts;

use App\Models\FixedCost;
use App\Services\ProfitCost\FixedCostLines;
use App\Services\ProfitCost\ProfitCostScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** REQ-013 AC-12: a monthly cost spread over the days of its month. Expected figures are worked out by hand. */
class FixedCostLinesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function months(): array
    {
        return [
            '28 days' => ['2027-02-01', '2027-02-28'],
            '29 days' => ['2028-02-01', '2028-02-29'],
            '30 days' => ['2027-04-01', '2027-04-30'],
            '31 days' => ['2027-01-01', '2027-01-31'],
        ];
    }

    #[DataProvider('months')]
    public function test_a_full_month_is_the_monthly_amount(string $first, string $last): void
    {
        $cost = $this->cost(1_000_003);

        $this->assertSame(1_000_003, $this->amount($cost, $first, $last));
    }

    public function test_a_part_month_follows_the_cumulative_rounding(): void
    {
        $january = $this->cost(3_100_000);
        $this->assertSame(1_000_000, $this->amount($january, '2027-01-01', '2027-01-10'));
        $this->assertSame(2_100_000, $this->amount($january, '2027-01-11', '2027-01-31'));

        // April, 30 days: the first 20 days are 666,667 and the first 9 are 300,000.
        $april = $this->cost(1_000_000);
        $this->assertSame(366_667, $this->amount($april, '2027-04-10', '2027-04-20'));

        // Half a rupiah rounds up: one day of 15 over 30 days is 1, so the second day adds nothing.
        $half = $this->cost(15);
        $this->assertSame(1, $this->amount($half, '2027-04-01', '2027-04-01'));
        $this->assertSame(0, $this->amount($half, '2027-04-02', '2027-04-02'));
    }

    public function test_a_range_from_the_first_day_is_the_amount_times_days_rounded_half_up(): void
    {
        $cost = $this->cost(1_000_003);

        for ($day = 1; $day <= 31; $day++) {
            $this->assertSame(
                (int) round(1_000_003 * $day / 31),
                $this->amount($cost, '2027-01-01', sprintf('2027-01-%02d', $day)),
                "first {$day} days",
            );
        }
    }

    public function test_adjacent_ranges_add_up_to_the_month(): void
    {
        $cost = $this->cost(1_000_003);

        for ($day = 1; $day <= 30; $day++) {
            $this->assertSame(
                1_000_003,
                $this->amount($cost, '2027-01-01', sprintf('2027-01-%02d', $day))
                    + $this->amount($cost, sprintf('2027-01-%02d', $day + 1), '2027-01-31'),
                "split after day {$day}",
            );
        }
    }

    public function test_a_range_across_months_is_two_parts_and_the_whole_months_between(): void
    {
        $cost = $this->cost(3_100_000);

        // 2,100,000 of January, all of February, 1,000,000 of March.
        $this->assertSame(6_200_000, $this->amount($cost, '2027-01-11', '2027-03-10'));
    }

    public function test_months_outside_start_and_end_are_zero(): void
    {
        $cost = $this->cost(3_100_000, '2027-02-01', '2027-03-01', FixedCost::STATUS_ENDED);

        $this->assertSame(0, $this->amount($cost, '2027-01-01', '2027-01-31'));
        $this->assertSame(0, $this->amount($cost, '2027-04-01', '2027-04-30'));
        $this->assertSame(6_200_000, $this->amount($cost, '2027-01-15', '2027-04-15'));
        // An open start begins at the cost's own start month.
        $this->assertSame(3_100_000, $this->amount($cost, null, '2027-02-28'));
    }

    public function test_the_first_day_of_the_start_and_end_month_count(): void
    {
        // 2,800,000 over the 28 days of February is 100,000 a day.
        $cost = $this->cost(2_800_000, '2027-02-01', '2027-02-01');

        $this->assertSame(100_000, $this->amount($cost, '2027-02-01', '2027-02-01'));
        $this->assertSame(100_000, $this->amount($cost, '2027-02-28', '2027-03-05'));
    }

    public function test_months_set_from_a_computed_date_still_count_the_boundary_days(): void
    {
        // The change-amount path sets months from a Carbon, which SQLite then holds with a time part.
        $cost = $this->cost(3_100_000);
        $cost->update([
            'start_month' => Carbon::parse('2027-01-01'),
            'end_month' => Carbon::parse('2027-02-15')->startOfMonth()->subMonth(),
        ]);

        $this->assertSame(100_000, $this->amount($cost, '2027-01-31', '2027-02-28'));
        $this->assertSame(100_000, $this->amount($cost, '2026-12-01', '2027-01-01'));
        // The far end counts such a row too.
        $this->assertSame(100_000, $this->amount($cost, '2027-01-31', '9999-12-31'));
    }

    public function test_a_cancelled_cost_is_never_counted(): void
    {
        $cost = $this->cost(3_100_000, status: FixedCost::STATUS_CANCELLED);

        $this->assertSame(0, $this->amount($cost, '2027-01-01', '2027-01-31'));
    }

    public function test_only_the_outlets_of_the_report_are_summed(): void
    {
        $rent = $this->cost(3_100_000);
        FixedCost::factory()->create(['outlet_id' => $rent->outlet_id, 'monthly_amount' => 310_000]);
        $other = $this->cost(999_999);

        $this->assertSame(1_100_000, $this->amount($rent, '2027-01-01', '2027-01-10'));
        $this->assertSame(0, $this->sum([], '2027-01-01', '2027-01-10'));
        $this->assertSame(999_999, $this->amount($other, '2027-01-01', '2027-01-31'));
    }

    public function test_an_open_end_is_today_in_wib(): void
    {
        // 23:30 UTC on 31 January is already 1 February in WIB.
        $this->travelTo(Carbon::parse('2027-01-31 23:30:00', 'UTC'));
        $cost = $this->cost(2_800_000);

        $this->assertSame(100_000, $this->amount($cost, '2027-02-01', null));
        $this->assertSame(2_900_000, $this->amount($cost, null, null));
    }

    /** @return array<string, array{?string, ?string}> */
    public static function emptyPeriods(): array
    {
        return [
            'reversed' => ['2027-01-31', '2027-01-01'],
            'unreadable start' => ['abc', '2027-01-31'],
            'unreadable end' => ['2027-01-01', 'abc'],
            'no such day' => ['2027-02-30', '2027-03-31'],
        ];
    }

    #[DataProvider('emptyPeriods')]
    public function test_a_bad_or_reversed_period_is_zero(?string $start, ?string $end): void
    {
        $cost = $this->cost(3_100_000);

        $this->assertSame(0, $this->amount($cost, $start, $end));
    }

    public function test_a_far_end_date_is_counted_without_walking_the_months(): void
    {
        $cost = $this->cost(1_000_000);

        // January 2027 to December 9999 is 95,676 months.
        $this->assertSame(95_676_000_000, $this->amount($cost, '2027-01-01', '9999-12-31'));
    }

    public function test_the_line_is_hidden_when_the_report_is_not_the_whole_outlet(): void
    {
        $cost = $this->cost(3_100_000);

        $this->assertNull((new FixedCostLines)->amount(
            new ProfitCostScope([$cost->outlet_id], '2027-01-01', '2027-01-31', false, collect()),
        ));
    }

    private function cost(int $amount, string $start = '2027-01-01', ?string $end = null, string $status = FixedCost::STATUS_ACTIVE): FixedCost
    {
        return FixedCost::factory()->create([
            'monthly_amount' => $amount, 'start_month' => $start, 'end_month' => $end, 'status' => $status,
        ]);
    }

    /** The line of the report of the cost's own outlet. */
    private function amount(FixedCost $cost, ?string $start, ?string $end): int
    {
        return $this->sum([$cost->outlet_id], $start, $end);
    }

    /** @param  array<int, int>  $outletIds */
    private function sum(array $outletIds, ?string $start, ?string $end): int
    {
        return (new FixedCostLines)->amount(new ProfitCostScope($outletIds, $start, $end, true, collect()));
    }
}
