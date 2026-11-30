<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\Category;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ModifierGroupService;
use App\Support\Modifiers\ModifierCatalog;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Modifiers
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        return [
            // A required group --arg=name=<text> with Regular (default) and Large, optionally on --arg=product=<id>.
            'modifier-group' => function (array $options): array {
                $group = app(ModifierGroupService::class)->save(null, [
                    'name' => $options['name'],
                    'is_required' => true,
                    'min_select' => 1,
                    'max_select' => 1,
                    'options' => [
                        ['name' => 'Regular', 'price_delta' => 0, 'is_default' => true],
                        ['name' => 'Large', 'price_delta' => 5000, 'is_default' => false],
                    ],
                ]);

                if (isset($options['product'])) {
                    $group->products()->attach($options['product']);
                }

                return ['group_id' => $group->id, 'name' => $group->name];
            },

            // A second outlet; its code sorts after E2E so no other step's default outlet moves.
            'modifier-outlet' => function (): array {
                $suffix = Str::upper(Str::random(5));
                $outlet = Outlet::create(['code' => "ZMOD{$suffix}", 'name' => "Outlet Modifier {$suffix}", 'is_active' => true, 'is_sales_enabled' => true]);

                return ['code' => $outlet->code, 'name' => $outlet->name];
            },

            // --arg=title; --arg=sold_out=1 leaves required Gula nothing to pick; --arg=percent=<n> adds a menu promo.
            'modifier-menu' => function (array $options): array {
                $product = fn (string $title, int $stock, bool $raw = false) => tap(Product::create([
                    'category_id' => Category::where('name', 'E2E Kategori')->value('id'), 'title' => $title,
                    'barcode' => 'E2E-'.Str::upper(Str::random(10)), 'sku' => 'E2E-'.Str::upper(Str::random(10)),
                    'description' => 'Produk E2E', 'buy_price' => 5000, 'sell_price' => 20000, 'stock' => $stock,
                    'tax_type' => 'exclusive', 'tax_rate' => 0, 'is_raw_material' => $raw,
                ]), fn (Product $made) => Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail()
                    ->products()->attach($made->id, ['stock' => $stock]));
                $menu = $product($options['title'], 20);
                // --arg=needs_prep=1 sends the menu to the kitchen when sold (the QR/dine and kitchen steps need it).
                if (($options['needs_prep'] ?? '0') === '1') {
                    $menu->update(['needs_preparation' => true]);
                }
                $milk = $product("Susu {$options['title']}", 10, true);
                $empty = $product("Kosong {$options['title']}", 0, true);
                $using = fn (Product $ingredient, int $qty) => [['product_id' => $ingredient->id, 'qty' => $qty]];
                $sugar = ['name' => 'Less', 'price_delta' => 0, 'is_default' => false]
                    + (isset($options['sold_out']) ? ['components' => $using($empty, 1)] : []);
                $groups = [
                    ['Size', 1, [['name' => 'Regular', 'price_delta' => 0, 'is_default' => true], ['name' => 'Large', 'price_delta' => 5000, 'is_default' => false, 'components' => $using($milk, 2)]]],
                    ['Topping', 0, [['name' => 'Jelly', 'price_delta' => 2000, 'is_default' => false], ['name' => 'Keju', 'price_delta' => 4000, 'is_default' => false], ['name' => 'Boba', 'price_delta' => 3000, 'is_default' => false, 'components' => $using($empty, 1)]]],
                    ['Gula', 1, [['name' => 'Normal', 'price_delta' => 0, 'is_default' => true, 'components' => $using($empty, 1)], $sugar]],
                ];

                foreach ($groups as $sort => [$name, $min, $rows]) {
                    app(ModifierGroupService::class)->save(null, ['name' => $name, 'is_required' => $min > 0, 'min_select' => $min, 'max_select' => 1, 'options' => $rows])
                        ->products()->attach($menu->id, ['sort' => $sort]);
                }

                if (isset($options['percent'])) {
                    PricingRule::create([
                        'name' => "Promo {$menu->title}", 'is_active' => true, 'priority' => 100, 'target_type' => PricingRule::TARGET_PRODUCT,
                        'product_id' => $menu->id, 'customer_scope' => PricingRule::SCOPE_ALL,
                        'discount_type' => PricingRule::TYPE_PERCENTAGE, 'discount_value' => (int) $options['percent'],
                    ]);
                }

                $menu->load('modifierGroups.options');

                return ['product_id' => $menu->id, 'milk_id' => $milk->id, 'options' => $menu->modifierGroups->flatMap(fn ($group) => $group->options)->pluck('id', 'name')->all()];
            },

            // --arg=product=<menu id> --arg=option=<name>: switched off at the E2E outlet, or --arg=rename=<text>.
            'modifier-change' => function (array $options): array {
                $groups = Product::findOrFail($options['product'])->modifierGroups->modelKeys();
                $option = ModifierOption::where('name', $options['option'])->whereIn('modifier_group_id', $groups)->firstOrFail();

                if (isset($options['rename'])) {
                    $option->update(['name' => $options['rename'], 'price_delta' => 9000]);
                } else {
                    $option->disabledOutlets()->attach(Outlet::where('code', 'E2E')->value('id'));
                }

                return ['option_id' => $option->id];
            },

            // REQ-008 success metrics (#609): a fresh outlet with dated modifier menus and back-dated sales, so the
            // usage and line-value numbers are exact and no other step's sale reaches them.
            'modifier-metrics' => function (): array {
                $suffix = Str::upper(Str::random(5));
                // A random past year: the step filters on its February and the line-value windows sit in its
                // March/April, so a retry or the second step cannot land in the same months and double a total.
                $year = random_int(2018, 2024);
                // The E2E outlet, but every sale dated in past months, while every other e2e sale is made "today".
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();
                $categoryId = Category::where('name', 'E2E Kategori')->value('id');
                $menu = fn (string $title) => tap(Product::create([
                    'category_id' => $categoryId, 'title' => $title,
                    'barcode' => 'E2E-'.Str::upper(Str::random(10)), 'sku' => 'E2E-'.Str::upper(Str::random(10)),
                    'description' => 'Produk E2E', 'buy_price' => 5000, 'sell_price' => 20000, 'stock' => 50,
                    'tax_type' => 'exclusive', 'tax_rate' => 0,
                ]), fn (Product $made) => $warehouse->products()->attach($made->id, ['stock' => 50]));
                $usage = $menu("Menu Pakai {$suffix}");
                $value = $menu("Menu Nilai {$suffix}");
                $group = app(ModifierGroupService::class)->save(null, [
                    'name' => "Ukuran {$suffix}", 'is_required' => false, 'min_select' => 0, 'max_select' => 1,
                    'options' => [
                        ['name' => 'Biasa', 'price_delta' => 0, 'is_default' => true],
                        ['name' => 'Extra', 'price_delta' => 5000, 'is_default' => false],
                    ],
                ]);
                $group->products()->attach($usage->id, ['sort' => 0]);
                $group->products()->attach($value->id, ['sort' => 0]);
                // Links stamped: the usage menu had its modifier from 2026-01-01, the value menu from 2026-04-01.
                DB::table('product_modifier_group')->where('product_id', $usage->id)->update(['created_at' => "{$year}-01-01 09:00:00", 'updated_at' => "{$year}-01-01 09:00:00"]);
                DB::table('product_modifier_group')->where('product_id', $value->id)->update(['created_at' => "{$year}-04-01 09:00:00", 'updated_at' => "{$year}-04-01 09:00:00"]);

                $sell = function (string $at, Product $product, int $price, int $modifierTotal, string $status = 'paid') use ($warehouse): Transaction {
                    $sale = new Transaction([
                        'cashier_id' => User::where('email', 'cashier@e2e.test')->value('id'),
                        'warehouse_id' => $warehouse->id,
                        'invoice' => 'MTR-'.Str::upper(Str::random(10)),
                        'cash' => 0, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'service_charge' => 0,
                        'tax_total' => 0, 'grand_total' => $price, 'payment_method' => 'cash', 'payment_status' => $status,
                    ]);
                    $sale->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
                    $sale->details()->create([
                        'product_id' => $product->id, 'conversion_factor' => 1, 'qty' => 1,
                        'base_unit_price' => $price, 'unit_price' => $price, 'price' => $price,
                        'discount_total' => 0, 'modifier_total' => $modifierTotal,
                    ]);

                    return $sale;
                };

                // BR-1 month 2026-02: three counted lines of the usage menu, one with the paid option.
                $sell("{$year}-02-05 10:00:00", $usage, 20000, 0);
                $sell("{$year}-02-06 10:00:00", $usage, 20000, 0);
                $sell("{$year}-02-07 10:00:00", $usage, 25000, 5000);
                // BR-4 extras in the same month: a fully returned line, a failed and an expired sale. None may count.
                $returned = $sell("{$year}-02-08 10:00:00", $usage, 25000, 5000);
                $detail = $returned->details()->sole();
                SalesReturn::create([
                    'code' => 'RET-MTR-'.Str::upper(Str::random(6)), 'transaction_id' => $returned->id,
                    'warehouse_id' => $warehouse->id, 'cashier_id' => $returned->cashier_id,
                    'status' => 'completed', 'return_type' => 'refund_cash', 'total_return_amount' => 25000,
                ])->items()->create([
                    'transaction_detail_id' => $detail->id, 'product_id' => $detail->product_id,
                    'qty_sold' => 1, 'qty_returned_before' => 0, 'qty_return' => 1,
                    'unit_price' => 25000, 'subtotal' => 25000, 'return_reason' => 'E2E',
                ]);
                $sell("{$year}-02-09 10:00:00", $usage, 25000, 5000, 'failed');
                $sell("{$year}-02-10 10:00:00", $usage, 25000, 5000, 'expired');

                // BR-2 on the value menu, set up 2026-04-01: two lines in the 30 days before at 20.000, two in the
                // 30 days after at 25.000, and one day outside each window at 90.000.
                $sell("{$year}-03-05 10:00:00", $value, 20000, 0);
                $sell("{$year}-03-20 10:00:00", $value, 20000, 0);
                $sell("{$year}-04-02 10:00:00", $value, 25000, 5000);
                $sell("{$year}-04-10 10:00:00", $value, 25000, 5000);
                $sell("{$year}-03-01 10:00:00", $value, 90000, 0);
                $sell("{$year}-05-01 10:00:00", $value, 90000, 0);

                return [
                    'usage_menu' => $usage->title,
                    'value_menu' => $value->title,
                    'start' => "{$year}-02-01",
                    'end' => "{$year}-06-30",
                    'month_a' => "{$year}-02",
                    'month_empty' => "{$year}-06",
                ];
            },

            'modifier-stock' => fn (array $options): array => [
                'stock' => (int) ProductWarehouse::where('product_id', $options['product'])
                    ->where('warehouse_id', Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->value('id'))->value('stock'),
            ],

            // The option names the selling channels get for --arg=product=<id> at --arg=outlet=<code>.
            'modifier-catalog' => function (array $options): array {
                $outlet = Outlet::where('code', $options['outlet'])->firstOrFail();
                $groups = ModifierCatalog::forOutlet($outlet, collect([(int) $options['product']]))->get((int) $options['product'])['groups'] ?? [];

                return ['options' => collect($groups)->pluck('options.*.name')->flatten()->all()];
            },
        ];
    }
}
