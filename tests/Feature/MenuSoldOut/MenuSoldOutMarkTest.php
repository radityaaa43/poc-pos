<?php

namespace Tests\Feature\MenuSoldOut;

use App\Models\AuditLog;
use App\Models\MenuSoldOut;
use App\Models\Outlet;
use App\Services\MenuSoldOutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\DineIn\Concerns\MakesPosTableOrders;
use Tests\TestCase;

/** REQ-014: marking a menu sold out for today at the outlet of the open shift, and undoing it. */
class MenuSoldOutMarkTest extends TestCase
{
    use MakesPosTableOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPosTable();
    }

    private function mark(): TestResponse
    {
        return $this->actingAs($this->cashier)->from(route('transactions.index'))
            ->post(route('transactions.menu-sold-out.store'), ['product_id' => $this->nasi->id]);
    }

    private function clear(): TestResponse
    {
        return $this->actingAs($this->cashier)->from(route('transactions.index'))
            ->delete(route('transactions.menu-sold-out.destroy', $this->nasi));
    }

    private function marked(?Outlet $outlet = null): array
    {
        return app(MenuSoldOutService::class)->markedIds($outlet ?? $this->outlet);
    }

    public function test_two_marks_leave_one_row_and_one_audit(): void
    {
        $this->mark()->assertRedirect(route('transactions.index'))->assertSessionHasNoErrors();
        $this->mark()->assertRedirect(route('transactions.index'))->assertSessionHasNoErrors();

        $row = MenuSoldOut::sole();
        $this->assertSame(
            [$this->outlet->id, $this->nasi->id, today()->toDateString(), $this->cashier->id],
            [$row->outlet_id, $row->product_id, $row->sold_out_on->toDateString(), $row->marked_by],
        );

        $audit = AuditLog::where('event', 'menu.sold_out_marked')->sole();
        $this->assertSame(
            [$this->cashier->id, 'products', $this->nasi->id, 'Nasi goreng', 'Outlet 1'],
            [$audit->user_id, $audit->module, $audit->auditable_id, $audit->target_label, $audit->after['outlet']],
        );
        $this->assertSame($this->outlet->id, $audit->meta['outlet_id']);
        $this->assertNotNull($audit->created_at);
    }

    public function test_mark_then_clear_both_audited(): void
    {
        $this->mark();
        $this->clear()->assertRedirect(route('transactions.index'))->assertSessionHasNoErrors();
        $this->clear()->assertRedirect(route('transactions.index'))->assertSessionHasNoErrors();

        $this->assertSame(0, MenuSoldOut::count());
        $this->assertSame(
            ['menu.sold_out_marked', 'menu.sold_out_cleared'],
            AuditLog::where('event', 'like', 'menu.%')->orderBy('id')->pluck('event')->all(),
        );
    }

    public function test_the_mark_ends_with_the_date_and_holds_for_its_outlet_only(): void
    {
        $other = Outlet::create(['code' => 'OUT-2', 'name' => 'Outlet 2', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->travelTo(now()->setTime(23, 59));
        $this->mark();

        $this->assertSame([$this->nasi->id => true], $this->marked());
        $this->assertSame([], $this->marked($other));

        $this->travel(2)->minutes();

        $this->assertSame([], $this->marked());
        // The midnight end writes nothing.
        $this->assertSame(1, AuditLog::where('event', 'like', 'menu.%')->count());
        $this->assertSame(1, MenuSoldOut::count());
    }

    public function test_without_the_permission_mark_and_clear_are_refused(): void
    {
        $this->mark();
        $this->cashier->roles->each->revokePermissionTo('menu-sold-out-manage');
        $this->cashier->refresh();

        $this->mark()->assertForbidden();
        $this->clear()->assertForbidden();

        $this->assertSame(1, MenuSoldOut::count());
        $this->assertSame(1, AuditLog::where('event', 'like', 'menu.%')->count());
    }

    public function test_without_an_open_shift_nothing_is_marked(): void
    {
        \DB::table('cashier_shifts')->update(['status' => 'closed', 'closed_at' => now()]);

        $this->mark()->assertRedirect();

        $this->assertSame(0, MenuSoldOut::count());
    }

    public function test_mark_changes_no_stock_or_cost(): void
    {
        $before = [$this->nasi->fresh()->stock, $this->nasi->fresh()->buy_price, $this->nasi->stockIn($this->warehouse->id)];

        $this->mark();
        $this->clear();

        $this->assertSame($before, [$this->nasi->fresh()->stock, $this->nasi->fresh()->buy_price, $this->nasi->fresh()->stockIn($this->warehouse->id)]);
    }

    public function test_renamed_menu_keeps_its_mark(): void
    {
        $this->mark();
        $this->nasi->update(['title' => 'Nasi uduk']);

        $this->assertSame([$this->nasi->id => true], $this->marked());
    }

    public function test_deleted_menu_drops_its_mark(): void
    {
        $this->mark();
        $this->nasi->warehouses()->detach();
        $this->nasi->delete();

        $this->assertSame(0, MenuSoldOut::count());
    }
}
