<?php

namespace Tests\Feature\FixedCosts;

use App\Http\Middleware\EnsureApiStepUp;
use App\Models\FixedCost;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** REQ-013 AC-33: an outlet with fixed costs is deactivated, never deleted. */
class OutletDeleteTest extends TestCase
{
    use ManagesFixedCosts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arrangeManager();
        Permission::firstOrCreate(['name' => 'outlets-delete', 'guard_name' => 'web']);
        $this->user->givePermissionTo('outlets-delete');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_outlet_with_fixed_costs_is_not_deleted(bool $hasWarehouse): void
    {
        $outlet = $this->makeOutlet('OUT-B');
        $this->user->outlets()->attach($outlet->id);
        if ($hasWarehouse) {
            Warehouse::create([
                'outlet_id' => $outlet->id, 'code' => 'WH-B1', 'name' => 'WH-B1', 'type' => 'branch',
                'is_active' => true, 'sort_order' => 0,
            ]);
        }
        // Even a cancelled cost is history.
        FixedCost::factory()->create(['outlet_id' => $outlet->id, 'status' => FixedCost::STATUS_CANCELLED]);

        $this->withSession($this->recentlyConfirmedSession())->actingAs($this->user)
            ->delete(route('settings.outlets.destroy', $outlet))
            ->assertSessionHas('error');

        Sanctum::actingAs($this->user, ['*']);
        $this->withoutMiddleware(EnsureApiStepUp::class)
            ->deleteJson(route('api.settings.outlets.destroy', $outlet))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('outlet');

        $this->assertModelExists($outlet);
    }
}
