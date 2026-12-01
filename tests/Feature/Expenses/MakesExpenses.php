<?php

namespace Tests\Feature\Expenses;

use App\Models\OperatingExpense;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;

trait MakesExpenses
{
    private function makeOutlet(string $code, bool $active = true): Outlet
    {
        return Outlet::create(['code' => $code, 'name' => "Outlet $code", 'is_active' => $active]);
    }

    /** @param  array<int, Outlet>  $outlets  the first one is the default */
    private function userWith(array $permissions, array $outlets = []): User
    {
        // The factory leaves the locale off the model, and the test client asks for English.
        $user = User::factory()->create(['locale' => 'id']);

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
            $user->givePermissionTo($permission);
        }
        foreach ($outlets as $index => $outlet) {
            $user->outlets()->attach($outlet->id, ['is_default' => $index === 0]);
        }

        return $user;
    }

    /** A row written straight to the table, so a test can arrange voided and back-dated records. */
    private function expense(Outlet $outlet, int $amount, string $date, array $attributes = []): OperatingExpense
    {
        return OperatingExpense::forceCreate([
            'outlet_id' => $outlet->id,
            'category' => 'utilities',
            'expense_date' => $date,
            'amount' => $amount,
            'status' => OperatingExpense::STATUS_RECORDED,
            'client_key' => (string) Str::uuid(),
            ...$attributes,
        ]);
    }

    /** @return array<string, string> */
    private function voidedOn(string $date): array
    {
        return ['status' => OperatingExpense::STATUS_VOIDED, 'voided_on' => $date];
    }

    private function postExpense(User $user, array $data): TestResponse
    {
        return $this->actingAs($user)->from(route('expenses.index'))->post(route('expenses.store'), $data);
    }

    /** @return array<string, mixed> the Inertia props of the list page */
    private function listPage(User $user, array $query = []): array
    {
        return $this->actingAs($user)->get(route('expenses.index', $query))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Expenses/Index'))
            ->inertiaProps();
    }
}
