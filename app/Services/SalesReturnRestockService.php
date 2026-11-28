<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\TransactionDetail;

/** Puts a completed return's ticked lines back: a recipe menu its components, and every line its options' ingredients as sold (REQ-008 AC-14). */
class SalesReturnRestockService
{
    public function __construct(
        private readonly ComponentStockService $componentStock,
        private readonly UnpaidSaleCancellationService $saleStock,
        private readonly StockMutationService $stockMutationService,
    ) {}

    /** Call inside the return's DB::transaction, after the sale is locked and before any other stock row is touched. */
    public function restock(SalesReturn $salesReturn, ?int $warehouseId, ?int $userId): void
    {
        $items = SalesReturnItem::where('sales_return_id', $salesReturn->id)->where('restock_to_inventory', true)->orderBy('id')->get();
        $details = TransactionDetail::with(['product.components', 'modifiers'])->findMany($items->pluck('transaction_detail_id'))->keyBy('id');

        // Details, not items: a TransactionDetail carries both its recipe's components and its options' components.
        $this->saleStock->lockStockRows($details->values(), $warehouseId);

        foreach ($items as $item) {
            $detail = $details->get($item->transaction_detail_id);

            if (! $detail?->product) {
                continue;
            }

            // Stock effect is in base units: selling qty x conversion factor.
            $baseQty = (int) round((int) $item->qty_return * (float) ($detail->conversion_factor ?? 1));

            // A recipe menu gives its components back instead of its own stock; a plain line gives itself.
            foreach ($this->saleStock->restock($detail->product, $warehouseId, $baseQty) as ['product' => $product, 'qty' => $qty]) {
                // A component records its warehouse stock, as its sale did; a plain product its total. Locking reads: a
                // plain one can be older than the row lock (REPEATABLE READ).
                $inWarehouse = $detail->product->is_composite
                    ? ProductWarehouse::where(['product_id' => $product->id, 'warehouse_id' => $warehouseId])->lockForUpdate()->value('stock')
                    : null;
                $stockAfter = (int) ($inWarehouse ?? Product::whereKey($product->id)->lockForUpdate()->value('stock'));

                $this->stockMutationService->recordSalesReturnRestock(
                    product: $product,
                    salesReturn: $salesReturn,
                    stockBefore: $stockAfter - $qty,
                    stockAfter: $stockAfter,
                    reason: $item->return_reason,
                    userId: $userId,
                );
            }

            foreach ($this->componentStock->restockOptions($detail, (int) $item->qty_return, $warehouseId) as $row) {
                $this->stockMutationService->recordSalesReturnRestock(
                    product: $row['product'],
                    salesReturn: $salesReturn,
                    stockBefore: $row['stock_before'],
                    stockAfter: $row['stock_before'] + $row['qty'],
                    reason: $item->return_reason,
                    userId: $userId,
                );
            }
        }
    }
}
