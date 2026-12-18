<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseOrderService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly OutletAccessService $outletAccessService
    ) {}

    public function generateDocumentNumber(): string
    {
        $prefix = 'PO-'.now()->format('Ymd').'-';
        $last = PurchaseOrder::where('document_number', 'like', $prefix.'%')
            ->orderByDesc('document_number')
            ->value('document_number');

        $next = $last ? (int) Str::afterLast($last, '-') + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function createOrder(array $data, array $items, int $userId): PurchaseOrder
    {
        $this->rejectRecipeItems($items);

        $warehouseId = $data['warehouse_id'] ?? null;
        if ($warehouseId) {
            $user = User::findOrFail($userId);
            $warehouse = Warehouse::findOrFail($warehouseId);
            abort_unless($this->outletAccessService->canUseWarehouse($user, $warehouse), 403);

            if (! $warehouse->isCentral()) {
                $this->rejectCentralBoughtItems($items);
            }
        }

        return DB::transaction(function () use ($data, $items, $userId) {
            $order = PurchaseOrder::create([
                'supplier_id' => $data['supplier_id'] ?? null,
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'document_number' => $data['document_number'] ?? $this->generateDocumentNumber(),
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            foreach ($items as $index => $item) {
                PurchaseOrderItem::create([
                    'purchase_order_id' => $order->id,
                    'product_id' => $item['product_id'],
                    ...$this->purchaseUnit($item['product_id'], $item['unit_id'] ?? null, $index),
                    'qty_ordered' => $item['qty_ordered'],
                    'qty_received' => 0,
                    'unit_price' => $item['unit_price'],
                ]);
            }

            $this->auditLogService->log(
                event: 'purchase_order.created',
                module: 'purchase',
                auditable: $order,
                description: 'Purchase order '.$order->document_number.' dibuat.',
                after: [
                    'document_number' => $order->document_number,
                    'supplier_id' => $order->supplier_id,
                    'status' => 'draft',
                    'total_items' => count($items),
                ],
                meta: ['purchase_order_id' => $order->id],
            );

            return $order;
        });
    }

    /** A recipe product has no stock of its own (it comes from its components), so a supplier cannot be asked for it. */
    private function rejectRecipeItems(array $items): void
    {
        $recipes = Product::whereIn('id', array_column($items, 'product_id'))
            ->where('is_composite', true)->pluck('title', 'id');

        foreach ($items as $index => $item) {
            if ($recipes->has($item['product_id'])) {
                throw ValidationException::withMessages([
                    "items.$index.product_id" => $recipes[$item['product_id']].' dibuat dari resep; tidak bisa dipesan ke supplier.',
                ]);
            }
        }
    }

    /** Raw materials that central buys cannot be ordered by an outlet (central may order anything). */
    private function rejectCentralBoughtItems(array $items): void
    {
        $centralBought = Product::whereIn('id', array_column($items, 'product_id'))
            ->where('purchased_by', 'central')->pluck('title', 'id');

        foreach ($items as $index => $item) {
            if ($centralBought->has($item['product_id'])) {
                throw ValidationException::withMessages([
                    "items.$index.product_id" => $centralBought[$item['product_id']].' dibeli oleh pusat; outlet tidak bisa memesannya.',
                ]);
            }
        }
    }

    /**
     * The conversion factor always comes from product_units, never from the request.
     * No unit means the stock unit (null unit_id, factor 1).
     */
    public function purchaseUnit(int $productId, ?int $unitId, int $index): array
    {
        if (! $unitId) {
            return ['unit_id' => null, 'conversion_factor' => 1];
        }

        $factor = ProductUnit::where('product_id', $productId)->where('unit_id', $unitId)->value('conversion_factor');
        if ($factor === null) {
            throw ValidationException::withMessages([
                "items.$index.unit_id" => 'Satuan tidak tersedia untuk produk ini.',
            ]);
        }

        return ['unit_id' => $unitId, 'conversion_factor' => $factor];
    }

    /** Returns false, writing nothing, when the PO is no longer a draft on the locked row (#792). */
    public function placeOrder(PurchaseOrder $order): bool
    {
        $placed = DB::transaction(function () use ($order) {
            $locked = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                return false;
            }

            $before = $locked->replicate();

            $locked->update([
                'status' => 'ordered',
                'ordered_at' => now(),
            ]);

            $this->auditLogService->log(
                event: 'purchase_order.ordered',
                module: 'purchase',
                auditable: $locked,
                description: 'Purchase order '.$locked->document_number.' dipesan ke supplier.',
                before: ['status' => $before->status],
                after: ['status' => 'ordered'],
                meta: ['purchase_order_id' => $locked->id],
            );

            return true;
        });

        $order->refresh();

        return $placed;
    }

    /** Returns false, writing nothing, when the PO is no longer cancellable on the locked row (#792). */
    public function cancelOrder(PurchaseOrder $order): bool
    {
        $cancelled = DB::transaction(function () use ($order) {
            $locked = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['draft', 'ordered', 'partial_received'])) {
                return false;
            }

            $before = $locked->replicate();

            $locked->update([
                'status' => 'cancelled',
            ]);

            $this->auditLogService->log(
                event: 'purchase_order.cancelled',
                module: 'purchase',
                auditable: $locked,
                description: 'Purchase order '.$locked->document_number.' dibatalkan.',
                before: ['status' => $before->status],
                after: ['status' => 'cancelled'],
                meta: ['purchase_order_id' => $locked->id],
            );

            return true;
        });

        $order->refresh();

        return $cancelled;
    }
}
