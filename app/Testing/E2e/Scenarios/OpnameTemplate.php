<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\StockOpname;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Stock opname counting sheet (REQ-016, e2e folder 45); its own outlet, warehouse and user so no other spec sees it. */
class OpnameTemplate
{
    /**
     * @return array<string, \Closure(array<string, string>): mixed>
     */
    public static function registry(): array
    {
        return [
            // --arg=email=<login> [--arg=access=view] [--arg=state=finalized] [--arg=locale=en]: a warehouse holding
            // three products in two categories (the third, "Garam", has a title that looks like a formula) and an empty
            // draft (or finalized) session. Also writes a good and a bad counted sheet to the temp folder; returns
            // the user, the session, the titles and the two file paths.
            'opname-template.draft' => function (array $options): array {
                return DB::transaction(function () use ($options) {
                    $suffix = Str::upper(Str::random(5));
                    $outlet = Outlet::create([
                        'code' => "TPL{$suffix}", 'name' => "Outlet Hitung {$suffix}",
                        'is_active' => true, 'is_sales_enabled' => true,
                    ]);
                    $warehouse = Warehouse::create([
                        'code' => "WH-TPL{$suffix}", 'name' => "Gudang Hitung {$suffix}",
                        'type' => 'branch', 'is_active' => true, 'sort_order' => 1, 'outlet_id' => $outlet->id,
                    ]);

                    $user = User::create([
                        'name' => "Hitung {$suffix}",
                        'email' => $options['email'],
                        'password' => Hash::make(E2eSeeder::PASSWORD),
                        'locale' => $options['locale'] ?? 'id',
                        'completed_tours' => TourController::TOURS, // else a tour overlay blocks clicks
                    ]);
                    $user->markEmailAsVerified();
                    $user->syncRoles([]);
                    $user->syncPermissions(($options['access'] ?? 'create') === 'view'
                        ? ['stock-opnames-access']
                        : ['stock-opnames-access', 'stock-opnames-create']);
                    $user->outlets()->sync([$outlet->id => ['is_default' => true]]);

                    $categoryA = Category::create(['name' => "Bahan A {$suffix}", 'description' => '', 'image' => 'default.png']);
                    $categoryB = Category::create(['name' => "Bahan B {$suffix}", 'description' => '', 'image' => 'default.png']);
                    $product = function (string $title, Category $category, int $stock) use ($warehouse) {
                        $product = Product::create([
                            'category_id' => $category->id,
                            'barcode' => 'E2E-TPL'.Str::upper(Str::random(8)), 'sku' => 'TPL-'.Str::upper(Str::random(6)),
                            'title' => $title, 'description' => 'Produk E2E', 'buy_price' => 5000, 'sell_price' => 10000,
                            'stock' => $stock, 'tax_type' => 'exclusive', 'tax_rate' => 0,
                        ]);
                        $warehouse->products()->attach($product->id, ['stock' => $stock, 'avg_cost' => 1000]);

                        return $product;
                    };
                    $beras = $product("Beras {$suffix}", $categoryA, 10);
                    $garam = $product("=Garam {$suffix}", $categoryA, 5);
                    $susu = $product("Susu {$suffix}", $categoryB, 20);

                    $opname = StockOpname::create([
                        'code' => "SO-TPL{$suffix}", 'warehouse_id' => $warehouse->id,
                        'status' => ($options['state'] ?? 'draft') === 'finalized' ? 'finalized' : 'draft',
                        'created_by' => $user->id,
                    ]);

                    $row = fn (Product $p, $physical) => [$p->id, $p->sku, $p->title, '', '', $physical, null];

                    return [
                        'email' => $user->email,
                        'opname_id' => $opname->id,
                        'code' => $opname->code,
                        'warehouse' => $warehouse->name,
                        'category_b' => $categoryB->name,
                        'beras' => $beras->title,
                        'garam' => $garam->title,
                        'susu' => $susu->title,
                        // Beras 8 of 10 (a difference with no note), Susu 20 of 20, Garam not counted.
                        'good_file' => self::sheet($suffix.'-good', [$row($beras, 8), $row($susu, 20), $row($garam, null)]),
                        // Row 3 names a product that does not exist, row 4 counts "abc".
                        'bad_file' => self::sheet($suffix.'-bad', [$row($beras, 8), [999999999, 'X', 'Hantu', '', '', 3, null], $row($susu, 'abc')]),
                    ];
                });
            },
        ];
    }

    private static function sheet(string $name, array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $heading = ['ID', 'SKU', 'Nama', 'Kategori', 'Satuan', 'Stok fisik', 'Catatan'];
        foreach ([$heading, ...$rows] as $r => $cells) {
            foreach ($cells as $c => $value) {
                if ($value !== null) {
                    $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1).($r + 1), $value, is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }
        }

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR."opname-template-{$name}.xlsx";
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }
}
