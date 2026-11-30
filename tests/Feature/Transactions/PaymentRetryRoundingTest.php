<?php

namespace Tests\Feature\Transactions;

use App\Models\Outlet;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** REQ-010 AC-08: a failed online sale retried in cash rounds the due and replaces the old tender. */
class PaymentRetryRoundingTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Warehouse $warehouse;

    private Outlet $outlet;

    private Transaction $sale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->cashier = User::where('email', 'cashier@gmail.com')->first();
        $this->cashier->markEmailAsVerified();

        $this->outlet = Outlet::create(['code' => 'MAL', 'name' => 'Outlet Mall', 'is_sales_enabled' => true]);
        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
            'outlet_id' => $this->outlet->id,
        ]);
        Setting::setForOutlet('cash_rounding_unit', '500', $this->outlet);

        $shift = app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 0, null, $this->warehouse->id);

        $this->sale = Transaction::create([
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $shift->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-RETRY-RND',
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 47250,
            'payment_method' => 'qris',
            'payment_status' => 'failed',
            'payment_reference' => 'old-ref',
        ]);
        // The failed attempt's pending tender never held money: the retry replaces it.
        $this->sale->tenders()->create(['method' => 'qris', 'amount' => 47250, 'payment_status' => 'pending']);

        $this->actingAs($this->cashier);
    }

    public function test_failed_qris_retried_in_cash_records_rounding(): void
    {
        $this->post(route('transactions.retry-payment', $this->sale), [
            'payment_method' => 'cash',
            'cash_amount' => 47500,
        ])->assertRedirect(route('transactions.print', $this->sale->invoice))
            ->assertSessionHasNoErrors();

        $this->sale->refresh();

        // 47.250 at unit 500 asks 47.500; the tenders are replaced by the one cash tender.
        $this->assertSame('cash', $this->sale->payment_method);
        $this->assertSame('paid', $this->sale->payment_status);
        $this->assertSame(47250, (int) $this->sale->grand_total);
        $this->assertSame(250, (int) $this->sale->cash_rounding);
        $this->assertSame(47500, (int) $this->sale->cash);
        $this->assertSame(0, (int) $this->sale->change);
        $this->assertSame(1, $this->sale->tenders()->count());
        $this->assertSame(250, (int) $this->sale->tenders()->sole()->rounding);
    }
}
