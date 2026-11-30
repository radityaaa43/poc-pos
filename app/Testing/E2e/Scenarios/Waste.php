<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Profit;
use App\Models\Setting;
use App\Models\StockWaste;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockWasteService;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Waste group (e2e folder 82); its products come from inventory.recipe. */
class Waste
{
    /**
     * @return array<string, \Closure(array<string, string>): mixed>
     */
    public static function registry(): array
    {
        return [
            // For --arg=ids=1,2: each product's [stock in the E2E warehouse, products.stock], in that order.
            'waste.stock' => function (array $options): array {
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();

                return array_map(fn (string $id): array => [
                    (int) ProductWarehouse::where(['product_id' => $id, 'warehouse_id' => $warehouse->id])->value('stock'),
                    (int) Product::whereKey($id)->value('stock'),
                ], explode(',', $options['ids']));
            },

            // Sets the E2E outlet's waste approval limit (--arg=value=0 makes every record wait), returns it.
            'waste.limit' => function (array $options): array {
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();
                $limit = (int) ($options['value'] ?? 0);
                Setting::setForOutlet(StockWasteService::LIMIT_KEY, (string) $limit, $warehouse->outlet);

                return ['limit' => $limit];
            },
            // Reads the E2E outlet's current approval limit (the settings page only shows it inside the edit form).
            'waste.limit-value' => function (): array {
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();

                return ['limit' => app(StockWasteService::class)->approvalLimit($warehouse->outlet)];
            },
            // The last outlet waste-limit audit row (AC-12): its before/after limit, or a null event when none exists.
            'waste.limit-audit' => function (): array {
                $log = AuditLog::where('event', 'outlet.waste_limit_updated')->latest('id')->first();

                return [
                    'event' => $log?->event,
                    'before' => $log?->before['waste_approval_limit'] ?? null,
                    'after' => $log?->after['waste_approval_limit'] ?? null,
                ];
            },
            // Seeds two pending rows and one recorded row (creator = a separate user) for the approval-journey step.
            // --arg=product_id=<id>&qty=10&note_a=..&note_b=..&note_c=..
            'waste.seed' => function (array $options): array {
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();
                $product = Product::whereKey((int) $options['product_id'])->firstOrFail();
                $qty = (int) ($options['qty'] ?? 10);
                $creator = User::factory()->create(['name' => 'Pencatat E2E']);

                $record = function (string $limit, ?string $note) use ($warehouse, $product, $qty, $creator): array {
                    Setting::setForOutlet(StockWasteService::LIMIT_KEY, $limit, $warehouse->outlet);
                    $waste = app(StockWasteService::class)->record([
                        'warehouse_id' => $warehouse->id, 'reason' => 'damaged', 'note' => $note,
                        'client_key' => (string) Str::uuid(),
                        'lines' => [['product_id' => $product->id, 'qty' => $qty]],
                    ], $creator);

                    return ['id' => $waste->id, 'status' => $waste->status, 'note' => $note];
                };

                return [
                    'pending_a' => $record('0', $options['note_a'] ?? null),
                    'pending_b' => $record('0', $options['note_b'] ?? null),
                    'recorded' => $record('999999999', $options['note_c'] ?? null),
                ];
            },

            // For the waste report (#460): a sale with a fixed profit plus recorded and cancelled waste on
            // one random far day, so the report's date filter sees only this run. The cancelled record was
            // recorded the day before, so its value subtracts in the reported period.
            'waste.seed-report' => function (array $options): array {
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();
                $cashier = User::where('email', 'cashier@e2e.test')->firstOrFail();
                $category = Category::firstOrCreate(['name' => 'E2E Waste Report']);
                $prefix = 'WST'.strtoupper(Str::random(6));
                // A random past day: the report's date filter sees only this run, and the sale does not top the
                // (newest-first) transaction history where other specs take their first row.
                $day = Carbon::create(2023, 1, 1)->addDays(random_int(0, 700));
                $at = $day->toDateString();
                $before = $day->copy()->subDay()->toDateString();

                $beras = Product::create([
                    'category_id' => $category->id, 'barcode' => 'E2E-'.Str::upper(Str::random(10)),
                    'title' => "Beras {$prefix}", 'buy_price' => 200, 'sell_price' => 400, 'stock' => 100,
                    'tax_type' => 'exclusive', 'tax_rate' => 0,
                ]);

                // Revenue 40.000, locked HPP 25.000: profit 15.000, whatever the buy price says later.
                $sale = new Transaction([
                    'cashier_id' => $cashier->id, 'warehouse_id' => $warehouse->id, 'customer_id' => null,
                    'invoice' => "{$prefix}-A1", 'cash' => 40000, 'change' => 0, 'discount' => 0,
                    'shipping_cost' => 0, 'grand_total' => 40000, 'payment_method' => 'cash',
                    'payment_status' => 'paid', 'tax_rate' => 0, 'tax_total' => 0,
                ]);
                $sale->forceFill(['created_at' => "{$at} 10:00:00", 'updated_at' => "{$at} 10:00:00"])->save();
                $sale->details()->create([
                    'product_id' => $beras->id, 'conversion_factor' => 1, 'qty' => 1,
                    'base_unit_price' => 40000, 'unit_price' => 40000, 'price' => 40000,
                    'discount_total' => 0, 'cost_total' => 25000,
                ]);
                Profit::create(['transaction_id' => $sale->id, 'total' => 15000]);

                $record = function (int $value, string $status, string $recordedAt, ?string $cancelledAt, int $qty) use ($warehouse, $beras): void {
                    $waste = StockWaste::create([
                        'warehouse_id' => $warehouse->id, 'status' => $status, 'reason' => 'expired',
                        'total_value' => $value, 'recorded_at' => $recordedAt, 'cancelled_at' => $cancelledAt,
                    ]);
                    $line = $waste->lines()->create(['product_id' => $beras->id, 'qty' => $qty]);
                    $waste->moves()->create([
                        'line_id' => $line->getKey(), 'product_id' => $beras->id, 'qty' => $qty,
                        'unit_cost' => $value / max(1, $qty), 'value' => $value,
                    ]);
                };
                // 10 units worth 2.000 in the period; 2 units worth 400 recorded before it and cancelled here.
                $record(1000, StockWaste::STATUS_RECORDED, "{$at} 11:00:00", null, 5);
                $record(1000, StockWaste::STATUS_RECORDED, "{$at} 12:00:00", null, 5);
                $record(400, StockWaste::STATUS_CANCELLED, "{$before} 09:00:00", "{$at} 13:00:00", 2);

                return ['date' => $at, 'invoice' => $sale->invoice, 'item' => $beras->title];
            },

            // For #553: two recorders on one far day, near the outlet's approval limit, plus a sale so the
            // waste percent has a denominator. Its own random day keeps 05-waste-report's numbers intact.
            'waste.seed-recorders' => function (array $options): array {
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();
                Setting::setForOutlet(StockWasteService::LIMIT_KEY, 100000, $warehouse->outlet);
                $manager = User::where('email', 'manager@e2e.test')->firstOrFail();
                $cashier = User::where('email', 'cashier@e2e.test')->firstOrFail();
                $category = Category::firstOrCreate(['name' => 'E2E Waste Recorders']);
                $prefix = 'WSR'.strtoupper(Str::random(6));
                $day = Carbon::create(2023, 1, 1)->addDays(random_int(0, 700));
                $at = $day->toDateString();

                $beras = Product::create([
                    'category_id' => $category->id, 'barcode' => 'E2E-'.Str::upper(Str::random(10)),
                    'title' => "Beras {$prefix}", 'buy_price' => 1000, 'sell_price' => 2000, 'stock' => 500,
                    'tax_type' => 'exclusive', 'tax_rate' => 0,
                ]);

                // Sales cost 340.000, equal to the waste, so the headline reads 100,0%.
                $sale = new Transaction([
                    'cashier_id' => $cashier->id, 'warehouse_id' => $warehouse->id, 'customer_id' => null,
                    'invoice' => "{$prefix}-A1", 'cash' => 0, 'change' => 0, 'discount' => 0,
                    'shipping_cost' => 0, 'grand_total' => 500000, 'payment_method' => 'cash',
                    'payment_status' => 'paid', 'tax_rate' => 0, 'tax_total' => 0,
                ]);
                $sale->forceFill(['created_at' => "{$at} 10:00:00", 'updated_at' => "{$at} 10:00:00"])->save();
                $sale->details()->create([
                    'product_id' => $beras->id, 'conversion_factor' => 1, 'qty' => 1,
                    'base_unit_price' => 500000, 'unit_price' => 500000, 'price' => 500000,
                    'discount_total' => 0, 'cost_total' => 340000,
                ]);

                $record = function (int $value, User $recorder, string $time) use ($warehouse, $beras): void {
                    $waste = StockWaste::create([
                        'warehouse_id' => $warehouse->id, 'status' => StockWaste::STATUS_RECORDED, 'reason' => 'expired',
                        'total_value' => $value, 'recorded_at' => $time, 'created_by' => $recorder->id,
                    ]);
                    $line = $waste->lines()->create(['product_id' => $beras->id, 'qty' => 1]);
                    $waste->moves()->create([
                        'line_id' => $line->getKey(), 'product_id' => $beras->id, 'qty' => 1,
                        'unit_cost' => $value, 'value' => $value,
                    ]);
                };
                // Near the Rp 100.000 limit (at it or within 10% below): 95.000, 95.000, 100.000.
                $record(95000, $manager, "{$at} 11:00:00");
                $record(95000, $manager, "{$at} 12:00:00");
                $record(50000, $manager, "{$at} 13:00:00");
                $record(100000, $cashier, "{$at} 14:00:00");

                return ['date' => $at, 'manager' => $manager->name, 'cashier' => $cashier->name];
            },
        ];
    }
}
