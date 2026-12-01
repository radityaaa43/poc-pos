<?php

namespace Tests\Feature\Transactions;

use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** REQ-010 AC-09: in a split, rounding applies per cash tender and never moves the tenders' amounts. */
class SplitPaymentRoundingTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Outlet $outlet;

    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate(['name' => 'transactions-access', 'guard_name' => 'web']);

        $this->cashier = User::factory()->create();
        $this->cashier->markEmailAsVerified();
        $this->cashier->givePermissionTo('transactions-access');

        $this->outlet = Outlet::create(['code' => 'MAL', 'name' => 'Outlet Mall', 'is_sales_enabled' => true]);
        $warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Utama',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
            'outlet_id' => $this->outlet->id,
        ]);
        app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 0, null, $warehouse->id);

        Setting::setForOutlet('cash_rounding_unit', '100', $this->outlet);

        $category = Category::create(['name' => 'Test', 'image' => '', 'description' => '']);
        $product = Product::create([
            'category_id' => $category->id,
            'image' => '',
            'barcode' => 'SPLIT-'.Str::random(8),
            'sku' => 'SPLIT-'.Str::random(8),
            'title' => 'Produk Split',
            'description' => '',
            'buy_price' => 5000,
            'sell_price' => 47250,
            'stock' => 10,
            'tax_rate' => 0,
        ]);
        $warehouse->products()->attach($product->id, ['stock' => 10]);
        Cart::create(['cashier_id' => $this->cashier->id, 'product_id' => $product->id, 'qty' => 1, 'price' => 47250]);

        $this->bankAccount = BankAccount::create([
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_name' => 'Toko Test',
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }

    public function test_per_cash_tender(): void
    {
        $this->actingAs($this->cashier)->post(route('transactions.store'), [
            'tenders' => [
                // A blank cash_received defaults to the rounded due (25.100), not the tender amount.
                ['method' => 'cash', 'amount' => 25130],
                ['method' => 'bank_transfer', 'amount' => 22120, 'bank_account_id' => $this->bankAccount->id],
            ],
        ])->assertRedirect();

        $sale = Transaction::with('tenders')->latest('id')->first();
        $cashTender = $sale->tenders->firstWhere('method', 'cash');
        $transfer = $sale->tenders->firstWhere('method', 'bank_transfer');

        // The sale value and the tender amounts never move; only the cash tender carries rounding.
        $this->assertSame(47250, (int) $sale->grand_total);
        $this->assertSame(-30, (int) $sale->cash_rounding);
        $this->assertSame(-30, (int) $cashTender->rounding);
        $this->assertSame(25130, (int) $cashTender->amount);
        $this->assertSame(25100, (int) $cashTender->cash_received);
        $this->assertSame(0, (int) $cashTender->change);
        $this->assertSame(0, (int) $transfer->rounding);
        $this->assertSame(22120, (int) $transfer->amount);
        $this->assertSame(47250, (int) $sale->tenders->sum('amount'));
    }

    public function test_two_cash_tenders_each_rounded(): void
    {
        $this->actingAs($this->cashier)->post(route('transactions.store'), [
            'tenders' => [
                ['method' => 'cash', 'amount' => 25130],
                ['method' => 'cash', 'amount' => 22120],
            ],
        ])->assertRedirect();

        $sale = Transaction::with('tenders')->latest('id')->first();

        // 25.130 -> -30, 22.120 -> -20; the sale keeps the sum of both.
        $this->assertSame([-30, -20], $sale->tenders->pluck('rounding')->map(fn ($value) => (int) $value)->all());
        $this->assertSame([25100, 22100], $sale->tenders->pluck('cash_received')->map(fn ($value) => (int) $value)->all());
        $this->assertSame(-50, (int) $sale->cash_rounding);
        $this->assertSame(47250, (int) $sale->grand_total);
    }
}
