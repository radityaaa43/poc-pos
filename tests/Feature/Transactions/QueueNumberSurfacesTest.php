<?php

namespace Tests\Feature\Transactions;

use App\Http\Resources\TransactionResource;
use App\Models\Cart;
use App\Models\Category;
use App\Models\KitchenItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\ThermalPrintService;
use App\Support\Kitchen\KitchenOrders;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * REQ-012 AC-04, AC-11 and AC-12 (#655): where a queue number shows, and where it never does.
 */
class QueueNumberSurfacesTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = ['name' => 'Toko', 'address' => '', 'phone' => '', 'email' => '', 'website' => '', 'logo' => null, 'logo_data' => null];

    private User $cashier;

    private Outlet $outlet;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->cashier->markEmailAsVerified();
        $this->outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);
        $warehouse = Warehouse::create(['code' => 'WH-A', 'name' => 'Gudang A', 'status' => 'active', 'outlet_id' => $this->outlet->id]);
        $this->cashier->outlets()->attach($this->outlet->id, ['is_default' => true]);
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 0, null, $warehouse->id);
        $category = Category::create(['name' => 'Kategori', 'image' => 'categories/t.jpg', 'description' => 'x']);
        $this->product = Product::create([
            'title' => 'Nasi goreng', 'sku' => 'SKU-QS', 'barcode' => 'BC-QS', 'buy_price' => 5000, 'sell_price' => 10000,
            'stock' => 100, 'image' => 'products/t.jpg', 'description' => 'x', 'tax_rate' => 0,
            'category_id' => $category->id, 'needs_preparation' => true,
        ]);
        $this->product->warehouses()->attach($warehouse->id, ['stock' => 100]);
        Setting::setForOutlet('queue_enabled', '1', $this->outlet);
        Setting::setForOutlet('queue_prefix', 'A', $this->outlet);
    }

    public function test_every_thermal_receipt_shows_the_number_in_both_languages(): void
    {
        $sale = $this->sell();

        foreach (['id' => 'Nomor antrean', 'en' => 'Queue number'] as $locale => $label) {
            foreach ($this->receipts($sale, $locale) as $name => $receipt) {
                $this->assertStringContainsString($label, $receipt, "$name $locale");
                $this->assertStringContainsString('A001', $receipt, "$name $locale");
            }
        }

        app()->setLocale('id');
        $this->assertMatchesRegularExpression('/^ +Nomor antrean: A001$/m', app(ThermalPrintService::class)->generateReceiptText($sale, '58mm'));
    }

    public function test_a_receipt_without_a_number_has_no_queue_line(): void
    {
        $sale = $this->sell(['order_type' => 'delivery']);

        foreach ($this->receipts($sale, 'id') as $name => $receipt) {
            $this->assertStringContainsString($sale->invoice, $receipt, $name);
            $this->assertStringNotContainsString('Nomor antrean', $receipt, $name);
        }
    }

    /** The A4 invoice is also the public invoice; the portal is the customer's other page. */
    public function test_the_a4_invoice_and_the_portal_never_carry_the_number(): void
    {
        $sale = $this->sell();

        $invoice = view('pdf.invoice', ['transaction' => $sale, 'store' => self::STORE, 'barcode' => '', 'locale' => 'id'])->render();

        $this->assertStringContainsString($sale->invoice, $invoice);
        $this->assertStringNotContainsString('A001', $invoice);
        $this->assertStringNotContainsString('Nomor antrean', $invoice);
        $this->get(route('portal.transaction', ['invoice' => $sale->invoice, 'token' => $sale->access_token]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transaction.invoice', $sale->invoice)
                ->missing('transaction.queue_number'));
    }

    public function test_the_kitchen_header_of_an_order_and_its_add_on_carry_the_orders_number(): void
    {
        $original = $this->sell();
        $addOn = $this->sell(['add_on_to' => $original->invoice]);

        // Loaded as the display and the tickets load them: only the listed columns.
        $orders = KitchenOrders::fromItems(KitchenItem::with(KitchenOrders::RELATIONS)->orderBy('id')->get());

        $this->assertSame(
            [[$original->id, 'A001'], [$addOn->id, 'A001']],
            $orders->map(fn (array $order) => [$order['id'], $order['queue_number']])->all(),
        );
    }

    public function test_the_kitchen_header_of_an_unnumbered_sale_has_no_number(): void
    {
        $this->sell(['order_type' => 'delivery']);

        $orders = KitchenOrders::fromItems(KitchenItem::with(KitchenOrders::RELATIONS)->get());

        $this->assertNull($orders->sole()['queue_number']);
    }

    public function test_the_api_resource_carries_the_number(): void
    {
        $this->assertSame('A001', TransactionResource::make($this->sell())->resolve()['queue_number']);
    }

    /** AC-11: the POS knows whether to say that an offline order has no number. */
    public function test_the_open_shift_tells_the_pos_whether_the_outlet_numbers_orders(): void
    {
        $this->actingAs($this->cashier)->get(route('transactions.index'))
            ->assertInertia(fn (Assert $page) => $page->where('activeCashierShift.queue_number_enabled', true));

        Setting::setForOutlet('queue_enabled', '0', $this->outlet);

        $this->actingAs($this->cashier)->get(route('transactions.index'))
            ->assertInertia(fn (Assert $page) => $page->where('activeCashierShift.queue_number_enabled', false));
    }

    /** @return array<string, string> the two PDF receipt views and the thermal browser preview */
    private function receipts(Transaction $sale, string $locale): array
    {
        app()->setLocale($locale);
        $data = ['transaction' => $sale, 'store' => self::STORE, 'barcode' => '', 'locale' => $locale];

        return [
            'receipt_58' => view('pdf.receipt_58', $data)->render(),
            'receipt_80' => view('pdf.receipt_80', $data)->render(),
            'thermal' => app(ThermalPrintService::class)->generateReceiptHtml($sale),
        ];
    }

    /** @param  array<string, mixed>  $payload */
    private function sell(array $payload = []): Transaction
    {
        Cart::create(['cashier_id' => $this->cashier->id, 'product_id' => $this->product->id, 'qty' => 1, 'price' => 10000]);
        $this->actingAs($this->cashier)
            ->post(route('transactions.store'), $payload + ['cash' => 100000, 'order_type' => 'in_store'])
            ->assertSessionHasNoErrors();

        return Transaction::latest('id')->firstOrFail();
    }
}
