<?php

namespace Tests\Feature\Inventory;

use App\Models\Outlet;
use App\Models\PaymentFeeRate;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutletDeleteTest extends TestCase
{
    use RefreshDatabase;

    /** REQ-013 AC-33: fee rates keep their outlet, with or without a warehouse. */
    public function test_rates_block_delete(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $user->markEmailAsVerified();
        $bare = Outlet::create(['code' => 'MAL', 'name' => 'Malabar']);
        $stocked = Outlet::create(['code' => 'TKB', 'name' => 'Tebet']);
        Warehouse::create(['outlet_id' => $stocked->id, 'code' => 'TKB', 'name' => 'Tebet', 'type' => 'branch', 'is_active' => true]);

        foreach ([$bare, $stocked] as $outlet) {
            PaymentFeeRate::create([
                'outlet_id' => $outlet->id, 'method' => 'qris', 'rate_percent' => '0.7', 'fixed_amount' => 0,
                'effective_from' => '2026-12-01',
            ]);

            $this->withSession($this->recentlyConfirmedSession())->actingAs($user)
                ->delete(route('settings.outlets.destroy', $outlet))
                ->assertSessionHas('error', 'Outlet yang sudah digunakan tidak dapat dihapus. Nonaktifkan outlet sebagai gantinya.');
            $this->assertDatabaseHas('outlets', ['id' => $outlet->id]);
        }
    }
}
