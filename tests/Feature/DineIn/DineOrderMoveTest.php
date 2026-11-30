<?php

namespace Tests\Feature\DineIn;

use App\Models\AuditLog;
use App\Models\DineArea;
use App\Models\DineOrder;
use App\Models\DineReservation;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BillSplitService;
use App\Services\DineOrderService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\DineIn\Concerns\MakesDineBills;
use Tests\TestCase;

/** #430 (REQ-009 AC-13, AC-15, AC-21, BR-1..BR-3): move an order and its add-ons to another table. */
class DineOrderMoveTest extends TestCase
{
    use MakesDineBills;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['dine-orders-access', 'dine-orders-process', 'dine-orders-move']);
    }

    private function target(?int $outletId = null, string $name = 'Meja 8', bool $active = true): DiningTable
    {
        $area = null;
        if ($outletId !== null) {
            $outlet = Outlet::create(['code' => 'OUT'.uniqid(), 'name' => 'Outlet', 'is_active' => true, 'is_sales_enabled' => true]);
            $area = DineArea::create(['name' => 'Area', 'outlet_id' => $outlet->id, 'is_active' => true]);
        }

        return DiningTable::create([
            'dine_area_id' => $area?->id,
            'name' => $name,
            'is_active' => $active,
            'capacity' => 4,
            'sort_order' => 0,
        ]);
    }

    private function move(DineOrder $order, DiningTable $target, ?int $from = null, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->cashier)->post(route('dine-orders.move', $order), [
            'table_id' => $target->id,
            'from_table_id' => $from ?? $order->dine_table_id,
        ]);
    }

    private function secondBill(DiningTable $table): DineOrder
    {
        $order = DineOrder::create([
            'dine_table_id' => $table->id,
            'cashier_id' => $this->cashier->id,
            'status' => DineOrder::STATUS_SUBMITTED,
            'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER,
            'subtotal' => 10000,
            'item_count' => 1,
        ]);
        $order->items()->create(['product_id' => $this->flagged->id, 'qty' => 1, 'price' => 10000]);
        app(DineOrderService::class)->accept($order);

        return $order->fresh();
    }

    public function test_move_to_a_free_table_moves_order_bill_card_and_status(): void
    {
        $order = $this->acceptedOrder();
        $bill = $this->bill($order);
        $target = $this->target();

        $this->move($order, $target)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($target->id, $order->fresh()->dine_table_id);
        // The bill follows the order, not a second sale.
        $this->assertSame($bill->id, $order->fresh()->transaction_id);
        $this->assertSame($target->id, $bill->fresh()->dineOrder->dine_table_id);

        $this->get(route('dine-order.status', $order->access_token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/DineOrderStatus')
                ->where('table.name', $target->name)
                ->where('order.dine_table_id', $target->id));
    }

    public function test_move_to_an_occupied_table_keeps_the_bills_separate(): void
    {
        $first = $this->acceptedOrder();
        $target = $this->target();
        $second = $this->secondBill($target);

        $this->move($first, $target)->assertSessionHasNoErrors();

        $this->assertSame($target->id, $first->fresh()->dine_table_id);
        $this->assertSame($target->id, $second->fresh()->dine_table_id);
        // Two orders, two sales: nothing is merged.
        $this->assertNotSame($first->transaction_id, $second->transaction_id);
        $this->assertSame(2, Transaction::whereIn('id', [$first->transaction_id, $second->transaction_id])->count());
    }

    public function test_move_takes_the_root_and_all_its_add_ons(): void
    {
        $root = $this->acceptedOrder();

        $pending = DineOrder::create([
            'dine_table_id' => $this->table->id, 'status' => DineOrder::STATUS_SUBMITTED, 'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 5000, 'item_count' => 1,
            'add_on_to_dine_order_id' => $root->id,
        ]);
        $pending->items()->create(['product_id' => $this->plain->id, 'qty' => 1, 'price' => 5000]);

        $acceptedAddOn = DineOrder::create([
            'dine_table_id' => $this->table->id, 'status' => DineOrder::STATUS_SUBMITTED, 'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 10000, 'item_count' => 1,
            'add_on_to_dine_order_id' => $root->id,
        ]);
        $acceptedAddOn->items()->create(['product_id' => $this->flagged->id, 'qty' => 1, 'price' => 10000]);
        app(DineOrderService::class)->accept($acceptedAddOn);

        $target = $this->target();
        $this->move($root, $target)->assertSessionHasNoErrors();

        foreach ([$root, $pending, $acceptedAddOn] as $member) {
            $this->assertSame($target->id, $member->fresh()->dine_table_id);
        }
    }

    public function test_moving_an_add_on_moves_its_whole_order(): void
    {
        $root = $this->acceptedOrder();

        $addOn = DineOrder::create([
            'dine_table_id' => $this->table->id, 'status' => DineOrder::STATUS_SUBMITTED, 'submitted_at' => now(),
            'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 10000, 'item_count' => 1,
            'add_on_to_dine_order_id' => $root->id,
        ]);
        $addOn->items()->create(['product_id' => $this->flagged->id, 'qty' => 1, 'price' => 10000]);
        app(DineOrderService::class)->accept($addOn);
        $addOn = $addOn->fresh();

        $target = $this->target();
        $this->move($addOn, $target)->assertSessionHasNoErrors();

        $this->assertSame($target->id, $root->fresh()->dine_table_id);
        $this->assertSame($target->id, $addOn->fresh()->dine_table_id);
    }

    public function test_move_is_refused_while_a_guest_payment_waits(): void
    {
        $order = $this->acceptedOrder();
        $this->bill($order)->update(['payment_status' => 'pending', 'payment_attempt' => 1]);

        $target = $this->target();
        $this->move($order, $target)->assertSessionHasErrors('order');

        $this->assertSame($this->table->id, $order->fresh()->dine_table_id);
        $this->assertFalse(AuditLog::where('event', 'dine_order.moved')->exists());
    }

    public function test_move_is_refused_while_the_bill_is_in_an_open_split(): void
    {
        $order = $this->acceptedOrder();
        app(BillSplitService::class)->create($this->table, 2, $this->cashier);

        $target = $this->target();
        $this->move($order, $target)->assertSessionHasErrors('order');
        $this->assertSame($this->table->id, $order->fresh()->dine_table_id);
    }

    public function test_move_writes_who_when_order_from_and_to(): void
    {
        $order = $this->acceptedOrder();
        $target = $this->target();

        $this->move($order, $target)->assertSessionHasNoErrors();

        $audit = AuditLog::where('event', 'dine_order.moved')->sole();
        $this->assertSame($this->cashier->id, $audit->user_id);
        $this->assertSame($order->id, $audit->auditable_id);
        $this->assertSame($this->table->id, $audit->before['table_id']);
        $this->assertSame($target->id, $audit->after['table_id']);
        $this->assertSame($this->table->name, $audit->before['table']);
        $this->assertSame($target->name, $audit->after['table']);
        $this->assertNotNull($audit->created_at);
    }

    public function test_move_needs_the_move_permission_not_a_role(): void
    {
        $order = $this->acceptedOrder();
        $target = $this->target();
        $user = User::factory()->create();
        $user->givePermissionTo('dine-orders-process');

        $this->actingAs($user)->get(route('dine-orders.move-targets', $order))->assertForbidden();
        $this->move($order, $target, null, $user)->assertForbidden();

        $user->givePermissionTo('dine-orders-move');
        $this->actingAs($user)->get(route('dine-orders.move-targets', $order))->assertOk();
    }

    public function test_seeders_grant_the_move_permission(): void
    {
        $this->seed(RoleSeeder::class);
        $this->assertTrue(Permission::where('name', 'dine-orders-move')->exists());
        $this->assertTrue(Role::findByName('cashier')->hasPermissionTo('dine-orders-move'));

        // Idempotent: a second run does not throw.
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->assertTrue(Role::findByName('cashier')->hasPermissionTo('dine-orders-move'));
    }

    public function test_move_refuses_an_inactive_or_foreign_outlet_table(): void
    {
        $order = $this->acceptedOrder();

        $inactive = $this->target(null, 'Meja Mati', false);
        $this->move($order, $inactive)->assertSessionHasErrors('table');

        $foreign = $this->target(99, 'Meja Outlet');
        $this->move($order, $foreign)->assertSessionHasErrors('table');

        // The same table is a no-op, not an error.
        $this->move($order, $this->table)->assertSessionHasNoErrors();
        $this->assertFalse(AuditLog::where('event', 'dine_order.moved')->exists());
    }

    public function test_a_finished_order_cannot_be_moved(): void
    {
        $order = $this->acceptedOrder();
        DineOrder::whereKey($order->id)->update(['status' => DineOrder::STATUS_COMPLETED]);

        $this->move($order, $this->target())->assertSessionHasErrors('order');
    }

    public function test_a_stale_move_is_refused_and_a_double_tap_is_a_noop(): void
    {
        $order = $this->acceptedOrder();
        $first = $this->target(null, 'Meja 8');
        $second = $this->target(null, 'Meja 9');

        $this->move($order, $first)->assertSessionHasNoErrors();

        // A second cashier holding the old table: refused.
        $this->move($order, $second, $this->table->id)->assertSessionHasErrors('order');
        $this->assertSame($first->id, $order->fresh()->dine_table_id);

        // A double tap at the new table: success, and no second audit row.
        $this->move($order, $first)->assertSessionHasNoErrors();
        $this->assertSame(1, AuditLog::where('event', 'dine_order.moved')->count());
    }

    public function test_move_is_scoped_to_the_cashiers_outlets(): void
    {
        $order = $this->acceptedOrder();
        $outlet = Outlet::create(['code' => 'SCOPE', 'name' => 'Scope', 'is_active' => true, 'is_sales_enabled' => true]);
        $area = DineArea::create(['name' => 'Area Scope', 'outlet_id' => $outlet->id, 'is_active' => true]);
        DiningTable::whereKey($this->table->id)->update(['dine_area_id' => $area->id]);

        $outsider = User::factory()->create();
        $outsider->givePermissionTo('dine-orders-move');
        $otherOutlet = Outlet::create(['code' => 'OTHER', 'name' => 'Other', 'is_active' => true, 'is_sales_enabled' => true]);
        $outsider->outlets()->sync([$otherOutlet->id => ['is_default' => true]]);

        $this->actingAs($outsider)->get(route('dine-orders.move-targets', $order->fresh()))->assertNotFound();
    }

    public function test_status_poll_reports_the_new_table(): void
    {
        $order = $this->acceptedOrder();
        $target = $this->target();

        $this->move($order, $target)->assertSessionHasNoErrors();

        $this->getJson(route('dine-order.status-check', $order->access_token))
            ->assertOk()
            ->assertJsonPath('order.dine_table_id', $target->id);
    }

    public function test_move_locks_table_then_orders_then_bills_in_id_order(): void
    {
        $order = $this->acceptedOrder();
        $target = $this->target();

        $seen = [];
        DB::listen(function ($query) use (&$seen) {
            if (DB::transactionLevel() > 1 && preg_match('/^select .* from ["`]?(dine_tables|dine_orders|transactions)["`]?/i', $query->sql, $match)) {
                if (end($seen) !== $match[1]) {
                    $seen[] = $match[1];
                }
            }
        });

        $this->move($order, $target)->assertSessionHasNoErrors();

        $first = array_values(array_unique($seen));
        $this->assertSame('dine_tables', $first[0]);
        $this->assertLessThan(array_search('transactions', $first, true), array_search('dine_orders', $first, true));
    }

    public function test_move_targets_carry_the_reservation_warning_without_a_phone(): void
    {
        $order = $this->acceptedOrder();
        $target = $this->target();
        $outlet = Outlet::create(['code' => 'RESV', 'name' => 'Reservasi', 'is_active' => true, 'is_sales_enabled' => true]);
        DineReservation::create([
            'outlet_id' => $outlet->id,
            'dine_table_id' => $target->id,
            'guest_name' => 'Tamu Reservasi',
            'phone' => '0812 1111 2222',
            'party_size' => 2,
            'reserved_at' => now()->addMinutes(10),
            'status' => 'booked',
        ]);

        $response = $this->actingAs($this->cashier)->getJson(route('dine-orders.move-targets', $order))->assertOk();
        $entry = collect($response->json('tables'))->firstWhere('id', $target->id);

        $this->assertSame('Tamu Reservasi', $entry['reservation']['guest_name']);
        $this->assertArrayHasKey('starts_at', $entry['reservation']);
        $this->assertArrayNotHasKey('phone', $entry['reservation']);
    }

    public function test_legacy_tables_move_inside_their_own_group(): void
    {
        // The fixture table has no area/outlet: it is a legacy table and may move to another legacy one.
        $order = $this->acceptedOrder();
        $legacy = $this->target();

        $this->move($order, $legacy)->assertSessionHasNoErrors();
        $this->assertSame($legacy->id, $order->fresh()->dine_table_id);

        // Moving it into an outlet table is refused, the two groups are not the same.
        $outletTable = $this->target(77, 'Meja Outlet');
        $this->move($order, $outletTable, $legacy->id)->assertSessionHasErrors('table');
    }
}
