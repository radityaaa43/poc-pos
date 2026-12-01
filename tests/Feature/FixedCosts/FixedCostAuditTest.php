<?php

namespace Tests\Feature\FixedCosts;

use App\Models\AuditLog;
use App\Models\FixedCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** REQ-013 AC-17: a change, an end and a cancel each say who, when, which cost, the values before and after. */
class FixedCostAuditTest extends TestCase
{
    use ActsOnFixedCosts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arrangeManager();
    }

    public function test_an_amount_change_records_both_rows(): void
    {
        $old = $this->rent();

        $this->send('change-amount', $old, ['monthly_amount' => 3_500_000, 'effective_month' => '2027-04']);

        $new = FixedCost::whereKeyNot($old->id)->sole();
        $this->assertAudited(
            'fixed_cost.amount_changed', $old,
            $this->values(3_100_000, '2027-01-01', null, 'active'),
            $this->values(3_500_000, '2027-04-01', null, 'active'),
            ['mode' => 'forward', 'old_id' => $old->id, 'new_id' => $new->id],
        );
    }

    public function test_a_replacement_is_recorded_as_an_amount_change(): void
    {
        $old = $this->rent(['start_month' => '2027-03-01']);

        $this->send('change-amount', $old, ['monthly_amount' => 3_500_000, 'effective_month' => '2027-03']);

        $new = FixedCost::whereKeyNot($old->id)->sole();
        $this->assertAudited(
            'fixed_cost.amount_changed', $old,
            $this->values(3_100_000, '2027-03-01', null, 'active'),
            $this->values(3_500_000, '2027-03-01', null, 'active'),
            ['mode' => 'replace', 'old_id' => $old->id, 'new_id' => $new->id],
        );
    }

    public function test_an_end_is_recorded(): void
    {
        $cost = $this->rent();

        $this->send('end', $cost, ['end_month' => '2027-03']);

        $this->assertAudited(
            'fixed_cost.ended', $cost,
            $this->values(3_100_000, '2027-01-01', null, 'active'),
            $this->values(3_100_000, '2027-01-01', '2027-03-01', 'ended'),
        );
    }

    public function test_a_cancel_is_recorded_with_its_reason(): void
    {
        $cost = $this->rent(['start_month' => '2027-03-01']);

        $this->send('cancel', $cost, ['reason' => 'salah ketik']);

        $this->assertAudited(
            'fixed_cost.cancelled', $cost,
            $this->values(3_100_000, '2027-03-01', null, 'active'),
            $this->values(3_100_000, '2027-03-01', null, 'cancelled'),
            ['reason' => 'salah ketik'],
        );
    }

    private function values(int $amount, string $start, ?string $end, string $status): array
    {
        return ['monthly_amount' => $amount, 'start_month' => $start, 'end_month' => $end, 'status' => $status];
    }

    /** One entry, holding these values and nothing else about the cost. */
    private function assertAudited(string $event, FixedCost $cost, array $before, array $after, array $meta = []): void
    {
        $audit = AuditLog::sole();

        $this->assertSame(
            [$event, 'fixed_costs', $this->user->id, $cost->id, 'Sewa'],
            [$audit->event, $audit->module, $audit->user_id, $audit->auditable_id, $audit->target_label],
        );
        $this->assertNotNull($audit->created_at);
        $this->assertEquals($before, $audit->before);
        $this->assertEquals($after, $audit->after);
        $this->assertEquals(['outlet_id' => $this->outlet->id, 'outlet' => $this->outlet->name] + $meta, $audit->meta);
    }
}
