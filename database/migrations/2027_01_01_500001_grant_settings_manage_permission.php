<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * #650: the store, loyalty, printer and sales-target writes now need `settings-manage`. BR-2: on release every role
 * that can manage roles keeps the save right, plus manager and super-admin. A fresh install has no roles yet, so the
 * seeders create and grant the permission there.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $roles = Role::where('guard_name', 'web')
            ->where(fn ($query) => $query->whereIn('name', ['super-admin', 'manager'])
                ->orWhereHas('permissions', fn ($permissions) => $permissions->where('name', 'roles-update')))
            ->get();

        if ($roles->isEmpty()) {
            return;
        }

        $permission = Permission::firstOrCreate(['name' => 'settings-manage', 'guard_name' => 'web']);
        $roles->each->givePermissionTo($permission);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Deleting the model also detaches it from every role.
        Permission::where('name', 'settings-manage')->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
