<?php

namespace Tests\Feature\DineIn;

use App\Models\CashierShift;
use App\Models\DineArea;
use App\Models\DineOrder;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\Transaction;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\LoyaltyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/**
 * REQ-010 AC-03/05/06/07: a QR or dine bill is taxed like a POS sale of the same items, from the sale accept
 * stores; an accepted bill is never recomputed (BR-2).
 */
class DineBillTotalsTest extends TestCase
{
    use MakesDineBills, RefreshDatabase;

    private ?Outlet $outlet = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDineBill();
    }

    /** An outlet behind the order's table (with its bill rules), created once per test. */
    private function outlet(array $settings = []): Outlet
    {
        if (! $this->outlet) {
            $this->outlet = Outlet::create(['code' => 'DINEBILL', 'name' => 'Outlet Dine']);
            $area = DineArea::create(['name' => 'Indoor', 'outlet_id' => $this->outlet->id, 'sort_order' => 0, 'is_active' => true]);
            $this->table->update(['dine_area_id' => $area->id]);
        }

        foreach ($settings as $key => $value) {
            Setting::setForOutlet($key, (string) $value, $this->outlet);
        }

        return $this->outlet;
    }

    private function withProductTax(float $rate): void
    {
        $this->flagged->update(['tax_rate' => $rate]);
        $this->plain->update(['tax_rate' => $rate]);
    }

    /** A submitted order for the given [product, qty, price] lines (default: 2 x Rujak + 1 x Air, 25,000). */
    private function submittedOrder(string $paymentOption = DineOrder::PAY_AT_COUNTER, ?array $lines = null): DineOrder
    {
        $lines ??= [[$this->flagged, 2, 10000], [$this->plain, 1, 5000]];

        if (! CashierShift::open()->where('user_id', $this->cashier->id)->exists()) {
            app(CashierShiftService::class)->openShift($this->cashier, $this->cashier, 100000, null, $this->warehouse->id);
        }

        $order = DineOrder::create([
            'dine_table_id' => $this->table->id, 'cashier_id' => $this->cashier->id, 'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(), 'payment_option' => $paymentOption,
            'subtotal' => array_sum(array_map(fn ($line) => $line[1] * $line[2], $lines)),
            'item_count' => array_sum(array_map(fn ($line) => $line[1], $lines)),
        ]);
        foreach ($lines as [$product, $qty, $price]) {
            $order->items()->create(['product_id' => $product->id, 'qty' => $qty, 'price' => $price]);
        }

        return $order;
    }

    private function stored(Transaction $sale): array
    {
        return [
            'service_charge' => (int) $sale->service_charge,
            'service_charge_rate' => (float) $sale->service_charge_rate,
            'tax_kind' => $sale->tax_kind,
            'tax_rate' => $sale->tax_rate === null ? null : (float) $sale->tax_rate,
            'tax_total' => (int) $sale->tax_total,
            'tax_included' => (int) $sale->tax_included,
            'tax_included_rate' => $sale->tax_included_rate === null ? null : (float) $sale->tax_included_rate,
            'tax_base' => (int) $sale->tax_base,
            'grand_total' => (int) $sale->grand_total,
        ];
    }

    public function test_ppn_dine_bill_equals_the_pos_total_of_the_same_items(): void
    {
        $outlet = $this->outlet();
        $this->withProductTax(11);

        $sale = $this->bill($this->acceptedOrder());

        // The same items through the POS preview (decision 12: a dine bill and a POS sale of the same items are equal).
        $pos = app(LoyaltyService::class)->previewCheckout([
            'items' => [
                ['product_id' => $this->flagged->id, 'line_total' => 20000],
                ['product_id' => $this->plain->id, 'line_total' => 5000],
            ],
            'summary' => ['subtotal_after_promo' => 25000],
        ], null, ['order_type' => 'in_store'], null, $outlet)['summary'];

        $this->assertSame([
            'service_charge' => $pos['service_charge'],
            'service_charge_rate' => (float) $pos['service_charge_rate'],
            'tax_kind' => $pos['tax_kind'],
            'tax_rate' => (float) $pos['tax_rate'],
            'tax_total' => $pos['tax_total'],
            'tax_included' => $pos['tax_included'],
            'tax_included_rate' => $pos['tax_included_rate'] === null ? null : (float) $pos['tax_included_rate'],
            'tax_base' => $pos['tax_base'],
            'grand_total' => $pos['grand_total'],
        ], $this->stored($sale));

        $this->assertSame([
            'service_charge' => 0, 'service_charge_rate' => 0.0, 'tax_kind' => 'ppn', 'tax_rate' => 11.0,
            'tax_total' => 2750, 'tax_included' => 0, 'tax_included_rate' => null, 'tax_base' => 25000, 'grand_total' => 27750,
        ], $this->stored($sale));

        // TC-1: the stored total adds up, so a drifting builder can never store an inconsistent bill.
        $this->assertSame(25000 + $sale->service_charge + ($sale->tax_total - $sale->tax_included), (int) $sale->grand_total);
    }

    public function test_service_charge_and_ppn_on_service(): void
    {
        $this->outlet(['service_charge_rate' => 5]);
        $this->withProductTax(11);

        $this->assertSame([
            'service_charge' => 1250, 'service_charge_rate' => 5.0, 'tax_kind' => 'ppn', 'tax_rate' => 11.0,
            // 2,200 + 550 on the items, plus 11 % of the 1,250 service charge.
            'tax_total' => 2888, 'tax_included' => 0, 'tax_included_rate' => null, 'tax_base' => 26250, 'grand_total' => 29138,
        ], $this->stored($this->bill($this->acceptedOrder())));
    }

    public function test_pb1_dine_bill_skips_product_ppn(): void
    {
        $this->outlet(['service_charge_rate' => 5, 'tax_kind' => 'pb1', 'pb1_rate' => 10]);
        $this->withProductTax(11);

        $this->assertSame([
            'service_charge' => 1250, 'service_charge_rate' => 5.0, 'tax_kind' => 'pb1', 'tax_rate' => 10.0,
            // 10 % of (25,000 + 1,250): the products' PPN is not charged at a PB1 outlet.
            'tax_total' => 2625, 'tax_included' => 0, 'tax_included_rate' => null, 'tax_base' => 26250, 'grand_total' => 28875,
        ], $this->stored($this->bill($this->acceptedOrder())));
    }

    public function test_default_outlet_with_zero_rate_products_is_unchanged(): void
    {
        $this->assertSame([
            'service_charge' => 0, 'service_charge_rate' => 0.0, 'tax_kind' => 'ppn', 'tax_rate' => null,
            'tax_total' => 0, 'tax_included' => 0, 'tax_included_rate' => null, 'tax_base' => 0, 'grand_total' => 25000,
        ], $this->stored($this->bill($this->acceptedOrder())));
    }

    // REQ-010 BR-3 (TC-11): a tax-inclusive price already holds its PPN, on a dine bill as at the POS.
    public function test_tax_inclusive_menu_is_not_charged_twice(): void
    {
        $this->outlet();
        $this->withProductTax(11);
        $this->flagged->update(['tax_type' => 'inclusive']);

        $order = $this->submittedOrder(lines: [[$this->flagged, 1, 111000]]);

        app(DineOrderService::class)->accept($order);

        // 111,000 already includes 11 % PPN: the total stays 111,000 and the 11,000 is reported, not added.
        $this->assertSame([
            'service_charge' => 0, 'service_charge_rate' => 0.0, 'tax_kind' => 'ppn', 'tax_rate' => 11.0,
            'tax_total' => 11000, 'tax_included' => 11000, 'tax_included_rate' => 11.0, 'tax_base' => 100000,
            'grand_total' => 111000,
        ], $this->stored($this->bill($order->fresh())));

        $this->get(route('dine-order.status', $order->access_token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('bill.tax_total', 11000)
                ->where('bill.tax_included', 11000)
                ->where('bill.tax_included_rate', 11)
                ->where('bill.grand_total', 111000)
                ->where('bill.estimated', false));
    }

    public function test_bill_accepted_before_a_settings_change_keeps_its_totals(): void
    {
        $outlet = $this->outlet(['service_charge_rate' => 5]);
        $this->withProductTax(11);
        $order = $this->acceptedOrder();

        Setting::setForOutlet('service_charge_rate', '10', $outlet);
        Setting::setForOutlet('tax_kind', 'pb1', $outlet);

        // BR-2: nothing is recomputed, and the guest's page keeps reading the stored sale.
        $this->assertSame([
            'service_charge' => 1250, 'service_charge_rate' => 5.0, 'tax_kind' => 'ppn', 'tax_rate' => 11.0,
            'tax_total' => 2888, 'tax_included' => 0, 'tax_included_rate' => null, 'tax_base' => 26250, 'grand_total' => 29138,
        ], $this->stored($this->bill($order)));

        $this->get(route('dine-order.status', $order->access_token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('bill.service_charge', 1250)
                ->where('bill.tax_kind', 'ppn')
                ->where('bill.tax_total', 2888)
                ->where('bill.grand_total', 29138)
                ->where('bill.estimated', false));
    }

    public function test_accept_uses_the_settings_in_force_at_accept(): void
    {
        $this->outlet();
        $this->withProductTax(11);
        $order = $this->submittedOrder();

        Setting::setForOutlet('service_charge_rate', '5', $this->outlet);

        app(DineOrderService::class)->accept($order);

        $this->assertSame(1250, (int) $this->bill($order->fresh())->service_charge);
    }

    public function test_table_without_outlet_uses_the_shift_outlet(): void
    {
        $outlet = $this->outlet(['service_charge_rate' => 5]);
        $this->table->update(['dine_area_id' => null]); // a table with no area falls back to the cashier's outlet
        $this->warehouse->update(['outlet_id' => $outlet->id]);

        $this->assertSame(1250, (int) $this->bill($this->acceptedOrder())->service_charge);
    }

    public function test_accept_without_any_outlet_bills_from_the_defaults(): void
    {
        // Neither the table nor the cashier's shift warehouse has an outlet: accept bills from the defaults, not a 500.
        $this->table->update(['dine_area_id' => null]);
        $this->warehouse->update(['outlet_id' => null]);

        $order = $this->acceptedOrder(); // must not 500: computeBill keeps returning an array from the defaults

        $this->assertNotNull($order->transaction_id);
        $bill = $this->bill($order);
        $this->assertSame((int) $order->subtotal + (int) $bill->service_charge + ((int) $bill->tax_total - (int) $bill->tax_included), (int) $bill->grand_total);
    }

    public function test_pay_later_bill_is_taxed_like_pay_at_counter(): void
    {
        $this->outlet(['service_charge_rate' => 5]);
        $this->withProductTax(11);

        $counter = $this->bill($this->acceptedOrder());
        $later = $this->bill($this->acceptedOrder(DineOrder::PAY_LATER));

        $this->assertSame($this->stored($counter), $this->stored($later));
        $this->assertTrue((bool) $later->is_pay_later);
    }

    public function test_bill_lines_give_an_estimate_before_accept_and_stored_figures_after(): void
    {
        $this->outlet(['service_charge_rate' => 5]);
        $this->withProductTax(11);
        $order = $this->submittedOrder();
        $service = app(DineOrderService::class);

        $this->assertSame([
            'subtotal' => 25000, 'service_charge' => 1250, 'tax_kind' => 'ppn', 'tax_rate' => 11.0, 'tax_total' => 2888,
            'tax_included' => 0, 'tax_included_rate' => null, 'grand_total' => 29138, 'estimated' => true,
        ], $service->billLines($order));

        // TC-4: the poll never computes an estimate.
        $this->assertNull($service->billLines($order, estimate: false));

        $service->accept($order);

        $this->assertSame([
            'subtotal' => 25000, 'service_charge' => 1250, 'tax_kind' => 'ppn', 'tax_rate' => 11.0, 'tax_total' => 2888,
            'tax_included' => 0, 'tax_included_rate' => null, 'grand_total' => 29138, 'estimated' => false,
        ], $service->billLines($order->fresh()));
    }

    public function test_old_bill_with_no_tax_shows_no_extra_lines(): void
    {
        $order = $this->acceptedOrder();
        // A bill accepted before REQ-010 released: the columns keep their pre-release values.
        Transaction::whereKey($order->transaction_id)->update([
            'service_charge' => 0, 'service_charge_rate' => 0, 'tax_kind' => null, 'tax_rate' => null,
            'tax_total' => 0, 'tax_included' => 0, 'tax_included_rate' => null, 'tax_base' => 0, 'grand_total' => 25000,
        ]);

        $this->assertSame([
            'subtotal' => 25000, 'service_charge' => 0, 'tax_kind' => null, 'tax_rate' => null, 'tax_total' => 0,
            'tax_included' => 0, 'tax_included_rate' => null, 'grand_total' => 25000, 'estimated' => false,
        ], app(DineOrderService::class)->billLines($order->fresh()));
    }
}
