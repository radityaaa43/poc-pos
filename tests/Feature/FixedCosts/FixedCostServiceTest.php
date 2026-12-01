<?php

namespace Tests\Feature\FixedCosts;

use App\Models\AuditLog;
use App\Models\FixedCost;
use App\Models\Outlet;
use App\Models\User;
use App\Services\FixedCostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** REQ-013 AC-17 (create): a new fixed cost is stored from its start month and audited. */
class FixedCostServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_cost_is_active_from_the_first_of_its_month_and_audited(): void
    {
        $outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);
        $actor = User::factory()->create();

        $cost = app(FixedCostService::class)->create([
            'outlet_id' => $outlet->id, 'name' => 'Sewa', 'monthly_amount' => 3_100_000,
            'start_month' => '2027-01', 'end_month' => '2027-06',
        ], $actor);

        $this->assertDatabaseHas('fixed_costs', [
            'id' => $cost->id, 'outlet_id' => $outlet->id, 'name' => 'Sewa', 'monthly_amount' => 3_100_000,
            'status' => FixedCost::STATUS_ACTIVE, 'created_by' => $actor->id,
        ]);
        $this->assertSame('2027-01-01', substr((string) $cost->fresh()->start_month, 0, 10));
        $this->assertSame('2027-06-01', substr((string) $cost->fresh()->end_month, 0, 10));

        $audit = AuditLog::where('event', 'fixed_cost.created')->sole();
        $this->assertSame('fixed_costs', $audit->module);
        $this->assertSame($actor->id, $audit->user_id);
        $this->assertSame($cost->id, (int) $audit->auditable_id);
        $this->assertSame('Sewa', $audit->target_label);
        $this->assertNotNull($audit->created_at);
        $this->assertEquals(
            ['monthly_amount' => 3_100_000, 'start_month' => '2027-01-01', 'end_month' => '2027-06-01', 'status' => 'active'],
            $audit->after,
        );
        $this->assertEquals(['outlet_id' => $outlet->id, 'outlet' => 'Outlet A'], $audit->meta);
    }

    public function test_the_end_month_is_optional(): void
    {
        $outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);

        $cost = app(FixedCostService::class)->create([
            'outlet_id' => $outlet->id, 'name' => 'Internet', 'monthly_amount' => 1, 'start_month' => '2027-01',
        ], User::factory()->create());

        $this->assertNull($cost->fresh()->end_month);
    }
}
