<?php

namespace Tests\Feature\DineIn;

use App\Models\DineArea;
use App\Models\DiningTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DineTableManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->markEmailAsVerified();
        $this->user->givePermissionTo(Permission::firstOrCreate([
            'name' => 'dine-tables-access',
            'guard_name' => 'web',
        ]));
        foreach (['dine-tables-create', 'dine-tables-update', 'dine-tables-delete'] as $permission) {
            $this->user->givePermissionTo(Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]));
        }
    }

    public function test_area_writes_need_their_own_permission(): void
    {
        $area = DineArea::create(['name' => 'Area Tetap', 'is_active' => true]);

        $viewer = User::factory()->create();
        $viewer->markEmailAsVerified();
        $viewer->givePermissionTo(Permission::firstOrCreate([
            'name' => 'dine-tables-access',
            'guard_name' => 'web',
        ]));

        $this->actingAs($viewer)
            ->post(route('dine-areas.store'), ['name' => 'Area Baru', 'is_active' => true])
            ->assertForbidden();
        $this->actingAs($viewer)
            ->patch(route('dine-areas.update', $area), ['name' => 'Area Berubah', 'is_active' => true])
            ->assertForbidden();
        $this->actingAs($viewer)
            ->delete(route('dine-areas.destroy', $area))
            ->assertForbidden();

        $this->assertDatabaseMissing('dine_areas', ['name' => 'Area Baru']);
        $this->assertDatabaseHas('dine_areas', ['id' => $area->id, 'name' => 'Area Tetap']);
    }

    public function test_store_persists_initial_grid_position(): void
    {
        $this->actingAs($this->user)
            ->post(route('dine-tables.store'), [
                'name' => 'Meja Sudut',
                'capacity' => 4,
                'shape' => 'square',
                'pos_x' => 7,
                'pos_y' => 9,
                'sort_order' => 0,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('dine_tables', [
            'name' => 'Meja Sudut',
            'pos_x' => 7,
            'pos_y' => 9,
        ]);
    }

    public function test_store_rejects_positions_outside_floor_plan_grid(): void
    {
        $this->actingAs($this->user)
            ->post(route('dine-tables.store'), [
                'name' => 'Meja Invalid',
                'capacity' => 4,
                'shape' => 'square',
                'pos_x' => 25,
                'pos_y' => 15,
                'sort_order' => 0,
                'is_active' => true,
            ])
            ->assertSessionHasErrors(['pos_x', 'pos_y']);

        $this->assertDatabaseMissing('dine_tables', ['name' => 'Meja Invalid']);
    }

    public function test_destroy_area_with_tables_is_refused_with_a_validation_error(): void
    {
        $area = DineArea::create(['name' => 'Area Test', 'is_active' => true]);
        DiningTable::create(['dine_area_id' => $area->id, 'name' => 'M1', 'is_active' => true]);

        $this->actingAs($this->user)
            ->delete(route('dine-areas.destroy', $area))
            ->assertSessionHasErrors(['area' => 'Area memiliki meja. Hapus atau pindahkan meja terlebih dahulu.']);

        $this->assertDatabaseHas('dine_areas', ['id' => $area->id]);
    }

    public function test_index_filters_active_and_inactive_tables_independently(): void
    {
        $area = DineArea::create(['name' => 'Area Test', 'is_active' => true]);
        $active = DiningTable::create(['dine_area_id' => $area->id, 'name' => 'Aktif', 'is_active' => true]);
        DiningTable::create(['dine_area_id' => $area->id, 'name' => 'Nonaktif', 'is_active' => false]);

        $this->actingAs($this->user)
            ->get(route('dine-tables.index', ['is_active' => 'active']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->has('tables', 1)
                ->where('tables.0.id', $active->id)
                ->where('filters.is_active', 'active'));

        $this->actingAs($this->user)
            ->get(route('dine-tables.index', ['is_active' => 'inactive']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->has('tables', 1)
                ->where('tables.0.name', 'Nonaktif')
                ->where('filters.is_active', 'inactive'));
    }

    public function test_index_lists_a_table_saved_without_an_area(): void
    {
        $table = DiningTable::create(['name' => 'Tanpa Area', 'is_active' => true]);

        $this->actingAs($this->user)
            ->get(route('dine-tables.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->has('tables', 1)
                ->where('tables.0.id', $table->id));
    }

    // PNG needs ext-imagick, which neither the host setup nor CI installs; SVG needs nothing (#118).
    public function test_qr_serves_an_svg_without_needing_imagick(): void
    {
        $table = DiningTable::create(['name' => 'M1', 'is_active' => true]);

        $response = $this->actingAs($this->user)->get(route('dine-tables.qr', $table));

        $response->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->assertStringContainsString('<svg', $response->getContent());
    }
}
