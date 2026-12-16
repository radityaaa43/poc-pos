<?php

namespace Tests\Feature\SalesReturn;

use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// #730, REQ-003 AC-22: a user holding the return permissions returns any sale of the outlets they can use, not only their own; never another outlet's.
class ReturnOtherCashiersSaleTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outletA;

    private Warehouse $warehouseA;

    private User $cashier;

    private User $supervisor;

    private User $outsider;

    private Transaction $sale;

    private TransactionDetail $detail;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite(); // a refusal renders the error page
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->outletA = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true, 'is_sales_enabled' => true]);
        $outletB = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->warehouseA = Warehouse::create(['outlet_id' => $this->outletA->id, 'code' => 'WH-A', 'name' => 'Gudang A', 'type' => 'branch', 'is_active' => true]);
        Warehouse::create(['outlet_id' => $outletB->id, 'code' => 'WH-B', 'name' => 'Gudang B', 'type' => 'branch', 'is_active' => true]);

        $permissions = ['sales-returns-access', 'sales-returns-create', 'sales-returns-complete'];
        $this->cashier = $this->userAt($this->outletA, $permissions);
        $this->supervisor = $this->userAt($this->outletA, $permissions);
        $this->outsider = $this->userAt($outletB, $permissions);
        CashierShift::create([
            'user_id' => $this->supervisor->id, 'opened_by' => $this->supervisor->id, 'opened_at' => now(),
            'opening_cash' => 100000, 'expected_cash' => 100000, 'status' => 'open',
        ]);

        // The sale was rung up by the cashier at outlet A.
        $product = Product::create([
            'title' => 'Teh', 'sku' => 'SKU-1', 'barcode' => 'BC-1', 'buy_price' => 5000, 'sell_price' => 10000, 'stock' => 10,
            'image' => 'products/t.jpg', 'description' => 'x', 'tax_rate' => 0,
            'category_id' => Category::create(['name' => 'Kategori', 'image' => 'categories/t.jpg', 'description' => 'x'])->id,
        ]);
        ProductWarehouse::create(['product_id' => $product->id, 'warehouse_id' => $this->warehouseA->id, 'stock' => 10]);
        $this->sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouseA->id, 'invoice' => 'INV-730',
            'cash' => 0, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'grand_total' => 10000,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        $this->detail = TransactionDetail::create([
            'transaction_id' => $this->sale->id, 'product_id' => $product->id, 'qty' => 1, 'conversion_factor' => 1,
            'base_unit_price' => 10000, 'unit_price' => 10000, 'price' => 10000, 'discount_total' => 0, 'cost_total' => 5000,
        ]);
        $this->sale->profits()->create(['total' => 5000]);
    }

    public function test_a_supervisor_returns_a_sale_another_cashier_rang_up_on_the_web(): void
    {
        $this->actingAs($this->supervisor)->get(route('sales-returns.create', $this->sale))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('transaction.invoice', 'INV-730'));

        $return = $this->webDraft($this->supervisor);

        $this->assertSame($this->supervisor->id, $return->cashier_id);
        $this->actingAs($this->supervisor)->get(route('sales-returns.show', $return))->assertOk();
        $this->actingAs($this->supervisor)->post(route('sales-returns.complete', $return))->assertSessionHasNoErrors();
        $this->assertSame('completed', $return->fresh()->status);
    }

    public function test_a_supervisor_returns_a_sale_another_cashier_rang_up_through_the_api(): void
    {
        Sanctum::actingAs($this->supervisor, ['*']);

        $this->getJson(route('api.sales-returns.create', $this->sale))->assertOk()->assertJsonPath('data.invoice', 'INV-730');
        $id = $this->postJson(route('api.sales-returns.store'), $this->payload() + ['transaction_id' => $this->sale->id])
            ->assertCreated()->json('data.id');
        $this->getJson(route('api.sales-returns.show', $id))->assertOk();
        $this->postJson(route('api.sales-returns.complete', $id))->assertOk();
    }

    public function test_the_returns_list_shows_returns_of_the_outlets_sales_whoever_rang_them_up(): void
    {
        $own = $this->webDraft($this->cashier);

        $this->actingAs($this->supervisor)->get(route('sales-returns.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('salesReturns.data', 1)->where('salesReturns.data.0.id', $own->id));

        Sanctum::actingAs($this->supervisor, ['*']);
        $this->getJson(route('api.sales-returns.index'))->assertOk()->assertJsonPath('data.0.id', $own->id);
    }

    public function test_a_user_of_another_outlet_gets_404_for_the_sale_and_its_return_on_the_web(): void
    {
        $return = $this->webDraft($this->cashier);

        $this->actingAs($this->outsider)->get(route('sales-returns.create', $this->sale))->assertNotFound();
        $this->actingAs($this->outsider)->post(route('sales-returns.store', $this->sale), $this->payload())->assertNotFound();
        $this->actingAs($this->outsider)->get(route('sales-returns.show', $return))->assertNotFound();
        $this->actingAs($this->outsider)->get(route('sales-returns.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('salesReturns.data', 0));
        $this->assertSame(1, SalesReturn::count());
    }

    public function test_a_user_of_another_outlet_gets_404_for_the_sale_and_its_return_through_the_api(): void
    {
        $return = $this->webDraft($this->cashier);

        Sanctum::actingAs($this->outsider, ['*']);
        $this->getJson(route('api.sales-returns.create', $this->sale))->assertNotFound();
        $this->postJson(route('api.sales-returns.store'), $this->payload() + ['transaction_id' => $this->sale->id])->assertNotFound();
        $this->getJson(route('api.sales-returns.show', $return))->assertNotFound();
        $this->getJson(route('api.sales-returns.index'))->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(1, SalesReturn::count());
    }

    /** @param  list<string>  $permissions */
    private function userAt(Outlet $outlet, array $permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);
        $user->outlets()->attach($outlet->id, ['is_default' => true]);

        return $user;
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'return_type' => 'refund_cash',
            'items' => [['transaction_detail_id' => $this->detail->id, 'qty_return' => 1, 'return_reason' => 'Salah pesan', 'restock_to_inventory' => true]],
        ];
    }

    private function webDraft(User $by): SalesReturn
    {
        $this->actingAs($by)->post(route('sales-returns.store', $this->sale), $this->payload())->assertSessionHasNoErrors();

        return SalesReturn::latest('id')->firstOrFail();
    }
}
