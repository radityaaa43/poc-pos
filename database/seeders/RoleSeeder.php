<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    // Refactor the RoleSeeder to improve readability and avoid repetitive code
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->normalizeLegacyPermissionRole();

        // Read before the syncs below hand modifiers-manage to any role.
        $firstModifierGrant = Permission::where('name', 'modifiers-manage')->whereHas('roles')->doesntExist();
        $firstSoldOutGrant = Permission::where('name', 'menu-sold-out-manage')->whereHas('roles')->doesntExist();
        // REQ-015 BR-1: attendance-clock goes to every role once; later runs give it back only to its holders.
        $firstAttendanceGrant = Permission::where('name', 'attendance-clock')->whereHas('roles')->doesntExist();
        $attendanceHolders = Role::whereHas('permissions', fn ($query) => $query->where('name', 'attendance-clock'))->pluck('id');
        $cashierMaySellOut = Role::where('name', 'cashier')
            ->whereHas('permissions', fn ($query) => $query->where('name', 'menu-sold-out-manage'))->exists();

        $this->createRoleWithPermissions('users-access', '%users%');
        $this->createRoleWithPermissions('roles-access', '%roles%');
        $this->createRoleWithPermissions('permissions-access', '%permissions%');
        $this->createRoleWithPermissions('categories-access', '%categories%');
        $this->createRoleWithPermissions('products-access', '%products%');
        $this->createRoleWithPermissions('pricing-rules-access', '%pricing-rules%');
        $this->createRoleWithPermissions('customers-access', '%customers%');
        $this->createRoleWithPermissions('customer-vouchers-access', '%customer-vouchers%');
        $this->createRoleWithPermissions('customer-segments-access', '%customer-segments%');
        $this->createRoleWithPermissions('crm-campaigns-access', '%crm-campaigns%');
        $this->createRoleWithPermissions('crm-reminders-access', '%crm-reminders%');
        $this->createRoleWithPermissions('transactions-access', '%transactions%');
        $this->createRoleWithPermissions('transactions-confirm-payment', 'transactions-confirm-payment');
        $this->createRoleWithPermissions('receivables-access', '%receivables%');
        // Not '%payables%': paying a supplier is only for finance and super-admin (#744).
        $this->createRoleWithPermissions('payables-access', 'payables-access');
        $this->createRoleWithPermissions('suppliers-access', '%suppliers%');
        $this->createRoleWithPermissions('reports-access', '%reports%');
        $this->createRoleWithPermissions('profits-access', '%profits%');
        $this->createRoleWithPermissions('payment-settings-access', '%payment-settings%');
        $this->createRoleWithPermissions('payment-settings-update', 'payment-settings-update');
        $this->createRoleWithPermissions('stock-opnames-access', '%stock-opnames%');
        $this->createRoleWithPermissions('stock-mutations-access', '%stock-mutations%');
        $this->createRoleWithPermissions('sales-returns-access', '%sales-returns%');
        $this->createRoleWithPermissions('cashier-shifts-access', '%cashier-shifts%');
        $this->createRoleWithPermissions('audit-logs-access', '%audit-logs%');
        $this->createRoleWithPermissions('purchase-orders-access', '%purchase-orders%');
        $this->createRoleWithPermissions('goods-receivings-access', '%goods-receivings%');
        $this->createRoleWithPermissions('supplier-returns-access', '%supplier-returns%');
        $this->createRoleWithPermissions('stock-transfers-access', '%stock-transfers%');
        $this->createRoleWithPermissions('products-import', '%products-import%');
        $this->createRoleWithPermissions('products-export', '%products-export%');
        $this->createRoleWithPermissions('customers-import', '%customers-import%');
        $this->createRoleWithPermissions('customers-export', '%customers-export%');
        $this->createRoleWithPermissions('discounts-approve', 'discounts-approve');
        $this->createRoleWithPermissions('stock-waste-create', 'stock-waste-create');
        $this->createRoleWithPermissions('stock-waste-approve', 'stock-waste-approve');
        $this->createRoleWithPermissions('expenses-record', 'expenses-record');
        $this->createRoleWithPermissions('expenses-void', 'expenses-void');
        $this->createRoleWithPermissions('fixed-costs-manage', 'fixed-costs-manage');
        $this->createRoleWithPermissions('price-lists-access', '%price-lists%');
        $this->createRoleWithPermissions('warehouses-access', '%warehouses%');
        $this->createRoleWithPermissions('units-access', '%units%');

        $this->createRoleWithPermissions('dine-tables-access', '%dine-tables%');
        $this->createRoleWithPermissions('dine-orders-access', '%dine-orders%');
        $this->createRoleWithPermissions('payment-fees-manage', 'payment-fees-manage');
        // Whoever manages tables also takes their bookings; the pattern above does not match this name.
        // A query, not the name: seeding roles without that permission (some tests do) must not throw.
        Role::findByName('dine-tables-access')->givePermissionTo(Permission::where('name', 'dine-reservations-manage')->get());

        $superAdminRole = Role::firstOrCreate(['name' => 'super-admin']);
        $superAdminRole->syncPermissions(Permission::all());

        // Create cashier role with basic permissions for public registration
        $cashierRole = Role::firstOrCreate(['name' => 'cashier']);
        $cashierPermissions = Permission::whereIn('name', [
            'dashboard-access',
            'transactions-access',
            'pos-access',
            'cashier-shifts-access',
            'cashier-shifts-open',
            'cashier-shifts-close',
            'customers-access',
            'customers-create',
            'customers-upgrade-member',
            'receivables-access',
            'receivables-pay',
            'payables-access',
            'suppliers-access',
            'dine-orders-access',
            'dine-orders-process',
            'dine-orders-prepare',
            'dine-orders-handover',
            'dine-orders-move',
        ])->get();
        $cashierRole->syncPermissions($cashierPermissions);

        $this->createManagerRole();

        // #744: head-office finance, with super-admin the only built-in roles that pay supplier payables.
        Role::firstOrCreate(['name' => 'finance'])->syncPermissions(Permission::whereIn('name', [
            'dashboard-access', 'reports-access', 'profits-access', 'transactions-access', 'customers-access',
            'receivables-access', 'receivables-pay', 'suppliers-access', 'payables-access', 'payables-pay',
            'payment-settings-access', 'audit-logs-access',
        ])->get());

        // REQ-008 BR-3: by default, roles that edit products also manage modifiers. A shop's own roles get it
        // on the first run only, so a re-run never gives back what the owner took away (products-access is re-synced).
        Role::whereHas('permissions', fn ($query) => $query->where('name', 'products-edit'))
            ->when(! $firstModifierGrant, fn ($query) => $query->where('name', 'products-access'))
            ->get()
            ->each->givePermissionTo('modifiers-manage');

        // REQ-014 BR-2: every role that works the POS may mark a menu sold out, given on the first run only. A later
        // run restores it to the built-in cashier (re-synced above) only when the cashier still had it.
        if ($firstSoldOutGrant || $cashierMaySellOut) {
            Role::whereHas('permissions', fn ($query) => $query->where('name', 'pos-access'))
                ->when(! $firstSoldOutGrant, fn ($query) => $query->where('name', 'cashier'))
                ->get()
                ->each->givePermissionTo(Permission::where('name', 'menu-sold-out-manage')->get());
        }

        // Every built-in role is re-synced above, which strips attendance-clock: restore exactly its snapshot (all roles
        // on the first run). A query, not the name: seeding roles without that permission (some tests do) must not throw.
        Role::when(! $firstAttendanceGrant, fn ($query) => $query->whereIn('id', $attendanceHolders))
            ->get()
            ->each->givePermissionTo(Permission::where('name', 'attendance-clock')->get());

        // #650 BR-2: the built-in roles-access role is re-synced above, so give it the settings save right back.
        // A shop's own roles got it once, from the migration. manager and super-admin already sync it.
        // A query, not the name: seeding roles without that permission (some tests do) must not throw.
        Role::findByName('roles-access')->givePermissionTo(Permission::where('name', 'settings-manage')->get());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Manager: full operational scope across assigned outlets, but no
     * user/role/permission/outlet administration, gateway secrets, fixed costs or paying supplier payables.
     */
    private function createManagerRole(): void
    {
        $managerRole = Role::firstOrCreate(['name' => 'manager']);

        $excluded = Permission::where(function ($query) {
            foreach (['users-%', 'roles-%', 'permissions-%', 'outlets-%', 'whatsapp-settings-%', 'payment-settings-update', 'payment-fees-%', 'fixed-costs-%', 'payables-pay'] as $pattern) {
                $query->orWhere('name', 'like', $pattern);
            }
        })->pluck('id');

        $managerRole->syncPermissions(Permission::whereNotIn('id', $excluded)->get());
    }

    private function normalizeLegacyPermissionRole(): void
    {
        $legacyRole = Role::where('name', 'permission-access')->first();

        if (! $legacyRole) {
            return;
        }

        $finalRole = Role::firstOrCreate([
            'name' => 'permissions-access',
            'guard_name' => $legacyRole->guard_name,
        ]);

        if (DB::getSchemaBuilder()->hasTable('model_has_roles')) {
            DB::table('model_has_roles')
                ->where('role_id', $legacyRole->id)
                ->update(['role_id' => $finalRole->id]);
        }

        if (DB::getSchemaBuilder()->hasTable('role_has_permissions')) {
            DB::table('role_has_permissions')
                ->where('role_id', $legacyRole->id)
                ->update(['role_id' => $finalRole->id]);
        }

        $legacyRole->delete();
    }

    private function createRoleWithPermissions($roleName, $permissionNamePattern)
    {
        $permissions = Permission::where('name', 'like', $permissionNamePattern)->get();
        $role = Role::firstOrCreate(['name' => $roleName]);
        $role->syncPermissions($permissions);
    }
}
