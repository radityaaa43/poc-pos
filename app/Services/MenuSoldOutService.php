<?php

namespace App\Services;

use App\Models\MenuSoldOut;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * "Sold out today" (REQ-014): the only reader and writer of `menu_sold_outs`. The checks are plain reads on purpose
 * (BR-6): the mark guards no stock or money, so it adds no lock to the checkout.
 */
class MenuSoldOutService
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    /** @return array<int, bool> the ids of the menus marked at this outlet today */
    public function markedIds(?Outlet $outlet, ?iterable $productIds = null): array
    {
        if (! $outlet) {
            return [];
        }

        return $this->today($outlet)
            ->when($productIds !== null, fn ($query) => $query->whereIn('product_id', collect($productIds)->all()))
            ->pluck('product_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    /**
     * The POS product rows with today's mark on them, read once for the whole list.
     *
     * @param  Collection<array-key, mixed>  $rows  each an array with `id` and `sold_out`
     * @return Collection<array-key, mixed>
     */
    public function flagRows(?Outlet $outlet, Collection $rows): Collection
    {
        $marked = $this->markedIds($outlet, $rows->pluck('id'));

        return $rows->map(function (array $row) use ($marked) {
            $today = isset($marked[$row['id']]);

            return [...$row, 'sold_out' => $row['sold_out'] || $today, 'sold_out_today' => $today];
        });
    }

    /** False when the menu was already marked: only a real change is audited. */
    public function mark(Outlet $outlet, Product $product, User $by): bool
    {
        $date = today()->toDateString();

        $inserted = MenuSoldOut::insertOrIgnore([
            'outlet_id' => $outlet->id,
            'product_id' => $product->id,
            'sold_out_on' => $date,
            'marked_by' => $by->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]) > 0;

        if ($inserted) {
            $this->audit('menu.sold_out_marked', 'Menu ditandai habis hari ini.', $outlet, $product, $date);
        }

        return $inserted;
    }

    public function clear(Outlet $outlet, Product $product): bool
    {
        $deleted = $this->today($outlet)->where('product_id', $product->id)->delete() > 0;

        if ($deleted) {
            $this->audit('menu.sold_out_cleared', 'Menu tersedia lagi.', $outlet, $product, today()->toDateString());
        }

        return $deleted;
    }

    /**
     * @param  Collection<array-key, Product>  $products
     * @param  string  $message  the key under `messages.menu_sold_out`: who is told differs, the check does not
     */
    public function refuseMarked(Collection $products, ?Outlet $outlet, string $field = 'cart', string $message = 'refused'): void
    {
        $marked = $this->markedIds($outlet, $products->pluck('id'));
        $product = $products->first(fn (Product $product) => isset($marked[$product->id]));

        if ($product) {
            throw ValidationException::withMessages([$field => __("messages.menu_sold_out.$message", ['menu' => $product->title])]);
        }
    }

    /** @return Builder<MenuSoldOut> */
    private function today(Outlet $outlet): Builder
    {
        return MenuSoldOut::query()->where('outlet_id', $outlet->id)->where('sold_out_on', today()->toDateString());
    }

    private function audit(string $event, string $description, Outlet $outlet, Product $product, string $date): void
    {
        $this->auditLog->log(
            event: $event,
            module: 'products',
            auditable: $product,
            description: $description,
            after: ['outlet' => $outlet->name, 'sold_out_on' => $date],
            meta: ['outlet_id' => $outlet->id],
        );
    }
}
