<?php

namespace Tests\Feature\Settings;

use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** #650: the store, loyalty, printer and sales-target writes need `settings-manage`, on the web and the API. */
class SettingsManagePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}> kind, a valid payload, a key it writes and the value */
    public static function writes(): array
    {
        return [
            'target' => ['target', ['monthly_sales_target' => 5000000], 'monthly_sales_target', '5000000'],
            'store' => ['store', ['store_name' => 'Toko Baru', 'store_address' => 'Jl. Merdeka 1'], 'store_name', 'Toko Baru'],
            'printer' => ['printer', ['printer_auto_print' => true, 'printer_paper_size' => '58mm'], 'printer_paper_size', '58mm'],
            'loyalty' => ['loyalty', [
                'enable_earn' => true, 'enable_redeem' => true, 'earn_rate_amount' => 1234, 'redeem_point_value' => 1,
                'tiers' => ['regular' => 0, 'silver' => 500, 'gold' => 1000, 'platinum' => 2000],
            ], 'loyalty_earn_rate_amount', '1234'],
        ];
    }

    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        return $user;
    }

    /** @return array<int, array<string, mixed>> every settings row: the migrations seed some, so "unchanged" compares values */
    private function settingsRows(): array
    {
        return Setting::query()->orderBy('id')->get(['id', 'key', 'value'])->toArray();
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('writes')]
    public function test_a_web_write_without_settings_manage_is_refused_and_changes_nothing(string $kind, array $payload, string $key, string $value): void
    {
        $before = $this->settingsRows();

        $this->actingAs($this->userWith('dashboard-access'))
            ->post(route("settings.{$kind}.update"), $payload)
            ->assertForbidden();

        $this->assertSame($before, $this->settingsRows());
        $this->assertDatabaseMissing('settings', ['key' => $key, 'value' => $value]);
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('writes')]
    public function test_a_web_write_with_settings_manage_saves(string $kind, array $payload, string $key, string $value): void
    {
        $this->actingAs($this->userWith('dashboard-access', 'settings-manage'))
            ->post(route("settings.{$kind}.update"), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('settings', ['key' => $key, 'value' => $value]);
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('writes')]
    public function test_an_api_write_needs_the_settings_manage_ability(string $kind, array $payload, string $key, string $value): void
    {
        $user = $this->userWith('dashboard-access', 'settings-manage');
        $before = $this->settingsRows();

        Sanctum::actingAs($user, ['dashboard-access']);
        $this->postJson(route("api.settings.{$kind}.update"), $payload)->assertForbidden();
        $this->assertSame($before, $this->settingsRows());

        Sanctum::actingAs($user, ['dashboard-access', 'settings-manage']);
        $this->postJson(route("api.settings.{$kind}.update"), $payload)->assertOk();
        $this->assertDatabaseHas('settings', ['key' => $key, 'value' => $value]);
    }

    public function test_the_settings_pages_stay_readable_without_settings_manage(): void
    {
        $this->actingAs($this->userWith('dashboard-access'));

        foreach (['target', 'store', 'printer', 'loyalty'] as $kind) {
            $this->get(route("settings.{$kind}"))->assertOk();
        }
    }

    private function runMigration(): void
    {
        (require database_path('migrations/2027_01_01_500001_grant_settings_manage_permission.php'))->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    // BR-2: an existing shop keeps its save right through any role that can manage roles.
    public function test_the_migration_grants_roles_that_manage_roles_and_no_other(): void
    {
        Permission::where('name', 'settings-manage')->get()->each->delete(); // the database before this release
        $owner = Role::create(['name' => 'pemilik']);
        $owner->givePermissionTo('roles-update');
        $clerk = Role::create(['name' => 'staf']);
        $clerk->givePermissionTo('roles-access', 'dashboard-access');
        Role::create(['name' => 'manager']);
        Role::create(['name' => 'super-admin']);

        $this->runMigration();

        $this->assertTrue($owner->fresh()->hasPermissionTo('settings-manage'));
        $this->assertTrue(Role::findByName('manager')->hasPermissionTo('settings-manage'));
        $this->assertTrue(Role::findByName('super-admin')->hasPermissionTo('settings-manage'));
        $this->assertFalse($clerk->fresh()->hasPermissionTo('settings-manage'));
    }

    public function test_the_seeders_grant_manager_super_admin_and_roles_access_only(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(RoleSeeder::class); // a re-run re-syncs the built-in roles and must not take it away

        $holders = Permission::findByName('settings-manage')->roles()->pluck('name')->sort()->values()->all();

        $this->assertSame(['manager', 'roles-access', 'super-admin'], $holders);
    }
}
