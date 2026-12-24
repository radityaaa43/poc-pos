<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate([
            'name' => 'products-access',
            'guard_name' => 'web',
        ]);

        $this->category = Category::create([
            'name' => 'Test Kategori',
            'image' => '',
            'description' => '',
        ]);
    }

    private function adminUser(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $role->givePermissionTo('products-access');

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeProduct(string $title, int $i): Product
    {
        return Product::create([
            'title' => $title,
            'barcode' => 'TEST-'.$i,
            'sku' => 'SKU-'.$i,
            'image' => '',
            'description' => '',
            'buy_price' => 10000,
            'sell_price' => 15000,
            'stock' => 10,
            'category_id' => $this->category->id,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
            'min_stock' => 0,
            'max_stock' => 100,
            'is_composite' => false,
        ]);
    }

    public function test_unauthenticated_dashboard_route_redirects_to_login_not_500(): void
    {
        $this->get('/dashboard/products')
            ->assertRedirect(route('login'));
    }

    public function test_products_page_2_keeps_search_query_string(): void
    {
        for ($i = 1; $i <= 23; $i++) {
            $this->makeProduct('Produk Segar '.$i, $i);
        }
        $this->makeProduct('Minyak Goreng', 99);

        $response = $this->actingAs($this->adminUser())
            ->get('/dashboard/products?search=Segar&page=2');

        $response->assertOk();
        $response->assertInertia(function ($page) {
            $page->component('Dashboard/Products/Index')
                ->where('products.current_page', 2)
                ->where('products.last_page', 3)
                ->where('products.total', 23);

            // Pagination link ke halaman 2 harus menyertakan query search
            $links = $page->toArray()['props']['products']['links'] ?? [];
            $page2Link = collect($links)->first(fn ($l) => ($l['label'] ?? '') === '2');
            $this->assertNotNull($page2Link, 'Link halaman 2 tidak ditemukan');
            $this->assertStringContainsString('search=Segar', $page2Link['url']);
        });
    }

    public function test_per_page_query_is_honored(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->makeProduct('Produk '.$i, $i);
        }

        $response = $this->actingAs($this->adminUser())
            ->get('/dashboard/products?per_page=25');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('products.per_page', 25)
            ->where('products.total', 30)
        );
    }

    public function test_per_page_is_clamped_to_max_100(): void
    {
        $this->makeProduct('Produk A', 1);

        $response = $this->actingAs($this->adminUser())
            ->get('/dashboard/products?per_page=9999');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('products.per_page', 100)
        );
    }

    public function test_access_control_lists_honor_per_page(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']));
        User::factory()->count(12)->create();
        foreach (range(1, 12) as $i) {
            Permission::create(['name' => 'extra-'.$i, 'guard_name' => 'web']);
            Role::create(['name' => 'extra-role-'.$i, 'guard_name' => 'web']);
        }

        $this->actingAs($admin)->get('/dashboard/users')
            ->assertInertia(fn ($page) => $page->where('users.per_page', 10));
        $this->actingAs($admin)->get('/dashboard/users?per_page=5')
            ->assertInertia(fn ($page) => $page->where('users.per_page', 5));
    }

    // The roles and permissions pages group and search in the browser, so they get every row.
    public function test_role_and_permission_pages_receive_the_whole_list(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']));
        foreach (range(1, 12) as $i) {
            Permission::create(['name' => 'extra-'.$i, 'guard_name' => 'web']);
            Role::create(['name' => 'extra-role-'.$i, 'guard_name' => 'web'])->givePermissionTo('extra-'.$i);
        }

        $this->actingAs($admin)->get('/dashboard/permissions?per_page=5&search=extra-1')
            ->assertInertia(fn ($page) => $page->has('permissions', Permission::count()));
        $this->actingAs($admin)->get('/dashboard/roles?per_page=5&search=extra-role-1')
            ->assertInertia(fn ($page) => $page->has('roles', Role::count())->has('permissions', Permission::count())
                // A role's permissions carry what the page shows and nothing more.
                ->where('roles', function ($roles) {
                    $held = collect($roles)->flatMap(fn ($role) => $role['permissions']);

                    return $held->isNotEmpty() && $held->every(fn ($permission) => ! isset($permission['guard_name']));
                }));
    }
}
