<?php

namespace Tests\Feature\Attendance;

use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** REQ-015 BR-1: who may clock in after a release, a fresh install and a re-seed. */
class AttendanceGrantTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSION = 'attendance-clock';

    private function may(string $role): bool
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return Role::findByName($role)->permissions()->where('name', self::PERMISSION)->exists();
    }

    private function seedAll(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    public function test_first_seed_grants_every_role(): void
    {
        Role::create(['name' => 'kasir-toko']);

        $this->seedAll();

        // A pattern role (users-access), the built-in cashier and manager, a shop's own role and super-admin.
        foreach (['users-access', 'cashier', 'manager', 'kasir-toko', 'super-admin'] as $role) {
            $this->assertTrue($this->may($role), $role);
        }
        $this->assertTrue(Role::findByName('manager')->hasPermissionTo('attendance-roster-manage'));
        $this->assertTrue(Role::findByName('manager')->hasPermissionTo('attendance-manage'));
        $this->assertFalse(Role::findByName('cashier')->hasPermissionTo('attendance-manage'));
    }

    public function test_reseed_keeps_revokes(): void
    {
        $shop = Role::create(['name' => 'kasir-toko']);
        $this->seedAll();
        Role::findByName('cashier')->revokePermissionTo(self::PERMISSION);
        Role::findByName('users-access')->revokePermissionTo(self::PERMISSION);

        $this->seedAll();

        $this->assertSame([false, false, true, true], [
            $this->may('cashier'), $this->may('users-access'), $this->may('kasir-toko'), $this->may('products-access'),
        ]);
        $this->assertTrue($this->may('super-admin'));
        $this->assertTrue($shop->fresh()->hasPermissionTo(self::PERMISSION));
    }

    public function test_migration_grants_existing_roles(): void
    {
        Role::create(['name' => 'kasir-toko']);
        Role::create(['name' => 'gudang']);

        (require database_path('migrations/2027_01_04_400001_grant_attendance_clock_permission.php'))->up();

        $this->assertSame([true, true], [$this->may('kasir-toko'), $this->may('gudang')]);
        // The seeder run that follows a deploy keeps it: the permission already has holders.
        $this->seedAll();
        $this->assertTrue($this->may('kasir-toko'));
        $this->assertSame(3, Permission::where('name', 'like', 'attendance-%')->count());
    }

    public function test_migration_without_roles_is_a_no_op(): void
    {
        (require database_path('migrations/2027_01_04_400001_grant_attendance_clock_permission.php'))->up();

        $this->assertSame(0, Permission::where('name', 'like', 'attendance-%')->count());
    }
}
