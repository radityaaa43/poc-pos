<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockMutation;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class V1InventoryApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $warehouseA;

    private Warehouse $warehouseB;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->markEmailAsVerified();

        $this->warehouseA = Warehouse::create([
            'code' => 'WH-A',
            'name' => 'Gudang A',
            'status' => 'active',
        ]);

        $this->warehouseB = Warehouse::create([
            'code' => 'WH-B',
            'name' => 'Gudang B',
            'status' => 'active',
        ]);

        $category = Category::create([
            'name' => 'Kategori Inventory',
            'image' => '',
            'description' => '',
        ]);

        $this->product = Product::create([
            'title' => 'Produk Inventory',
            'barcode' => 'INV-'.uniqid(),
            'sku' => 'SKU-INV-'.uniqid(),
            'image' => '',
            'description' => '',
            'buy_price' => 5000,
            'sell_price' => 10000,
            'stock' => 50,
            'category_id' => $category->id,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
            'min_stock' => 0,
            'max_stock' => 100,
            'is_composite' => false,
        ]);

        $this->product->warehouses()->attach($this->warehouseA->id, ['stock' => 50]);
        $this->product->warehouses()->attach($this->warehouseB->id, ['stock' => 0]);

        Sanctum::actingAs($this->user, ['*']);
    }

    // --- Stock Transfers ---

    public function test_stock_transfer_full_flow_create_send_receive(): void
    {
        $transfer = StockTransfer::create([
            'source_warehouse_id' => $this->warehouseA->id,
            'destination_warehouse_id' => $this->warehouseB->id,
            'document_number' => 'TRF-'.uniqid(),
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);
        $transfer->items()->create([
            'product_id' => $this->product->id,
            'qty' => 10,
        ]);

        $this->postJson('/api/v1/stock-transfers/'.$transfer->id.'/send')
            ->assertOk()
            ->assertJsonPath('data.status', 'in_transit');

        $this->assertDatabaseHas('product_warehouse', [
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouseA->id,
            'stock' => 40,
        ]);

        $this->postJson('/api/v1/stock-transfers/'.$transfer->id.'/receive')
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertDatabaseHas('product_warehouse', [
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouseB->id,
            'stock' => 10,
        ]);

        $this->assertSame(50, (int) $this->product->fresh()->stock);
    }

    public function test_stock_transfer_store_creates_draft(): void
    {
        $response = $this->postJson('/api/v1/stock-transfers', [
            'source_warehouse_id' => $this->warehouseA->id,
            'destination_warehouse_id' => $this->warehouseB->id,
            'items' => [
                ['product_id' => $this->product->id, 'qty' => 5],
            ],
        ])->assertCreated()->assertJsonPath('data.status', 'draft');

        $this->assertDatabaseHas('stock_transfers', [
            'id' => $response->json('data.id'),
            'status' => 'draft',
        ]);
    }

    public function test_stock_transfer_store_rejects_same_warehouse(): void
    {
        $this->postJson('/api/v1/stock-transfers', [
            'source_warehouse_id' => $this->warehouseA->id,
            'destination_warehouse_id' => $this->warehouseA->id,
            'items' => [
                ['product_id' => $this->product->id, 'qty' => 5],
            ],
        ])->assertStatus(422);
    }

    public function test_stock_transfer_index_requires_ability(): void
    {
        Sanctum::actingAs($this->user, ['products-access']);

        $this->getJson('/api/v1/stock-transfers')->assertForbidden();
    }

    // --- Stock Opnames ---

    public function test_stock_opname_flow_create_item_finalize_adjusts_stock(): void
    {
        $opname = $this->postJson('/api/v1/stock-opnames', [
            'warehouse_id' => $this->warehouseA->id,
            'notes' => 'Opname rutin',
        ])->assertCreated()->assertJsonPath('data.status', 'draft');

        $opnameId = $opname->json('data.id');

        $item = $this->postJson('/api/v1/stock-opnames/'.$opnameId.'/items', [
            'product_id' => $this->product->id,
        ])->assertCreated()->json('data.id');

        $this->patchJson('/api/v1/stock-opnames/'.$opnameId.'/items/'.$item, [
            'physical_stock' => 45,
            'adjustment_reason' => 'Barang rusak',
        ])->assertOk()->assertJsonPath('data.difference', -5);

        $this->postJson('/api/v1/stock-opnames/'.$opnameId.'/finalize')
            ->assertOk()
            ->assertJsonPath('data.status', 'finalized');

        $this->assertDatabaseHas('product_warehouse', [
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouseA->id,
            'stock' => 45,
        ]);

        $this->assertSame(45, (int) $this->product->fresh()->stock);

        $this->assertDatabaseHas('stock_mutations', [
            'product_id' => $this->product->id,
            'mutation_type' => 'adjustment',
            'reference_type' => 'stock_opname',
            'reference_id' => $opnameId,
        ]);

        // The API finalize snapshots the unit cost too, so the variance report never revalues this opname (#571 TC-12).
        $meta = AuditLog::where('event', 'stock.opname.finalized')->latest('id')->firstOrFail()->meta;
        $row = collect($meta['items'])->firstWhere('product_id', $this->product->id);
        $this->assertSame((int) $this->product->buy_price, (int) $row['unit_cost']);
    }

    public function test_stock_opname_item_requires_reason_when_difference_exists(): void
    {
        $opname = StockOpname::create([
            'code' => 'OPN-'.uniqid(),
            'warehouse_id' => $this->warehouseA->id,
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);

        $item = $opname->items()->create([
            'product_id' => $this->product->id,
            'system_stock' => 50,
        ]);

        $this->patchJson('/api/v1/stock-opnames/'.$opname->id.'/items/'.$item->id, [
            'physical_stock' => 40,
        ])->assertStatus(422);
    }

    public function test_stock_opname_finalize_requires_dedicated_ability(): void
    {
        Sanctum::actingAs($this->user, ['stock-opnames-access']);

        $opname = StockOpname::create([
            'code' => 'OPN-'.uniqid(),
            'warehouse_id' => $this->warehouseA->id,
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);

        $this->postJson('/api/v1/stock-opnames/'.$opname->id.'/finalize')
            ->assertForbidden();
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function inventoryWriteRoutes(): array
    {
        return [
            'goods receiving' => ['post', '/api/v1/goods-receivings', 'goods-receivings-access', 'goods-receivings-create'],
            'purchase order' => ['post', '/api/v1/purchase-orders', 'purchase-orders-access', 'purchase-orders-create'],
            'stock opname open' => ['post', '/api/v1/stock-opnames', 'stock-opnames-access', 'stock-opnames-create'],
            'stock opname update' => ['patch', '/api/v1/stock-opnames/{opname}', 'stock-opnames-access', 'stock-opnames-create'],
            'stock opname item add' => ['post', '/api/v1/stock-opnames/{opname}/items', 'stock-opnames-access', 'stock-opnames-create'],
            'stock opname item update' => ['patch', '/api/v1/stock-opnames/{opname}/items/{item}', 'stock-opnames-access', 'stock-opnames-create'],
            'stock transfer' => ['post', '/api/v1/stock-transfers', 'stock-transfers-access', 'stock-transfers-create'],
            'supplier return' => ['post', '/api/v1/supplier-returns', 'supplier-returns-access', 'supplier-returns-create'],
        ];
    }

    // TC-1 (#627): each write needs the web route's narrow permission, not only the group's *-access.
    #[DataProvider('inventoryWriteRoutes')]
    public function test_inventory_writes_need_the_web_ability(string $method, string $path, string $access, string $ability): void
    {
        $opname = StockOpname::create([
            'code' => 'OPN-'.uniqid(),
            'warehouse_id' => $this->warehouseA->id,
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);
        $item = $opname->items()->create(['product_id' => $this->product->id, 'system_stock' => 50]);
        $path = str_replace(['{opname}', '{item}'], [$opname->id, $item->id], $path);
        $before = DB::table('stock_opnames')->count();

        Sanctum::actingAs($this->user, [$access]);
        $this->json($method, $path, [])->assertForbidden();
        $this->assertSame($before, DB::table('stock_opnames')->count(), 'a refused write leaves the table unchanged');

        Sanctum::actingAs($this->user, [$access, $ability]);
        $this->assertNotSame(403, $this->json($method, $path, [])->status(), 'the ability opens the route');
    }

    // --- Stock Mutations ---

    public function test_stock_mutations_index_lists_recorded_mutations(): void
    {
        StockMutation::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouseA->id,
            'reference_type' => 'stock_transfer',
            'reference_id' => 1,
            'mutation_type' => 'out',
            'qty' => 10,
            'stock_before' => 50,
            'stock_after' => 40,
            'notes' => 'Transfer keluar',
            'user_id' => $this->user->id,
        ]);

        $this->getJson('/api/v1/stock-mutations')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.mutation_type', 'out');
    }

    // --- Purchase Orders ---

    public function test_purchase_order_flow_store_place_cancel(): void
    {
        $supplier = Supplier::create([
            'name' => 'Supplier Test',
            'phone' => '0812',
            'email' => 'supplier@test.com',
            'address' => 'Jl. Test',
        ]);

        $order = $this->postJson('/api/v1/purchase-orders', [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'items' => [
                ['product_id' => $this->product->id, 'qty_ordered' => 20, 'unit_price' => 5000],
            ],
        ])->assertCreated()->assertJsonPath('data.status', 'draft');

        $orderId = $order->json('data.id');

        $this->postJson('/api/v1/purchase-orders/'.$orderId.'/place')
            ->assertOk()
            ->assertJsonPath('data.status', 'ordered');

        $this->postJson('/api/v1/purchase-orders/'.$orderId.'/place')
            ->assertStatus(422);

        $this->postJson('/api/v1/purchase-orders/'.$orderId.'/cancel')
            ->assertOk();

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $orderId,
            'status' => 'cancelled',
        ]);
    }

    public function test_purchase_order_place_requires_update_ability(): void
    {
        Sanctum::actingAs($this->user, ['purchase-orders-access', 'purchase-orders-create']);

        $order = PurchaseOrder::create([
            'supplier_id' => null,
            'warehouse_id' => $this->warehouseA->id,
            'document_number' => 'PO-'.uniqid(),
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);

        $this->postJson('/api/v1/purchase-orders/'.$order->id.'/place')
            ->assertForbidden();
    }

    // --- Goods Receivings ---

    public function test_goods_receiving_store_increments_stock(): void
    {
        $order = PurchaseOrder::create([
            'supplier_id' => null,
            'warehouse_id' => $this->warehouseA->id,
            'document_number' => 'PO-'.uniqid(),
            'status' => 'ordered',
            'created_by' => $this->user->id,
        ]);
        $poItem = $order->items()->create([
            'product_id' => $this->product->id,
            'qty_ordered' => 20,
            'qty_received' => 0,
            'unit_price' => 5000,
        ]);

        $this->postJson('/api/v1/goods-receivings', [
            'purchase_order_id' => $order->id,
            'items' => [
                ['purchase_order_item_id' => $poItem->id, 'qty_received' => 15],
            ],
        ])->assertCreated()->assertJsonPath('success', true);

        $this->assertDatabaseHas('product_warehouse', [
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouseA->id,
            'stock' => 65,
        ]);

        $this->assertSame(65, (int) $this->product->fresh()->stock);

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order->id,
            'status' => 'partial_received',
        ]);
    }

    public function test_goods_receiving_rejects_qty_over_outstanding(): void
    {
        $order = PurchaseOrder::create([
            'supplier_id' => null,
            'warehouse_id' => $this->warehouseA->id,
            'document_number' => 'PO-'.uniqid(),
            'status' => 'ordered',
            'created_by' => $this->user->id,
        ]);
        $poItem = $order->items()->create([
            'product_id' => $this->product->id,
            'qty_ordered' => 10,
            'qty_received' => 0,
            'unit_price' => 5000,
        ]);

        $this->postJson('/api/v1/goods-receivings', [
            'purchase_order_id' => $order->id,
            'items' => [
                ['purchase_order_item_id' => $poItem->id, 'qty_received' => 11],
            ],
        ])->assertStatus(422)->assertJsonPath('success', false);
    }

    // --- Supplier Returns ---

    public function test_supplier_return_flow_create_complete(): void
    {
        $supplier = Supplier::create([
            'name' => 'Supplier Return',
            'phone' => '0813',
            'email' => 'sr@test.com',
            'address' => 'Jl. SR',
        ]);

        $return = $this->postJson('/api/v1/supplier-returns', [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'items' => [
                ['product_id' => $this->product->id, 'qty_returned' => 5, 'unit_price' => 5000],
            ],
        ])->assertCreated();

        $returnId = $return->json('data.id');

        $this->postJson('/api/v1/supplier-returns/'.$returnId.'/complete')
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->postJson('/api/v1/supplier-returns/'.$returnId.'/cancel')
            ->assertStatus(422);
    }

    public function test_supplier_return_cancel_draft(): void
    {
        $return = SupplierReturn::create([
            'supplier_id' => null,
            'warehouse_id' => $this->warehouseA->id,
            'document_number' => 'SR-'.uniqid(),
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);
        $return->items()->create([
            'product_id' => $this->product->id,
            'qty_returned' => 1,
            'unit_price' => 5000,
        ]);

        $this->postJson('/api/v1/supplier-returns/'.$return->id.'/cancel')
            ->assertOk();

        $this->assertDatabaseHas('supplier_returns', [
            'id' => $return->id,
            'status' => 'cancelled',
        ]);
    }
}
