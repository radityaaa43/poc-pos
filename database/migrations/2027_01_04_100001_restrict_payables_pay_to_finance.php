<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * #744: by default only super-admin and a new built-in `finance` role pay supplier payables. Existing installs lose
 * `payables-pay` on the built-in cashier, manager and payables-access roles; a shop's own roles are left as they are. A fresh install has
 * no roles yet, so the seeders build them there.
 */
return new class extends Migration
{
    // The built-in roles that held it: cashier and manager, and the `payables-access` bundle role the seeder built with '%payables%'.
    private const BUILT_IN = ['cashier', 'manager', 'payables-access'];

    // Kept here, not read from RoleSeeder, so a later seeder change cannot alter what this migration did.
    private const FINANCE_PERMISSIONS = [
        'dashboard-access', 'reports-access', 'profits-access', 'transactions-access', 'customers-access',
        'receivables-access', 'receivables-pay', 'suppliers-access', 'payables-access', 'payables-pay',
        'payment-settings-access', 'audit-logs-access',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $builtIn = Role::where('guard_name', 'web')->whereIn('name', self::BUILT_IN)->get();

        if ($builtIn->isEmpty()) {
            return;
        }

        // A missing permission means nothing to revoke; never pass null to revokePermissionTo (it would fail, not skip).
        if ($pay = Permission::where('name', 'payables-pay')->where('guard_name', 'web')->first()) {
            $builtIn->each->revokePermissionTo($pay);
        }

        // An existing `finance` role was made by the shop: keep it as it is.
        $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);

        if ($finance->wasRecentlyCreated) {
            $finance->syncPermissions(Permission::whereIn('name', self::FINANCE_PERMISSIONS)->where('guard_name', 'web')->get());
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // `finance` stays: users may already hold it.
        if ($pay = Permission::where('name', 'payables-pay')->where('guard_name', 'web')->first()) {
            Role::where('guard_name', 'web')->whereIn('name', self::BUILT_IN)->get()->each->givePermissionTo($pay);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
