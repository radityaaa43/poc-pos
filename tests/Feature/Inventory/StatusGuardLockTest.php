<?php

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\Payable;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * #792: a status check that gates a stock or money write runs on the row locked inside the write's transaction.
 * Each test lets another request change the status after the request is routed but before it takes its lock
 * (a query inside the transaction level the app opens, on top of the one RefreshDatabase holds).
 */
class StatusGuardLockTest extends TestCase
{
    use RefreshDatabase;

    private const OPNAME_FINAL = 'Sesi stock opname yang sudah final tidak dapat diubah.';

    private User $user;

    private Warehouse $warehouse;

    private Product $product;

    private bool $raced = false;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'stock-opnames-access', 'stock-opnames-create', 'stock-opnames-finalize',
            'purchase-orders-access', 'purchase-orders-update',
            'supplier-returns-access', 'supplier-returns-update',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $this->user = User::factory()->create(['locale' => 'id']);
        $this->user->markEmailAsVerified();
        $this->user->givePermissionTo(Permission::all());

        $this->warehouse = Warehouse::create(['code' => 'WH-A', 'name' => 'Gudang A', 'status' => 'active']);
        $this->product = $this->product('Garam', 10);
    }

    // ---- R1: stock opname finalize (API V1) ---------------------------------------------------------

    public function test_r1_api_finalize_refuses_an_opname_finalized_just_before_its_lock(): void
    {
        $opname = $this->opname();
        $this->countItem($opname, $this->product, 8);
        $this->changeBeforeLock('stock_opnames', ['status' => 'finalized']);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/stock-opnames/'.$opname->id.'/finalize')->assertJsonValidationErrors(['stock_opname']);

        $this->assertTrue($this->raced);
        $this->assertSame(10, (int) DB::table('product_warehouse')->where('product_id', $this->product->id)->value('stock'));
        $this->assertSame(10, $this->product->fresh()->stock);
        $this->assertDatabaseCount('stock_mutations', 0);
    }

    // ---- R2: stock opname note and items (web and API V1) -------------------------------------------

    public function test_r2_web_note_update_refuses_an_opname_finalized_just_before_its_lock(): void
    {
        $opname = $this->opname();
        $this->changeBeforeLock('stock_opnames', ['status' => 'finalized']);

        $this->actingAs($this->user)->patch(route('stock-opnames.update', $opname), ['notes' => 'Catatan baru'])
            ->assertSessionHasErrors(['stock_opname' => self::OPNAME_FINAL]);

        $this->assertTrue($this->raced);
        $this->assertSame('Catatan lama', $opname->fresh()->notes);
    }

    public function test_r2_web_item_add_refuses_an_opname_finalized_just_before_its_lock(): void
    {
        $opname = $this->opname();
        $this->changeBeforeLock('stock_opnames', ['status' => 'finalized']);

        $this->actingAs($this->user)->post(route('stock-opnames.items.store', $opname), ['product_id' => $this->product->id])
            ->assertSessionHasErrors(['stock_opname' => self::OPNAME_FINAL]);

        $this->assertTrue($this->raced);
        $this->assertDatabaseCount('stock_opname_items', 0);
    }

    public function test_r2_web_item_update_refuses_an_opname_finalized_just_before_its_lock(): void
    {
        $opname = $this->opname();
        $item = $this->countItem($opname, $this->product, null);
        $this->changeBeforeLock('stock_opnames', ['status' => 'finalized']);

        $this->actingAs($this->user)->patch(route('stock-opnames.items.update', [$opname, $item]), ['physical_stock' => 7, 'adjustment_reason' => 'Rusak'])
            ->assertSessionHasErrors(['stock_opname' => self::OPNAME_FINAL]);

        $this->assertTrue($this->raced);
        $this->assertNull($item->fresh()->physical_stock);
    }

    public function test_r2_api_note_update_refuses_an_opname_finalized_just_before_its_lock(): void
    {
        $opname = $this->opname();
        $this->changeBeforeLock('stock_opnames', ['status' => 'finalized']);
        Sanctum::actingAs($this->user, ['*']);

        $this->patchJson('/api/v1/stock-opnames/'.$opname->id, ['notes' => 'Catatan baru'])
            ->assertJsonValidationErrors(['stock_opname']);

        $this->assertTrue($this->raced);
        $this->assertSame('Catatan lama', $opname->fresh()->notes);
    }

    public function test_r2_api_item_add_refuses_an_opname_finalized_just_before_its_lock(): void
    {
        $opname = $this->opname();
        $this->changeBeforeLock('stock_opnames', ['status' => 'finalized']);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/stock-opnames/'.$opname->id.'/items', ['product_id' => $this->product->id])
            ->assertJsonValidationErrors(['stock_opname']);

        $this->assertTrue($this->raced);
        $this->assertDatabaseCount('stock_opname_items', 0);
    }

    public function test_r2_api_item_update_refuses_an_opname_finalized_just_before_its_lock(): void
    {
        $opname = $this->opname();
        $item = $this->countItem($opname, $this->product, null);
        $this->changeBeforeLock('stock_opnames', ['status' => 'finalized']);
        Sanctum::actingAs($this->user, ['*']);

        $this->patchJson('/api/v1/stock-opnames/'.$opname->id.'/items/'.$item->id, ['physical_stock' => 7, 'adjustment_reason' => 'Rusak'])
            ->assertJsonValidationErrors(['stock_opname']);

        $this->assertTrue($this->raced);
        $this->assertNull($item->fresh()->physical_stock);
    }

    // ---- R3: purchase order place (web and API V1) --------------------------------------------------

    public function test_r3_web_place_refuses_a_purchase_order_cancelled_just_before_its_lock(): void
    {
        $order = $this->purchaseOrder('draft');
        $this->changeBeforeLock('purchase_orders', ['status' => 'cancelled']);

        $this->actingAs($this->user)->post(route('purchase-orders.place', $order))
            ->assertSessionHas('error', 'Hanya PO dengan status draft yang bisa dipesan.');

        $this->assertTrue($this->raced);
        $this->assertPurchaseOrderUntouched($order, 'cancelled');
        $this->assertNull($order->fresh()->ordered_at);
    }

    public function test_r3_api_place_refuses_a_purchase_order_cancelled_just_before_its_lock(): void
    {
        $order = $this->purchaseOrder('draft');
        $this->changeBeforeLock('purchase_orders', ['status' => 'cancelled']);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/purchase-orders/'.$order->id.'/place')
            ->assertStatus(422)->assertJsonPath('message', 'Hanya PO dengan status draft yang bisa dipesan.');

        $this->assertTrue($this->raced);
        $this->assertPurchaseOrderUntouched($order, 'cancelled');
        $this->assertNull($order->fresh()->ordered_at);
    }

    // ---- R4: purchase order cancel (web and API V1) -------------------------------------------------

    public function test_r4_web_cancel_refuses_a_purchase_order_received_just_before_its_lock(): void
    {
        $order = $this->purchaseOrder('ordered');
        $this->changeBeforeLock('purchase_orders', ['status' => 'completed']);

        $this->actingAs($this->user)->post(route('purchase-orders.cancel', $order))
            ->assertSessionHas('error', 'PO tidak dapat dibatalkan.');

        $this->assertTrue($this->raced);
        $this->assertPurchaseOrderUntouched($order, 'completed');
    }

    public function test_r4_api_cancel_refuses_a_purchase_order_received_just_before_its_lock(): void
    {
        $order = $this->purchaseOrder('ordered');
        $this->changeBeforeLock('purchase_orders', ['status' => 'completed']);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/purchase-orders/'.$order->id.'/cancel')
            ->assertStatus(422)->assertJsonPath('message', 'PO tidak dapat dibatalkan.');

        $this->assertTrue($this->raced);
        $this->assertPurchaseOrderUntouched($order, 'completed');
    }

    // ---- R5: supplier return complete (web and API V1) ----------------------------------------------

    public function test_r5_web_complete_refuses_a_return_completed_just_before_its_lock(): void
    {
        $return = $this->supplierReturn();
        $this->changeBeforeLock('supplier_returns', ['status' => 'completed']);

        $this->actingAs($this->user)->post(route('supplier-returns.complete', $return))
            ->assertSessionHas('error', 'Hanya retur dengan status draft yang bisa diselesaikan.');

        $this->assertTrue($this->raced);
        $this->assertReturnWrittenOnce($return, 'completed');
    }

    public function test_r5_api_complete_refuses_a_return_completed_just_before_its_lock(): void
    {
        $return = $this->supplierReturn();
        $this->changeBeforeLock('supplier_returns', ['status' => 'completed']);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/supplier-returns/'.$return->id.'/complete')
            ->assertStatus(422)->assertJsonPath('message', 'Hanya retur dengan status draft yang bisa diselesaikan.');

        $this->assertTrue($this->raced);
        $this->assertReturnWrittenOnce($return, 'completed');
    }

    // ---- R6: supplier return cancel (web and API V1) ------------------------------------------------

    public function test_r6_web_cancel_refuses_a_return_completed_just_before_its_lock(): void
    {
        $return = $this->supplierReturn();
        $this->changeBeforeLock('supplier_returns', ['status' => 'completed']);

        $this->actingAs($this->user)->post(route('supplier-returns.cancel', $return))
            ->assertSessionHas('error', 'Retur tidak dapat dibatalkan.');

        $this->assertTrue($this->raced);
        $this->assertSame('completed', $return->fresh()->status);
    }

    public function test_r6_api_cancel_refuses_a_return_completed_just_before_its_lock(): void
    {
        $return = $this->supplierReturn();
        $this->changeBeforeLock('supplier_returns', ['status' => 'completed']);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/supplier-returns/'.$return->id.'/cancel')
            ->assertStatus(422)->assertJsonPath('message', 'Retur tidak dapat dibatalkan.');

        $this->assertTrue($this->raced);
        $this->assertSame('completed', $return->fresh()->status);
    }

    // ---- helpers ------------------------------------------------------------------------------------

    /** Sets the columns on the table's rows when the request first reads it inside its own transaction, i.e. at its lock. */
    private function changeBeforeLock(string $table, array $set): void
    {
        DB::beforeExecuting(function (string $sql) use ($table, $set) {
            if (! $this->raced && DB::transactionLevel() > 1 && preg_match('/^select \* from [`"]'.$table.'[`"] where/', $sql)) {
                $this->raced = true;
                DB::table($table)->update($set);
            }
        });
    }

    private function product(string $title, int $stock): Product
    {
        $product = Product::create([
            'category_id' => Category::firstOrCreate(['name' => 'Umum'], ['image' => '', 'description' => ''])->id,
            'image' => 'product.png', 'barcode' => 'BRC-'.uniqid(), 'sku' => 'SKU-'.uniqid(),
            'title' => $title, 'description' => 'uji', 'buy_price' => 1000, 'sell_price' => 2000,
            'stock' => $stock, 'tax_rate' => 0,
        ]);
        $product->warehouses()->attach($this->warehouse->id, ['stock' => $stock]);

        return $product;
    }

    private function opname(): StockOpname
    {
        return StockOpname::create([
            'code' => 'SO-'.uniqid(), 'warehouse_id' => $this->warehouse->id, 'status' => 'draft',
            'notes' => 'Catatan lama', 'created_by' => $this->user->id,
        ]);
    }

    private function countItem(StockOpname $opname, Product $product, ?int $physical): StockOpnameItem
    {
        return $opname->items()->create([
            'product_id' => $product->id, 'system_stock' => 10, 'physical_stock' => $physical,
            'difference' => $physical === null ? null : $physical - 10, 'adjustment_reason' => $physical === null ? null : 'Rusak',
        ]);
    }

    /** A purchase order with a payable, as one that goods were received on would have. */
    private function purchaseOrder(string $status): PurchaseOrder
    {
        $supplier = Supplier::create(['name' => 'Supplier Uji', 'phone' => '0812', 'email' => 'supplier@test.com', 'address' => 'Jl. Uji']);
        $order = PurchaseOrder::create([
            'supplier_id' => $supplier->id, 'warehouse_id' => $this->warehouse->id,
            'document_number' => 'PO-'.uniqid(), 'status' => $status, 'created_by' => $this->user->id,
        ]);
        Payable::create(['supplier_id' => $supplier->id, 'purchase_order_id' => $order->id, 'document_number' => 'AP-'.uniqid(), 'total' => 50000, 'status' => 'unpaid']);

        return $order;
    }

    private function assertPurchaseOrderUntouched(PurchaseOrder $order, string $status): void
    {
        $this->assertSame($status, $order->fresh()->status);
        $this->assertSame(10, $this->product->fresh()->stock);
        $this->assertEquals(50000, Payable::where('purchase_order_id', $order->id)->value('total'));
        $this->assertDatabaseCount('stock_mutations', 0);
    }

    /** A draft return of 4 units on a payable of 50000. */
    private function supplierReturn(): SupplierReturn
    {
        $payable = Payable::create(['document_number' => 'AP-'.uniqid(), 'total' => 50000, 'status' => 'unpaid']);
        $return = SupplierReturn::create([
            'warehouse_id' => $this->warehouse->id, 'payable_id' => $payable->id,
            'document_number' => 'SR-'.uniqid(), 'status' => 'draft', 'created_by' => $this->user->id,
        ]);
        $return->items()->create(['product_id' => $this->product->id, 'qty_returned' => 4, 'unit_price' => 1000, 'reason' => 'Rusak']);

        return $return;
    }

    /** Stock and payable moved by neither request: the other one that completed it is only simulated. */
    private function assertReturnWrittenOnce(SupplierReturn $return, string $status): void
    {
        $this->assertSame($status, $return->fresh()->status);
        $this->assertSame(10, $this->product->fresh()->stock);
        $this->assertSame(10, (int) DB::table('product_warehouse')->where('product_id', $this->product->id)->value('stock'));
        $this->assertEquals(50000, Payable::find($return->payable_id)->total);
        $this->assertDatabaseCount('stock_mutations', 0);
    }
}
