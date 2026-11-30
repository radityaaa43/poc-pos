<?php

namespace App\Services\Modifiers;

use App\Models\Cart;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Support\Modifiers\ModifierCatalog;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Rules for a menu's picked options (REQ-008). Only ids come from the client; the rest is read from the catalog. */
class ModifierSelection
{
    /** @return array{has_groups: bool, unit_total: int, options: list<array<string, mixed>>} options in display order */
    public static function resolve(Product $product, array $optionIds, ?Outlet $outlet, ?int $warehouseId): array
    {
        $groups = ModifierCatalog::forOutlet($outlet, collect([$product->getKey()]))->get($product->id)['groups'] ?? [];

        if ($short = ModifierCatalog::shortGroup($groups)) {
            self::refuse('group_unavailable', $product, ['group' => $short['name']]);
        }

        $ids = collect($optionIds)->map(fn ($id) => (int) $id)->unique();

        // First, so a deleted or switched-off option is named instead of its group looking incomplete.
        $gone = $ids->diff(collect($groups)->flatMap(fn (array $group) => array_column($group['options'], 'id')))->first();

        if ($gone !== null) {
            self::refuse('option_unavailable', $product, [
                'option' => ModifierOption::withTrashed()->whereKey($gone)->value('name') ?? "#{$gone}",
            ]);
        }

        $options = [];

        foreach ($groups as $group) {
            $chosen = collect($group['options'])->whereIn('id', $ids->all());

            if ($chosen->count() < $group['min_select']) {
                self::refuse('group_min', $product, ['group' => $group['name'], 'min' => $group['min_select']]);
            }

            if ($chosen->count() > $group['max_select']) {
                self::refuse('group_max', $product, ['group' => $group['name'], 'max' => $group['max_select']]);
            }

            foreach ($chosen as $option) {
                $options[] = ['group_name' => $group['name']] + $option;
            }
        }

        self::assertStock($product, $options, 1, $warehouseId);

        return [
            'has_groups' => $groups !== [],
            'unit_total' => (int) array_sum(array_column($options, 'price_delta')),
            'options' => $options,
        ];
    }

    /**
     * Each required group's default, for channels with no panel (decision 13): the mobile API and a queued
     * sale from before T3. A default switched off at the outlet, or short of ingredients, counts as absent.
     *
     * @return list<int>
     */
    public static function defaultsFor(Product $product, ?Outlet $outlet, ?int $warehouseId): array
    {
        $groups = ModifierCatalog::forOutlet($outlet, collect([$product->getKey()]))->get($product->id)['groups'] ?? [];
        $stock = self::stockOf(collect($groups)->flatMap(fn (array $group) => $group['options'])->all(), $warehouseId);
        $ids = [];

        foreach ($groups as $group) {
            if (! $group['is_required']) {
                continue;
            }

            $default = collect($group['options'])->first(
                fn (array $option) => $option['is_default'] && self::covers($stock, $option['components'], 1)
            );

            if ($default === null) {
                self::refuse('default_unavailable', $product, ['group' => $group['name']]);
            }

            $ids[] = $default['id'];
        }

        return $ids;
    }

    /** The mobile cart line's required defaults, or nothing for a menu without groups (#418, decision 13). */
    public static function defaultsLine(Product $product, ?Outlet $outlet, ?int $warehouseId): array
    {
        if (! $product->modifierGroups()->exists()) {
            return ['option_ids' => [], 'total' => 0, 'line_key' => ''];
        }

        $optionIds = self::defaultsFor($product, $outlet, $warehouseId);
        $selection = self::resolve($product, $optionIds, $outlet, $warehouseId);

        return ['option_ids' => $optionIds, 'total' => $selection['unit_total'], 'line_key' => self::lineKey($optionIds, null)];
    }

    /**
     * A queued offline line's options, note and merge key (#418). A row written before T3 has no options, so a
     * menu that has since gained groups gets its required defaults.
     *
     * @return array{option_ids: list<int>, note: ?string, line_key: string}
     */
    public static function forOfflineItem(Product $product, array $item, ?Outlet $outlet, ?int $warehouseId): array
    {
        $optionIds = array_map('intval', $item['modifier_option_ids'] ?? []);
        $note = $item['note'] ?? null;

        if ($optionIds === []) {
            $optionIds = self::defaultsFor($product, $outlet, $warehouseId);
        }

        return [
            'option_ids' => $optionIds,
            'note' => $note,
            'line_key' => $item['line_key'] ?? self::lineKey($optionIds, $note),
        ];
    }

    /** The cart merge key (#417): same sorted option ids and note is the same line. Mirrors offlineQueue.js `lineKey`. */
    public static function lineKey(array $optionIds, ?string $note): string
    {
        $ids = collect($optionIds)->map(fn ($id) => (int) $id)->sort()->values()->all();

        return $ids === [] && $note === null
            ? ''
            : sha1(json_encode([$ids, $note], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public static function assertStock(Product $product, array $options, int $qty, ?int $warehouseId): void
    {
        $stock = self::stockOf($options, $warehouseId);

        foreach ($options as $option) {
            if (! self::covers($stock, $option['components'], $qty)) {
                self::refuse('option_sold_out', $product, ['option' => $option['name']]);
            }
        }
    }

    public static function forCheckout(Collection $carts, ?Outlet $outlet, ?int $warehouseId): array
    {
        $selections = [];

        // A line without a selection (mobile API, offline sync, added before its groups) still obeys BR-6.
        $unpicked = $carts->whereNull('modifier_option_ids');

        foreach (ModifierCatalog::forOutlet($outlet, $unpicked->pluck('product_id')) as $id => $menu) {
            if ($short = ModifierCatalog::shortGroup($menu['groups'])) {
                $product = $unpicked->firstWhere('product_id', $id)->getRelationValue('product');
                self::refuse('group_unavailable', $product, ['group' => $short['name']]);
            }
        }

        foreach ($carts->whereNotNull('modifier_option_ids') as $cart) {
            $product = $cart->getRelationValue('product');
            $selection = self::resolve($product, $cart->modifier_option_ids, $outlet, $warehouseId);
            self::assertStock($product, $selection['options'], (int) $cart->qty, $warehouseId);
            $selections[$cart->id] = $selection;
        }

        return $selections;
    }

    public static function snapshot(array $options, Collection $recipes): array
    {
        return array_map(fn (array $option) => [
            'modifier_option_id' => $option['id'],
            'group_name' => $option['group_name'],
            'option_name' => $option['name'],
            'price_delta' => $option['price_delta'],
            'components' => array_map(
                fn (array $line) => ['product_id' => $line['product_id'], 'qty_per_unit' => $line['qty']],
                $recipes[$option['id']]->componentLines()
            ),
        ], $options);
    }

    /** Option names and prices by cart id. A deleted option still previews, so the cart stays readable. */
    public static function preview(Collection $carts): Collection
    {
        $ids = $carts->pluck('modifier_option_ids')->flatten()->filter()->unique();
        $options = $ids->isEmpty() ? collect() : ModifierOption::withTrashed()
            ->whereKey($ids->all())
            ->orderBy('modifier_group_id')->orderBy('sort')
            ->get(['id', 'name', 'price_delta']);

        return $carts->mapWithKeys(fn (Cart $cart) => [$cart->id => $options
            ->whereIn('id', $cart->modifier_option_ids ?? [])
            ->map(fn (ModifierOption $option) => $option->only(['name', 'price_delta']))
            ->values()->all()]);
    }

    /** @param  Collection<int, int>  $productIds  returns the POS catalog by product id: availability, no recipe */
    public static function forPos(Collection $productIds, ?Outlet $outlet, ?int $warehouseId): Collection
    {
        $catalog = ModifierCatalog::forOutlet($outlet, $productIds);
        $options = $catalog->pluck('groups')->flatten(1)->flatMap(fn (array $group) => $group['options']);
        $stock = self::stockOf($options->all(), $warehouseId);

        return $catalog->map(fn (array $menu) => array_map(fn (array $group) => [
            ...$group,
            'options' => array_map(fn (array $option) => [
                ...Arr::except($option, 'components'),
                'available' => self::covers($stock, $option['components'], 1),
            ], $group['options']),
        ], $menu['groups']));
    }

    /** @param  array<int, array<string, mixed>>  $groups  from forPos(); true when a group cannot reach its minimum */
    public static function isSoldOut(array $groups): bool
    {
        return collect($groups)->contains(
            fn (array $group) => collect($group['options'])->where('available', true)->count() < $group['min_select']
        );
    }

    private static function stockOf(array $options, ?int $warehouseId): Collection
    {
        $ids = collect($options)->flatMap(fn (array $option) => array_column($option['components'], 'product_id'))
            ->unique()->values()->all();

        if ($ids === []) {
            return collect();
        }

        return $warehouseId
            ? ProductWarehouse::where('warehouse_id', $warehouseId)->whereIn('product_id', $ids)->pluck('stock', 'product_id')
            : Product::whereKey($ids)->pluck('stock', 'id');
    }

    private static function covers(Collection $stock, array $components, int $qty): bool
    {
        return collect($components)->every(
            fn (array $line) => (int) ($stock[$line['product_id']] ?? 0) >= (int) round($line['qty'] * $qty)
        );
    }

    private static function refuse(string $key, Product $product, array $replace): never
    {
        throw ValidationException::withMessages([
            'modifiers' => __("messages.modifiers.{$key}", ['menu' => $product->title] + $replace),
        ]);
    }
}
