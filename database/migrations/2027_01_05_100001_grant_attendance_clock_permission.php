<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * REQ-015 BR-1: every existing role may clock in and out on release; the owner revokes it where it does not fit.
 * A fresh install has no roles yet, so the seeders create and grant the permissions there.
 */
return new class extends Migration
{
    private array $permissions = ['attendance-clock', 'attendance-roster-manage', 'attendance-manage'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $roles = Role::where('guard_name', 'web')->get();

        if ($roles->isEmpty()) {
            return;
        }

        foreach ($this->permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $roles->each->givePermissionTo('attendance-clock');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Deleting the model also detaches it from every role.
        Permission::whereIn('name', $this->permissions)->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
