<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\Category;
use App\Models\DineArea;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\MenuSoldOutService;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Arrange scenarios for "Menu habis hari ini" (`soldout.*`, REQ-014). */
class MenuSoldOut
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        return [
            // Two fresh outlets, each with a table and a cashier (open shift) who may mark menus sold out and accept QR
            // orders. `Nasi` and `Teh` are in stock at both; the ingredient of the recipe `Es` only at the second.
            // Outlet A has pay later.
            // --arg=locale=id|en sets the cashiers' language.
            'soldout.setup' => function (array $options): array {
                $suffix = Str::upper(Str::random(5));

                return DB::transaction(function () use ($suffix, $options) {
                    $category = Category::where('name', 'E2E Kategori')->firstOrFail();
                    $product = fn (string $title, array $attributes) => Product::create($attributes + [
                        'category_id' => $category->id,
                        'barcode' => 'E2E-'.Str::upper(Str::random(10)),
                        'title' => "{$title} SO{$suffix}",
                        'buy_price' => 5000, 'sell_price' => 10000, 'stock' => 0, 'tax_type' => 'exclusive', 'tax_rate' => 0,
                    ]);
                    $nasi = $product('Nasi', ['stock' => 20]);
                    $teh = $product('Teh', ['stock' => 20]);
                    $ingredient = $product('Bahan', ['stock' => 10, 'is_raw_material' => true]);
                    $es = $product('Es', ['is_composite' => true]);
                    $es->components()->attach($ingredient->id, ['qty' => 1]);

                    $sites = [];
                    foreach (['a' => 0, 'b' => 10] as $key => $ingredientStock) {
                        $code = "SO{$suffix}".Str::upper($key);
                        $outlet = Outlet::create(['code' => $code, 'name' => "Outlet {$code}", 'is_active' => true, 'is_sales_enabled' => true]);
                        $warehouse = Warehouse::create([
                            'code' => "WH-{$code}", 'name' => "Gudang {$code}", 'type' => 'branch',
                            'is_active' => true, 'sort_order' => 1, 'outlet_id' => $outlet->id,
                        ]);
                        $warehouse->products()->attach([
                            $nasi->id => ['stock' => 10], $teh->id => ['stock' => 10], $ingredient->id => ['stock' => $ingredientStock],
                        ]);
                        $cashier = self::cashier($outlet, $warehouse, ['menu-sold-out-manage', 'dine-orders-access', 'dine-orders-process'], $options['locale'] ?? 'id');
                        $area = DineArea::create(['name' => "Area {$code}", 'outlet_id' => $outlet->id, 'sort_order' => 0, 'is_active' => true]);
                        $table = DiningTable::create(['dine_area_id' => $area->id, 'name' => "M{$code}", 'capacity' => 4, 'is_active' => true]);
                        $sites[$key] = [
                            'outlet_id' => $outlet->id, 'outlet' => $outlet->name, 'email' => $cashier->email, 'cashier' => $cashier->name,
                            'table' => $table->name, 'table_token' => $table->token,
                        ];
                    }

                    Setting::setForOutlet('pay_later_enabled', '1', Outlet::findOrFail($sites['a']['outlet_id']));

                    return $sites + [
                        'nasi_id' => $nasi->id, 'nasi' => $nasi->title,
                        'teh_id' => $teh->id, 'teh' => $teh->title,
                        'es_id' => $es->id, 'es' => $es->title,
                    ];
                });
            },

            // Marks --arg=product_id=<id> sold out at --arg=outlet_id=<id>, --arg=days_ago=<n> (default 0) days back.
            'soldout.mark' => function (array $options): array {
                $outlet = Outlet::findOrFail($options['outlet_id']);
                $product = Product::findOrFail($options['product_id']);
                $by = User::where('email', 'cashier@e2e.test')->firstOrFail();

                Carbon::setTestNow(now()->subDays((int) ($options['days_ago'] ?? 0)));
                try {
                    app(MenuSoldOutService::class)->mark($outlet, $product, $by);
                } finally {
                    Carbon::setTestNow();
                }

                return ['product_id' => $product->id];
            },

            // Clears today's mark of --arg=product_id=<id> at --arg=outlet_id=<id>.
            'soldout.clear' => function (array $options): array {
                $outlet = Outlet::findOrFail($options['outlet_id']);
                app(MenuSoldOutService::class)->clear($outlet, Product::findOrFail($options['product_id']));

                return ['product_id' => (int) $options['product_id']];
            },

            // A cashier of the outlet --arg=outlet_id=<id>, with an open shift, who may NOT mark menus sold out.
            'soldout.cashier-without-permission' => function (array $options): array {
                $outlet = Outlet::findOrFail($options['outlet_id']);
                $warehouse = Warehouse::where('outlet_id', $outlet->id)->firstOrFail();

                return ['email' => self::cashier($outlet, $warehouse, [], 'id')->email];
            },

            // How many sales the outlet --arg=outlet_id=<id> has.
            'soldout.sales' => function (array $options): array {
                $warehouses = Warehouse::where('outlet_id', $options['outlet_id'])->select('id');

                return ['sales' => Transaction::whereIn('warehouse_id', $warehouses)->count()];
            },
        ];
    }

    /** @param list<string> $extra permissions on top of what selling at the POS needs */
    private static function cashier(Outlet $outlet, Warehouse $warehouse, array $extra, string $locale): User
    {
        $name = 'Kasir '.$outlet->code.' '.Str::upper(Str::random(4));
        $user = User::create([
            'name' => $name,
            'email' => 'so-'.Str::lower(Str::random(10)).'@e2e.test',
            'password' => Hash::make(E2eSeeder::PASSWORD),
            'completed_tours' => TourController::TOURS,
        ]);
        $user->markEmailAsVerified();
        $user->forceFill(['locale' => $locale])->save();
        $user->givePermissionTo(['pos-access', 'transactions-access', ...$extra]);
        $user->outlets()->sync([$outlet->id => ['is_default' => true]]);
        app(CashierShiftService::class)->openShift($user, $user, 100000, null, $warehouse->id);

        return $user;
    }
}
