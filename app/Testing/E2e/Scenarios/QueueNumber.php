<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\KitchenItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\QueueCounter;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\QueueNumberSettingsService;
use App\Testing\E2e\Scenarios;
use Database\Seeders\E2eSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Arrange scenarios for the queue number (`queue.*`, REQ-012), on --arg=code=<outlet code> (default the E2E outlet).
 */
class QueueNumber
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        $outlet = fn (array $options): Outlet => Outlet::where('code', $options['code'] ?? E2eSeeder::OUTLET_CODE)->firstOrFail();
        $keys = array_keys(QueueNumberSettingsService::DEFAULTS);

        return [
            // Back to "never saved": no setting rows, no counter, no numbered sale. The suite shares one database: other
            // steps expect the queue off, and an old open numbered sale would hold its number and shift the next "A001".
            'queue.reset' => function (array $options) use ($outlet, $keys): array {
                $target = $outlet($options);
                QueueCounter::where('outlet_id', $target->id)->delete();
                self::sales($target)->toBase()->update(['queue_outlet_id' => null, 'queue_day' => null, 'queue_seq' => null, 'queue_number' => null]);

                return ['deleted' => Setting::where('outlet_id', $target->id)->whereIn('key', $keys)->delete()];
            },

            // Saves the settings given as --arg=queue_enabled=1, queue_prefix=A, queue_digits=3, queue_reset_time=HH:MM
            // through the service; --arg=last_seq=<n> also sets today's counter, so the next sale tries n + 1.
            'queue.setting' => function (array $options) use ($outlet, $keys): array {
                $target = $outlet($options);
                $settings = app(QueueNumberSettingsService::class);
                $settings->update($target, Arr::only($options, $keys));

                if (isset($options['last_seq'])) {
                    self::counter($target, (int) $options['last_seq']);
                }

                return $settings->get($target);
            },

            // An open order holding number --arg=seq=<n> (queue on first): a real paid POS sale by the E2E cashier whose
            // item waits in the kitchen. --arg=yesterday=1 makes it yesterday's order, still open, so that today's counter
            // can reach its number again. Leaves the cashier's shift open.
            'queue.hold' => function (array $options) use ($outlet): array {
                $target = $outlet($options);
                $seq = (int) $options['seq'];
                $day = self::counter($target, $seq - 1)->queue_day;
                $held = Scenarios::registry()['kitchen-sale'](['prefix' => 'Antre '.Str::upper(Str::random(5))]);
                $invoice = $held['invoice'];
                $sale = self::sales($target)->where('invoice', $invoice)->firstOrFail();

                if ($sale->queue_seq !== $seq || ! $sale->kitchenItems()->open()->exists()) {
                    throw new RuntimeException("Sale {$invoice} does not hold queue number {$seq}.");
                }

                if (($options['yesterday'] ?? '0') === '1') {
                    $sale->forceFill(['queue_day' => Carbon::parse($day)->subDay()->toDateString()])->save();
                }

                return ['invoice' => $invoice, 'queue_number' => $sale->queue_number, 'title' => $held['flagged'][0]];
            },

            // The outlet's sale count, today's counter (null when none), its numbered sales oldest first and, with
            // --arg=invoice=<invoice>, that sale whether numbered or not.
            'queue.state' => function (array $options) use ($outlet): array {
                $target = $outlet($options);
                $row = fn (Transaction $sale): array => [
                    'invoice' => $sale->invoice,
                    'queue_number' => $sale->queue_number,
                    'queue_seq' => $sale->queue_seq,
                    'parent_invoice' => $sale->parent?->invoice,
                    'payment_status' => $sale->payment_status,
                ];

                return [
                    'count' => self::sales($target)->count(),
                    'last_seq' => QueueCounter::where('outlet_id', $target->id)->first()?->last_seq,
                    'numbered' => self::sales($target)->whereNotNull('queue_number')->with('parent')->orderBy('id')->get()->map($row)->all(),
                    'sale' => isset($options['invoice']) ? $row(self::sales($target)->where('invoice', $options['invoice'])->firstOrFail()) : null,
                ];
            },

            // Sales for the queue figures of the kitchen speed report (#719) at a new outlet of its own, so no other step adds to
            // them. Only the super admin sees it; its code sorts last, so nobody's active outlet moves. --arg=kind=coverage:
            // 3 numbered in-store or takeaway sales, 1 that got no number and 1 delivery. --arg=kind=handover: ready 10 min ago and
            // served 4 min later; ready 20 min ago and served 18 min later; ready 30 min ago and not served. --arg=kind=off: the
            // feature never switched on and no sale.
            'queue.metric-seed' => fn (array $options): array => ['outlet_id' => self::metricOutlet($options['kind'])->id],

            'queue.settings-state' => function (array $options) use ($outlet, $keys): array {
                $target = $outlet($options);
                $audits = AuditLog::where('event', 'outlet.queue_settings_updated')->where('auditable_id', $target->id);

                return [
                    'outlet_id' => $target->id,
                    'values' => app(QueueNumberSettingsService::class)->get($target),
                    'rows' => Setting::where('outlet_id', $target->id)->whereIn('key', $keys)->count(),
                    'audits' => $audits->count(),
                ];
            },
        ];
    }

    private static function metricOutlet(string $kind): Outlet
    {
        $code = 'ZQM-'.Str::upper(Str::random(6));
        $outlet = Outlet::create(['code' => $code, 'name' => "Outlet {$code}", 'is_active' => true]);
        // Inactive, so it stays out of every warehouse picker; the report reads it all the same.
        $warehouse = Warehouse::create([
            'code' => "WH-{$code}", 'name' => "Gudang {$code}", 'type' => 'branch', 'is_active' => false, 'sort_order' => 99,
            'outlet_id' => $outlet->id,
        ]);

        if ($kind === 'off') {
            return $outlet;
        }

        // No audit row, so today's setting holds for the whole period.
        Setting::setForOutlet('queue_enabled', '1', $outlet);
        $product = Product::create([
            'category_id' => Category::firstOrCreate(['name' => 'E2E Kategori'])->id, 'barcode' => "E2E-{$code}",
            'title' => "Soto {$code}", 'buy_price' => 5000, 'sell_price' => 10000, 'stock' => 20, 'tax_type' => 'exclusive',
            'tax_rate' => 0, 'needs_preparation' => true,
        ]);
        $cashier = User::where('email', 'cashier@e2e.test')->firstOrFail();
        // [queue number, order type, kitchen status, minutes ago it was ready, minutes ago it was served]
        $sales = [
            'coverage' => [
                ['A001', 'in_store', 'accepted', null, null], ['A002', 'takeaway', 'accepted', null, null],
                ['A003', 'in_store', 'accepted', null, null], [null, 'in_store', 'accepted', null, null],
                [null, 'delivery', 'accepted', null, null],
            ],
            'handover' => [
                ['A001', 'in_store', 'served', 10, 6], ['A002', 'in_store', 'served', 20, 2],
                ['A003', 'takeaway', 'ready', 30, null],
            ],
        ][$kind];
        $now = now();
        $ago = fn (?int $minutes) => $minutes === null ? null : $now->copy()->subMinutes($minutes);

        foreach ($sales as $n => [$number, $orderType, $status, $ready, $served]) {
            $sale = Transaction::create([
                'cashier_id' => $cashier->id, 'warehouse_id' => $warehouse->id, 'invoice' => "{$code}-{$n}", 'cash' => 10000,
                'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'grand_total' => 10000, 'payment_method' => 'cash',
                'payment_status' => 'paid', 'tax_rate' => 0, 'tax_total' => 0, 'order_type' => $orderType, 'queue_number' => $number,
            ]);
            $sale->forceFill(['queue_outlet_id' => $number === null ? null : $outlet->id])->save();
            $detail = $sale->details()->create([
                'product_id' => $product->id, 'conversion_factor' => 1, 'qty' => 1, 'base_unit_price' => 10000,
                'unit_price' => 10000, 'price' => 10000, 'discount_total' => 0, 'cost_total' => 5000,
            ]);
            KitchenItem::create([
                'transaction_id' => $sale->id, 'transaction_detail_id' => $detail->id, 'product_id' => $product->id,
                'warehouse_id' => $warehouse->id, 'qty' => 1, 'status' => $status,
            ])->forceFill(['accepted_at' => $now, 'ready_at' => $ago($ready), 'served_at' => $ago($served)])->save();
        }

        return $outlet;
    }

    /** @return Builder<Transaction> the sales of the outlet's warehouses */
    private static function sales(Outlet $outlet): Builder
    {
        return Transaction::query()->whereIn('warehouse_id', Warehouse::where('outlet_id', $outlet->id)->select('id'));
    }

    /** The counter as the allocator writes it: the outlet's current business day and the last running number. */
    private static function counter(Outlet $outlet, int $lastSeq): QueueCounter
    {
        $settings = app(QueueNumberSettingsService::class);

        return QueueCounter::updateOrCreate(
            ['outlet_id' => $outlet->id],
            ['queue_day' => $settings->businessDay($settings->get($outlet)), 'last_seq' => $lastSeq],
        );
    }
}
