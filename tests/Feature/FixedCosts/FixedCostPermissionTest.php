<?php

namespace Tests\Feature\FixedCosts;

use App\Models\FixedCost;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** REQ-013 AC-16: only `fixed-costs-manage` opens the page or sends its actions. */
class FixedCostPermissionTest extends TestCase
{
    use ManagesFixedCosts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arrangeManager();
        $this->user->revokePermissionTo('fixed-costs-manage');
    }

    public function test_every_route_is_forbidden_without_the_permission(): void
    {
        $this->actingAs($this->user)->get(route('fixed-costs.index'))->assertForbidden();
        $this->actingAs($this->user)->post(route('fixed-costs.store'), $this->form())->assertForbidden();
        $this->assertSame(0, FixedCost::count());

        $cost = FixedCost::factory()->create(['outlet_id' => $this->outlet->id, 'start_month' => '2027-03-01']);
        foreach (['change-amount', 'end', 'cancel'] as $action) {
            $this->actingAs($this->user)->post(route("fixed-costs.{$action}", $cost), self::VALID_ACTIONS)->assertForbidden();
        }

        $this->assertSame([1, FixedCost::STATUS_ACTIVE], [FixedCost::count(), $cost->fresh()->status]);
    }

    public function test_report_total_without_the_manage_permission(): void
    {
        Permission::firstOrCreate(['name' => 'profits-access', 'guard_name' => 'web']);
        $this->user->givePermissionTo('profits-access');
        Warehouse::create([
            'outlet_id' => $this->outlet->id, 'code' => 'WH-A1', 'name' => 'WH-A1', 'type' => 'branch',
            'is_active' => true, 'sort_order' => 0,
        ]);
        FixedCost::factory()->create(['outlet_id' => $this->outlet->id, 'start_month' => '2027-03-01']);

        $this->actingAs($this->user)
            ->get(route('reports.profits.index', ['start_date' => '2027-03-01', 'end_date' => '2027-03-10']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.fixed_cost_total', 1_000_000));
        $this->actingAs($this->user)->get(route('fixed-costs.index'))->assertForbidden();
    }

    public function test_only_its_own_role_and_super_admin_hold_the_permission(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->assertTrue(Role::findByName('super-admin')->hasPermissionTo('fixed-costs-manage'));
        $this->assertTrue(Role::findByName('fixed-costs-manage')->hasPermissionTo('fixed-costs-manage'));
        $this->assertFalse(Role::findByName('manager')->hasPermissionTo('fixed-costs-manage'));
        $this->assertFalse(Role::findByName('cashier')->hasPermissionTo('fixed-costs-manage'));
    }

    public function test_no_api_route_writes_fixed_costs(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => $route->uri())
            ->filter(fn (string $uri) => str_starts_with($uri, 'api/') && str_contains($uri, 'fixed-cost'));

        $this->assertSame([], $routes->values()->all());
    }
}
