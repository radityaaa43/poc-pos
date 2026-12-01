<?php

namespace Tests\Feature\FixedCosts;

use App\Models\FixedCost;
use App\Services\AuditLogService;
use App\Services\FixedCostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** REQ-013 AC-13: "Ubah nominal mulai bulan X" runs the new amount from X on, and leaves earlier months alone. */
class ChangeFixedCostAmountTest extends TestCase
{
    use ActsOnFixedCosts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arrangeManager();
    }

    public function test_a_forward_change_ends_the_old_row_and_starts_a_new_one(): void
    {
        $old = $this->rent();
        $before = $this->line('2027-01-01', '2027-03-31');

        $this->send('change-amount', $old, ['monthly_amount' => 3_500_000, 'effective_month' => '2027-04'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', __('messages.fixed_costs.changed'));

        $old->refresh();
        $new = FixedCost::whereKeyNot($old->id)->sole();
        $this->assertSame(
            [FixedCost::STATUS_ENDED, '2027-03-01', 3_100_000],
            [$old->status, $old->end_month->toDateString(), $old->monthly_amount],
        );
        $this->assertSame(
            [FixedCost::STATUS_ACTIVE, '2027-04-01', null, 3_500_000, 'Sewa', $this->outlet->id, $this->user->id],
            [$new->status, $new->start_month->toDateString(), $new->end_month, $new->monthly_amount, $new->name, $new->outlet_id, $new->created_by],
        );
        $this->assertSame($before, $this->line('2027-01-01', '2027-03-31'));
        $this->assertSame(3_500_000, $this->line('2027-04-01', '2027-04-30'));
    }

    public function test_the_new_row_keeps_the_end_month(): void
    {
        $old = $this->rent(['end_month' => '2027-06-01']);

        // The end month itself can still take the new amount.
        $this->send('change-amount', $old, ['monthly_amount' => 3_500_000, 'effective_month' => '2027-06'])->assertSessionHasNoErrors();

        $this->assertSame('2027-05-01', $old->fresh()->end_month->toDateString());
        $this->assertSame('2027-06-01', FixedCost::whereKeyNot($old->id)->sole()->end_month->toDateString());
        $this->assertSame(3_500_000, $this->line('2027-06-01', '2027-12-31'));
    }

    public function test_a_period_across_the_change_adds_each_rows_own_days(): void
    {
        $this->send('change-amount', $this->rent(), ['monthly_amount' => 4_500_000, 'effective_month' => '2027-04'])->assertSessionHasNoErrors();

        // 16-31 March of the old 3.100.000 (16/31) plus 1-15 April of the new 4.500.000 (15/30).
        $this->assertSame(1_600_000 + 2_250_000, $this->line('2027-03-16', '2027-04-15'));
    }

    public function test_the_replaced_reason_is_shown_in_the_readers_language(): void
    {
        $this->send('change-amount', $this->rent(['start_month' => '2027-03-01']), ['monthly_amount' => 3_500_000, 'effective_month' => '2027-03'])
            ->assertSessionHasNoErrors();

        foreach (['id' => 'diganti', 'en' => 'replaced'] as $locale => $shown) {
            $this->user->forceFill(['locale' => $locale])->save();

            $this->actingAs($this->user)->get(route('fixed-costs.index', ['status' => FixedCost::STATUS_CANCELLED]))
                ->assertInertia(fn ($page) => $page->where('costs.data.0.cancel_reason', $shown));
        }
    }

    /** @return array<string, array{string, string, string}> start month, the same month as the form sends it, its last day */
    public static function replaceableStarts(): array
    {
        return [
            'last month' => ['2027-02-01', '2027-02', '2027-02-28'],
            'this month' => ['2027-03-01', '2027-03', '2027-03-31'],
            'a later month' => ['2027-05-01', '2027-05', '2027-05-31'],
        ];
    }

    #[DataProvider('replaceableStarts')]
    public function test_a_change_from_the_start_month_replaces_the_row(string $start, string $month, string $lastDay): void
    {
        $old = $this->rent(['start_month' => $start]);

        $this->send('change-amount', $old, ['monthly_amount' => 3_500_000, 'effective_month' => $month])->assertSessionHasNoErrors();

        $old->refresh();
        $this->assertSame(
            [FixedCost::STATUS_CANCELLED, FixedCost::REASON_REPLACED, $this->user->id],
            [$old->status, $old->cancel_reason, (int) $old->getAttribute('cancelled_by')],
        );
        $this->assertNotNull($old->getAttribute('cancelled_at'));
        $new = FixedCost::counted()->sole();
        $this->assertSame([$start, 3_500_000], [$new->start_month->toDateString(), $new->monthly_amount]);
        // The new amount once: no gap, nothing counted twice.
        $this->assertSame(3_500_000, $this->line($start, $lastDay));
    }

    /** @return array<string, array{array<string, mixed>, string, string}> the row, the month sent, the refusal */
    public static function refusals(): array
    {
        return [
            'a past month' => [[], '2027-02', 'change_month'],
            'before the start month' => [['start_month' => '2027-02-01'], '2027-01', 'change_month'],
            'replacing a row older than last month' => [[], '2027-01', 'change_month'],
            'after the end month' => [['end_month' => '2027-04-01'], '2027-05', 'after_end'],
            'an ended row' => [['status' => FixedCost::STATUS_ENDED, 'end_month' => '2027-06-01'], '2027-04', 'closed'],
            'a cancelled row' => [['status' => FixedCost::STATUS_CANCELLED], '2027-04', 'closed'],
            'a row that ran out' => [['end_month' => '2027-02-01'], '2027-02', 'closed'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_refusals(array $row, string $month, string $reason): void
    {
        $cost = $this->rent($row);

        $this->assertRefused($this->send('change-amount', $cost, ['monthly_amount' => 3_500_000, 'effective_month' => $month]), $cost, $reason);
    }

    public function test_the_same_amount_is_refused(): void
    {
        $cost = $this->rent();

        $this->assertRefused($this->send('change-amount', $cost, ['monthly_amount' => 3_100_000, 'effective_month' => '2027-04']), $cost, 'same_amount');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function badInput(): array
    {
        return [
            'zero' => [['monthly_amount' => 0], 'monthly_amount'],
            'over the limit' => [['monthly_amount' => 1_000_000_001], 'monthly_amount'],
            'not a number' => [['monthly_amount' => 'abc'], 'monthly_amount'],
            'no month' => [['effective_month' => ''], 'effective_month'],
            'no such month' => [['effective_month' => '2027-13'], 'effective_month'],
        ];
    }

    #[DataProvider('badInput')]
    public function test_bad_input_is_refused(array $input, string $field): void
    {
        $cost = $this->rent();

        $this->send('change-amount', $cost, $input + ['monthly_amount' => 3_500_000, 'effective_month' => '2027-04'])
            ->assertSessionHasErrors($field);
        $this->assertSame(1, FixedCost::count());
    }

    public function test_change_is_atomic(): void
    {
        $cost = $this->rent();
        $this->mock(AuditLogService::class)->shouldReceive('log')->andThrow(new RuntimeException('audit down'));

        try {
            app(FixedCostService::class)->changeAmount($cost, 3_500_000, '2027-04', $this->user);
            $this->fail('The change should have failed.');
        } catch (RuntimeException) {
        }

        $this->assertSame(1, FixedCost::count());
        $this->assertSame([FixedCost::STATUS_ACTIVE, null], [$cost->fresh()->status, $cost->fresh()->end_month]);
    }

    public function test_a_second_change_on_a_stale_row_is_refused(): void
    {
        $cost = $this->rent();
        $stale = FixedCost::findOrFail($cost->id);
        $service = app(FixedCostService::class);
        $service->changeAmount($cost, 3_500_000, '2027-04', $this->user);

        try {
            $service->changeAmount($stale, 3_600_000, '2027-04', $this->user);
            $this->fail('The second change should have been refused.');
        } catch (ValidationException $refused) {
            $this->assertSame([__('messages.fixed_costs.closed')], $refused->errors()['fixed_cost']);
        }

        $this->assertSame(2, FixedCost::count());
    }

    /** @return array<string, array{string, array<int, mixed>}> */
    public static function writes(): array
    {
        return [
            'change amount' => ['changeAmount', [3_500_000, '2027-04']],
            'end' => ['end', ['2027-04']],
            'cancel' => ['cancel', ['salah ketik']],
        ];
    }

    /** TC-14: the row is locked before anything about it is decided. SQLite writes no "for update". */
    #[DataProvider('writes')]
    public function test_each_write_locks_the_row_first(string $method, array $arguments): void
    {
        $cost = $this->rent(['start_month' => '2027-03-01']);
        $inside = DB::transactionLevel() + 1;
        $queries = [];
        DB::listen(function ($query) use (&$queries, $inside) {
            if (DB::transactionLevel() >= $inside) {
                $queries[] = strtolower($query->sql);
            }
        });

        app(FixedCostService::class)->{$method}($cost, ...[...$arguments, $this->user]);

        $this->assertMatchesRegularExpression('/^select \* from [`"]fixed_costs[`"] where [`"]fixed_costs[`"]\.[`"]id[`"] = \?/', $queries[0]);
        if (DB::getDriverName() === 'mysql') {
            $this->assertStringContainsString('for update', $queries[0]);
        }
    }
}
