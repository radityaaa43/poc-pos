<?php

namespace Tests\Feature\Authorization;

use App\Models\Payable;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** #744: by default only super-admin and finance pay supplier payables; receivables stay with the cashier. */
class PayablesPayRolesTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2027_01_04_100001_restrict_payables_pay_to_finance.php');
    }

    private function payable(): Payable
    {
        return Payable::create([
            'supplier_id' => Supplier::create(['name' => 'Supplier Tagihan'])->id,
            'document_number' => 'INV-744',
            'total' => 100000,
            'paid' => 0,
            'due_date' => now()->addDays(7),
            'status' => 'unpaid',
        ]);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function holders(string $permission): array
    {
        return Role::whereHas('permissions', fn ($query) => $query->where('name', $permission))
            ->orderBy('name')->pluck('name')->all();
    }

    public function test_after_seeding_only_super_admin_and_finance_hold_payables_pay(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->assertSame(['finance', 'super-admin'], $this->holders('payables-pay'));
        $this->assertContains('cashier', $this->holders('receivables-pay'));
        $this->assertContains('finance', $this->holders('receivables-pay'));
        $this->assertTrue(Role::findByName('cashier')->hasPermissionTo('payables-access'));
    }

    public function test_manager_gets_403_on_the_pay_route_and_finance_succeeds(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $payable = $this->payable();
        $payload = ['amount' => 40000, 'paid_at' => now()->toDateString(), 'method' => 'cash'];

        $this->actingAs($this->userWithRole('manager'))
            ->post(route('payables.pay', $payable), $payload)
            ->assertForbidden();
        $this->assertSame(0, $payable->payments()->count());

        $this->actingAs($this->userWithRole('finance'))
            ->post(route('payables.pay', $payable), $payload)
            ->assertRedirect(route('payables.show', $payable))
            ->assertSessionHas('success');
        $this->assertSame(1, $payable->payments()->count());
    }

    public function test_migration_takes_payables_pay_from_the_built_in_roles_only(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        // The state of an install from before this change.
        Role::findByName('cashier')->givePermissionTo('payables-pay');
        Role::findByName('manager')->givePermissionTo('payables-pay');
        Role::findByName('payables-access')->givePermissionTo('payables-pay');
        Role::findByName('finance')->delete();
        $shopRole = Role::create(['name' => 'bendahara', 'guard_name' => 'web']);
        $shopRole->givePermissionTo(['payables-access', 'payables-pay']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->migration()->up();

        $this->assertSame(['bendahara', 'finance', 'super-admin'], $this->holders('payables-pay'));
        $this->assertTrue(Role::findByName('cashier')->hasPermissionTo('receivables-pay'));
        $this->assertTrue(Role::findByName('cashier')->hasPermissionTo('payables-access'));
        $this->assertTrue(Role::findByName('manager')->hasPermissionTo('payables-access'));
        $this->assertTrue(Role::findByName('payables-access')->hasPermissionTo('payables-access'));
        $this->assertEqualsCanonicalizing(
            ['dashboard-access', 'reports-access', 'profits-access', 'transactions-access', 'customers-access',
                'receivables-access', 'receivables-pay', 'suppliers-access', 'payables-access', 'payables-pay',
                'payment-settings-access', 'audit-logs-access'],
            Role::findByName('finance')->permissions->pluck('name')->all(),
        );
    }

    public function test_migration_keeps_an_existing_finance_role_and_down_restores_the_two_grants(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Role::findByName('finance')->syncPermissions(['payables-access']);

        $this->migration()->up();

        $this->assertSame(['payables-access'], Role::findByName('finance')->permissions->pluck('name')->all());

        $this->migration()->down();

        $this->assertSame(['cashier', 'manager', 'payables-access', 'super-admin'], $this->holders('payables-pay'));
    }

    public function test_migration_does_nothing_on_an_empty_database(): void
    {
        $this->migration()->up();

        $this->assertSame(0, Role::count());
        $this->assertSame(0, Permission::count());
    }
}
