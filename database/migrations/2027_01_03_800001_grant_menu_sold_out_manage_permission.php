<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * REQ-014 BR-2: on release every role that works the POS (`pos-access`), plus super-admin, may mark a menu sold out.
 * A fresh install has no roles yet, so the seeders create and grant the permission there.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $roles = Role::where('guard_name', 'web')
            ->where(fn ($query) => $query->where('name', 'super-admin')
                ->orWhereHas('permissions', fn ($permissions) => $permissions->where('name', 'pos-access')))
            ->get();

        if ($roles->isEmpty()) {
            return;
        }

        $permission = Permission::firstOrCreate(['name' => 'menu-sold-out-manage', 'guard_name' => 'web']);
        $roles->each->givePermissionTo($permission);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Deleting the model also detaches it from every role.
        Permission::where('name', 'menu-sold-out-manage')->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
