<?php

namespace Tests\Feature\CashierShifts;

use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** REQ-010 AC-12: the recap counts the rounding beside the sale value, and a closed shift keeps its snapshot. */
class CashierShiftRoundingTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private CashierShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['cashier-shifts-access', 'transactions-access'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->cashier = User::factory()->create();
        $this->cashier->markEmailAsVerified();
        $this->cashier->givePermissionTo(['cashier-shifts-access', 'transactions-access']);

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

        $this->shift = app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);

        $this->actingAs($this->cashier);
    }

    private function cashSale(int $grandTotal, int $cash, int $rounding): Transaction
    {
        return Transaction::create([
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $this->shift->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-RND-'.Str::upper(Str::random(6)),
            'cash' => $cash,
            'change' => 0,
            'discount' => 0,
            'grand_total' => $grandTotal,
            'cash_rounding' => $rounding,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);
    }

    public function test_recap_adds_rounding_to_expected_cash(): void
    {
        $this->cashSale(47250, 47500, 250);

        $summary = app(CashierShiftService::class)->calculateSummary($this->shift);

        // The sale value stays 47.250; the +250 the drawer really holds moves expected cash.
        $this->assertSame(47250, $summary['cash_sales_total']);
        $this->assertSame(250, $summary['cash_rounding_total']);
        $this->assertSame(147500, $summary['expected_cash']);
    }

    // §8: rounding follows the same cash filter as cash_sales_total — a sale whose discount still waits for approval
    // counts (its money was taken at the till, #542 BR-5), so its rounding does too.
    public function test_rounding_follows_the_cash_sales_filter(): void
    {
        $approved = $this->cashSale(47250, 47500, 250);
        $waiting = $this->cashSale(10020, 10000, -20);
        $waiting->update(['payment_status' => 'pending_approval']);

        $summary = app(CashierShiftService::class)->calculateSummary($this->shift);

        $this->assertSame(47250 + 10020, $summary['cash_sales_total']);
        $this->assertSame(250 - 20, $summary['cash_rounding_total']);
        $this->assertSame(100000 + 47250 + 10020 + 250 - 20, $summary['expected_cash']);
        $this->assertSame($approved->cashier_shift_id, $waiting->cashier_shift_id);
    }

    public function test_split_cash_tender_rounding_counts(): void
    {
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $this->shift->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-RND-SPLIT',
            'cash' => 25100,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 47250,
            'payment_method' => 'split',
            'payment_status' => 'pending',
        ]);
        $sale->tenders()->create(['method' => 'cash', 'amount' => 25130, 'cash_received' => 25100, 'rounding' => -30, 'payment_status' => 'paid']);
        $sale->tenders()->create(['method' => 'bank_transfer', 'amount' => 22120, 'payment_status' => 'paid']);

        $summary = app(CashierShiftService::class)->calculateSummary($this->shift);

        // The split counts by its paid cash tender (25.130) plus that tender's -30.
        $this->assertSame(25130, $summary['cash_sales_total']);
        $this->assertSame(-30, $summary['cash_rounding_total']);
        $this->assertSame(125100, $summary['expected_cash']);
    }

    public function test_negative_total(): void
    {
        $this->cashSale(47140, 46900, -240);

        $summary = app(CashierShiftService::class)->calculateSummary($this->shift);

        $this->assertSame(-240, $summary['cash_rounding_total']);
        $this->assertSame(146900, $summary['expected_cash']);
    }

    public function test_return_never_refunds_rounding(): void
    {
        $sale = $this->cashSale(47250, 47500, 250);
        SalesReturn::create([
            'code' => 'SR-'.Str::upper(Str::random(6)),
            'transaction_id' => $sale->id,
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $this->shift->id,
            'status' => 'completed',
            'return_type' => 'refund_cash',
            'refund_amount' => 5000,
            'credited_amount' => 0,
            'total_return_amount' => 5000,
            'completed_at' => now(),
        ]);

        $summary = app(CashierShiftService::class)->calculateSummary($this->shift);

        // The refund pays the item value only; the +250 stays in the drawer, so expected cash keeps it.
        $this->assertSame(5000, $summary['cash_refund_total']);
        $this->assertSame(250, $summary['cash_rounding_total']);
        $this->assertSame(142500, $summary['expected_cash']);
    }

    public function test_closed_recap_keeps_stored_rounding(): void
    {
        $this->cashSale(47250, 47500, 250);

        $closed = app(CashierShiftService::class)->closeShift($this->shift, $this->cashier, 147500);

        $this->assertSame(250, (int) $closed->cash_rounding_total);
        $this->assertSame(147500, (int) $closed->expected_cash);

        // A later sale on the closed shift must not move the stored snapshot the page reads.
        $this->cashSale(47000, 47000, 999);

        $this->get(route('cashier-shifts.show', $closed))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/CashierShifts/Show')
                ->where('cashierShift.cash_rounding_total', 250)
                ->where('cashierShift.expected_cash', 147500));
    }
}
