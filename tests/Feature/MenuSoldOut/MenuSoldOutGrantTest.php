<?php

namespace Tests\Feature\MenuSoldOut;

use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** REQ-014 BR-2: who may mark a menu sold out after a release, a fresh install and a re-seed. */
class MenuSoldOutGrantTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSION = 'menu-sold-out-manage';

    private function may(string $role): bool
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return Role::findByName($role)->permissions()->where('name', self::PERMISSION)->exists();
    }

    private function posRole(string $name): Role
    {
        $role = Role::create(['name' => $name]);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'pos-access']));

        return $role;
    }

    public function test_the_release_grants_every_pos_role_and_super_admin(): void
    {
        $this->posRole('kasir-toko');
        Role::create(['name' => 'gudang']);
        Role::create(['name' => 'super-admin']);

        (require database_path('migrations/2027_01_03_800001_grant_menu_sold_out_manage_permission.php'))->up();

        $this->assertSame([true, false, true], [$this->may('kasir-toko'), $this->may('gudang'), $this->may('super-admin')]);
    }

    public function test_a_fresh_seed_gives_the_cashier_and_a_shop_role(): void
    {
        $this->posRole('kasir-toko');

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->assertSame([true, true, true], [$this->may('cashier'), $this->may('kasir-toko'), $this->may('super-admin')]);
    }

    public function test_a_re_seed_keeps_the_cashier_grant(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->assertTrue($this->may('cashier'));
    }

    public function test_a_re_seed_never_gives_back_what_the_owner_revoked(): void
    {
        $shop = $this->posRole('kasir-toko');
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $shop->revokePermissionTo(self::PERMISSION);
        Role::findByName('cashier')->revokePermissionTo(self::PERMISSION);

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->assertSame([false, false], [$this->may('kasir-toko'), $this->may('cashier')]);
    }
}
