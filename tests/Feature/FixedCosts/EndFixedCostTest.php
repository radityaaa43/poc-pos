<?php

namespace Tests\Feature\FixedCosts;

use App\Models\FixedCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** REQ-013 AC-14: "Akhiri" sets the cost's last month, this month or later, and never moves an end month later. */
class EndFixedCostTest extends TestCase
{
    use ActsOnFixedCosts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arrangeManager();
    }

    public function test_ending_this_month_stops_the_cost_after_it(): void
    {
        $cost = $this->rent();
        $before = $this->line('2027-01-01', '2027-03-31');

        $this->send('end', $cost, ['end_month' => '2027-03'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', __('messages.fixed_costs.ended'));

        $cost->refresh();
        $this->assertSame([FixedCost::STATUS_ENDED, '2027-03-01'], [$cost->status, $cost->end_month->toDateString()]);
        $this->assertSame($before, $this->line('2027-01-01', '2027-03-31'));
        $this->assertSame(0, $this->line('2027-04-01', '2027-04-30'));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function allowed(): array
    {
        return [
            'an earlier end month' => [['end_month' => '2027-12-01'], '2027-06'],
            'a cost that has not started, in its first month' => [['start_month' => '2027-05-01'], '2027-05'],
        ];
    }

    #[DataProvider('allowed')]
    public function test_the_end_month_can_be_set_or_brought_earlier(array $row, string $month): void
    {
        $cost = $this->rent($row);

        $this->send('end', $cost, ['end_month' => $month])->assertSessionHasNoErrors();

        $this->assertSame("{$month}-01", $cost->fresh()->end_month->toDateString());
    }

    /** @return array<string, array{array<string, mixed>, string, string}> the row, the month sent, the refusal */
    public static function refusals(): array
    {
        return [
            'a past month' => [[], '2027-02', 'end_past'],
            'before the start month' => [['start_month' => '2027-05-01'], '2027-04', 'end_past'],
            'later than the end month' => [['end_month' => '2027-06-01'], '2027-07', 'end_later'],
            'the end month it has' => [['end_month' => '2027-06-01'], '2027-06', 'end_later'],
            'an ended row' => [['status' => FixedCost::STATUS_ENDED, 'end_month' => '2027-06-01'], '2027-04', 'closed'],
            'a cancelled row' => [['status' => FixedCost::STATUS_CANCELLED], '2027-04', 'closed'],
            'a row that ran out' => [['end_month' => '2027-02-01'], '2027-03', 'closed'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_refusals(array $row, string $month, string $reason): void
    {
        $cost = $this->rent($row);

        $this->assertRefused($this->send('end', $cost, ['end_month' => $month]), $cost, $reason);
    }

    public function test_bad_input_is_refused(): void
    {
        $cost = $this->rent();

        foreach (['', '2027-13', '2027-04-01'] as $month) {
            $this->send('end', $cost, ['end_month' => $month])
                ->assertSessionHasErrors(['end_month' => __('messages.fixed_costs.month')]);
        }

        $this->assertNull($cost->fresh()->end_month);
    }
}
