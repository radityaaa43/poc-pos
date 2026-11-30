<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Outlet;
use App\Models\Product;
use App\Services\Modifiers\ModifierSelection;
use Illuminate\Validation\ValidationException;

/**
 * Rebuilds the cart lines of a queued offline sale so the normal checkout can run on them (#400, #418).
 * On any refusal the lines made so far are removed, so a failed sale leaves no cart behind.
 */
class OfflineSaleCartService
{
    public function __construct(private readonly UnitConversionService $unitConversion) {}

    /** @return list<int> the created cart ids, oldest first */
    public function build(array $items, int $cashierId, int $warehouseId, ?Outlet $outlet): array
    {
        $ids = [];

        try {
            // The offline cart arrives newest-first; create it oldest-first so the cart ids the preview and the
            // stored total read (id ascending, last line's tax rate) match what the offline screen showed (#450).
            foreach (array_reverse($items) as $item) {
                $product = Product::find($item['product_id']);

                if (! $product) {
                    throw ValidationException::withMessages(['items' => "Produk #{$item['product_id']} tidak ditemukan."]);
                }

                $line = ModifierSelection::forOfflineItem($product, $item, $outlet, $warehouseId);

                if ($product->is_composite) {
                    $product->load('components');
                    $sellPrice = $product->compositeSellPrice();
                    $unitId = null;
                    $conversionFactor = 1;
                } else {
                    $baseUnitId = $product->baseUnit()?->id;
                    $unitId = (int) ($item['unit_id'] ?? $baseUnitId ?? 1);
                    $pu = $product->units()->where('unit_id', $unitId)->first();
                    $conversionFactor = $pu?->pivot->conversion_factor ?? 1;
                    $sellPrice = $this->unitConversion->getSellPrice($product, $unitId);
                }

                $ids[] = Cart::create([
                    'cashier_id' => $cashierId,
                    'warehouse_id' => $warehouseId,
                    'product_id' => $product->id,
                    'unit_id' => $unitId,
                    'conversion_factor' => $conversionFactor,
                    'qty' => $item['qty'],
                    'price' => $sellPrice * $item['qty'],
                    'note' => $line['note'],
                    'line_key' => $line['line_key'],
                    'modifier_option_ids' => $line['option_ids'] ?: null,
                ])->id;
            }
        } catch (\Throwable $e) {
            Cart::whereIn('id', $ids)->delete();

            throw $e;
        }

        return $ids;
    }
}
