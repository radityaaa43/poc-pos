<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\TaxService;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Scenarios for the double PPN report (#577).
 *
 * The report sums every affected sale in scope, so the report scenario builds its own products and invoices
 * in two random months of a random past year and the step filters on that period; the read-only scenario stays in 2026 so
 * it never lands in the report step's period.
 */
class DoublePpn
{
    private const OTHER_OUTLET_CODE = 'E2E-DPP-B';

    private const OTHER_WAREHOUSE_CODE = 'WH-DPP-B';

    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        return [
            // Two confirmed double charges in two months of 2025, one needs-checking sale, one exclusive sale,
            // one sale in the second outlet and one fixed-code sale (its first row is the cutoff).
            'doublePpn.report' => function (array $options): array {
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();
                $cashier = User::where('email', 'cashier@e2e.test')->firstOrFail();
                $category = Category::firstOrCreate(['name' => 'E2E Kategori']);
                $prefix = 'DPP'.Str::upper(Str::random(6));

                // A random past year and months: a Playwright retry must not land in the same period and double the exact totals.
                $year = random_int(2018, 2024);
                $monthA = random_int(1, 6);
                $monthB = random_int(7, 12);

                $inclusiveA = self::product($category, "PPN A {$prefix}", 111000, $warehouse);
                $inclusiveB = self::product($category, "PPN B {$prefix}", 222000, $warehouse);
                $changed = self::product($category, "PPN C {$prefix}", 111000, $warehouse);
                $exclusive = self::product($category, "PPN D {$prefix}", 100000, $warehouse, 'exclusive');
                $fixedProduct = self::product($category, "PPN E {$prefix}", 166500, $warehouse);

                $a = self::sale("{$prefix}-A", sprintf('%d-%02d-10 10:00:00', $year, $monthA), $warehouse, $cashier, $inclusiveA, 111000);
                // One sale with a customer, so the step proves the customer column both ways.
                $customer = Customer::create([
                    'name' => "Pelanggan DPP {$prefix}",
                    'no_telp' => 81200000000 + random_int(1, 99999999),
                    'address' => 'Jl. E2E PPN',
                ]);
                $a->forceFill(['customer_id' => $customer->id])->saveQuietly();
                $b = self::sale("{$prefix}-B", sprintf('%d-%02d-15 10:00:00', $year, $monthB), $warehouse, $cashier, $inclusiveB, 222000);
                $c = self::sale("{$prefix}-C", sprintf('%d-%02d-20 10:00:00', $year, $monthA), $warehouse, $cashier, $changed, 111000);
                $d = self::sale("{$prefix}-D", sprintf('%d-%02d-25 10:00:00', $year, $monthA), $warehouse, $cashier, $exclusive, 100000);
                $fixed = self::sale("{$prefix}-E", '2025-12-31 12:00:00', $warehouse, $cashier, $fixedProduct, 166500, fixed: true);
                $other = self::sale("{$prefix}-F", sprintf('%d-%02d-05 10:00:00', $year, $monthB), self::otherWarehouse(), $cashier, $inclusiveA, 111000);

                // The product is exclusive today: this sale cannot be reconciled and must not be counted.
                $changed->update(['tax_type' => 'exclusive']);

                return [
                    'prefix' => $prefix,
                    'start' => sprintf('%d-%02d-01', $year, $monthA),
                    'end' => sprintf('%d-%02d-28', $year, $monthB),
                    'month_a' => sprintf('%d-%02d', $year, $monthA),
                    'month_b' => sprintf('%d-%02d', $year, $monthB),
                    'invoice_a' => $a->invoice,
                    'customer_a' => $customer->name,
                    'invoice_b' => $b->invoice,
                    'invoice_changed' => $c->invoice,
                    'invoice_exclusive' => $d->invoice,
                    'invoice_fixed' => $fixed->invoice,
                    'invoice_other' => $other->invoice,
                    'total_overcharge' => 33000,
                ];
            },

            // One sale in the E2E outlet and one in the second outlet, for the read-only and access step.
            'doublePpn.readonly' => function (array $options): array {
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();
                $cashier = User::where('email', 'cashier@e2e.test')->firstOrFail();
                $category = Category::firstOrCreate(['name' => 'E2E Kategori']);
                $prefix = 'DPR'.Str::upper(Str::random(6));

                $product = self::product($category, "PPN R {$prefix}", 111000, $warehouse);
                $sale = self::sale("{$prefix}-A", '2026-06-10 10:00:00', $warehouse, $cashier, $product, 111000);
                $other = self::sale("{$prefix}-B", '2026-06-11 10:00:00', self::otherWarehouse(), $cashier, $product, 111000);

                return [
                    'invoice' => $sale->invoice,
                    'grand_total' => (int) $sale->grand_total,
                    'other_invoice' => $other->invoice,
                ];
            },

            // Reads a sale's grand_total so a step can prove a report visit changed nothing.
            'doublePpn.sale-total' => function (array $options): array {
                $sale = Transaction::where('invoice', $options['invoice'])->firstOrFail();

                return ['grand_total' => (int) $sale->grand_total];
            },
        ];
    }

    /** The second outlet and its warehouse; created once and reused. */
    private static function otherWarehouse(): Warehouse
    {
        $outlet = Outlet::firstOrCreate(
            ['code' => self::OTHER_OUTLET_CODE],
            ['name' => 'Outlet E2E PPN B', 'is_active' => true, 'is_sales_enabled' => true],
        );

        return Warehouse::firstOrCreate(
            ['code' => self::OTHER_WAREHOUSE_CODE],
            ['outlet_id' => $outlet->id, 'name' => 'Gudang E2E PPN B', 'type' => 'branch', 'is_active' => true, 'sort_order' => 3],
        );
    }

    private static function product(Category $category, string $title, int $price, Warehouse $warehouse, string $type = 'inclusive'): Product
    {
        return DB::transaction(function () use ($category, $title, $price, $warehouse, $type) {
            $product = Product::create([
                'category_id' => $category->id,
                'barcode' => 'E2E-'.Str::upper(Str::random(10)),
                'title' => $title,
                'buy_price' => intdiv($price, 2),
                'sell_price' => $price,
                'stock' => 20,
                'tax_type' => $type,
                'tax_rate' => 11.00,
            ]);
            $warehouse->products()->attach($product->id, ['stock' => 20]);

            return $product;
        });
    }

    /**
     * An old-shape sale: tax_total holds the whole PPN (inclusive lines included) and is charged on top of
     * the price. `fixed` writes the #576 shape (tax_included set, the included part left out of grand_total).
     */
    private static function sale(string $invoice, string $at, Warehouse $warehouse, User $cashier, Product $product, int $price, bool $fixed = false): Transaction
    {
        $rate = (float) $product->tax_rate;
        $taxTotal = (int) app(TaxService::class)->calculateLineItem($price, $product->tax_type, $rate)['tax_amount'];

        $transaction = new Transaction([
            'cashier_id' => $cashier->id,
            'warehouse_id' => $warehouse->id,
            'invoice' => $invoice,
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'shipping_cost' => 0,
            'service_charge' => 0,
            'tax_kind' => 'ppn',
            'tax_rate' => $rate,
            'tax_total' => $taxTotal,
            'tax_included' => $fixed ? $taxTotal : 0,
            'grand_total' => $fixed ? $price : $price + $taxTotal,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);
        $transaction->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        $transaction->details()->create([
            'product_id' => $product->id,
            'conversion_factor' => 1,
            'qty' => 1,
            'base_unit_price' => $price,
            'unit_price' => $price,
            'price' => $price,
            'discount_total' => 0,
        ]);

        return $transaction->fresh();
    }
}
