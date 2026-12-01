<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\QueueCounter;
use App\Models\Setting;
use App\Models\Transaction;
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
