<?php

namespace Tests\Feature\FixedCosts;

use App\Models\FixedCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** REQ-013 AC-15: "Batalkan" removes a mistake from the report, while its start month is last month or later. */
class CancelFixedCostTest extends TestCase
{
    use ActsOnFixedCosts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arrangeManager();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function cancellable(): array
    {
        return [
            'started last month' => [['start_month' => '2027-02-01']],
            'one month, last month' => [['start_month' => '2027-02-01', 'end_month' => '2027-02-01']],
            'starts this month' => [['start_month' => '2027-03-01']],
            'starts later' => [['start_month' => '2027-05-01']],
        ];
    }

    #[DataProvider('cancellable')]
    public function test_a_cancelled_cost_keeps_its_reason_and_never_counts(array $row): void
    {
        $cost = $this->rent($row);

        $this->send('cancel', $cost, ['reason' => 'salah ketik'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', __('messages.fixed_costs.cancelled'));

        $cost->refresh();
        $this->assertSame(
            [FixedCost::STATUS_CANCELLED, 'salah ketik', $this->user->id],
            [$cost->status, $cost->cancel_reason, (int) $cost->getAttribute('cancelled_by')],
        );
        $this->assertNotNull($cost->getAttribute('cancelled_at'));
        $this->assertSame(0, $this->line('2027-01-01', '2027-12-31'));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusals(): array
    {
        return [
            'started two months ago' => [[], 'cancel_old'],
            'an ended row' => [['start_month' => '2027-03-01', 'status' => FixedCost::STATUS_ENDED], 'closed'],
            'a cancelled row' => [['start_month' => '2027-03-01', 'status' => FixedCost::STATUS_CANCELLED], 'closed'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_refusals(array $row, string $reason): void
    {
        $cost = $this->rent($row);

        $this->assertRefused($this->send('cancel', $cost, ['reason' => 'salah ketik']), $cost, $reason);
    }

    public function test_the_refusal_of_an_older_cost_names_akhiri(): void
    {
        $this->assertSame(
            'Biaya tetap yang bulan awalnya sudah lewat tidak bisa dibatalkan. Gunakan Akhiri.',
            __('messages.fixed_costs.cancel_old', [], 'id'),
        );
    }

    public function test_a_reason_is_required_and_at_most_255_characters(): void
    {
        $cost = $this->rent(['start_month' => '2027-03-01']);

        $this->send('cancel', $cost, ['reason' => ''])
            ->assertSessionHasErrors(['reason' => __('messages.fixed_costs.reason_required')]);
        $this->send('cancel', $cost, ['reason' => str_repeat('a', 256)])
            ->assertSessionHasErrors(['reason' => __('messages.fixed_costs.reason_max')]);

        $this->assertSame(FixedCost::STATUS_ACTIVE, $cost->fresh()->status);
    }

    public function test_the_list_says_what_each_row_allows_and_why_it_was_cancelled(): void
    {
        // Listed newest start month first.
        $this->rent(['name' => 'Next', 'start_month' => '2027-05-01']);
        $this->rent(['name' => 'Last month', 'start_month' => '2027-02-01', 'end_month' => '2027-03-01']);
        $this->rent(['name' => 'One month', 'start_month' => '2027-02-01', 'end_month' => '2027-02-01']);
        $this->rent(['name' => 'Old']);
        $gone = $this->rent(['name' => 'Gone', 'start_month' => '2026-12-01']);
        $gone->forceFill(['status' => FixedCost::STATUS_CANCELLED, 'cancel_reason' => 'dobel'])->save();

        $this->actingAs($this->user)->get(route('fixed-costs.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentMonth', '2027-03')
                ->where('costs.data', fn ($rows) => collect($rows)
                    ->map(fn ($row) => [$row['name'], $row['status'], $row['can_change'], $row['can_end'], $row['can_cancel'], $row['cancel_reason']])
                    ->all() === [
                        ['Next', 'active', true, true, true, null],
                        // Ran out last month: only Batalkan can still undo the mistake (AC-15).
                        ['One month', 'ended', false, false, true, null],
                        // Ends this month: nothing earlier to move the end to.
                        ['Last month', 'active', true, false, true, null],
                        ['Old', 'active', true, true, false, null],
                        ['Gone', 'cancelled', false, false, false, 'dobel'],
                    ]));
    }
}
