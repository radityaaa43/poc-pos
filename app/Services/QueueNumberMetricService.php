<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\KitchenItem;
use App\Models\Outlet;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Read-only queue number figures of one outlet for the kitchen speed report (#719, REQ-012 success metrics).
 */
class QueueNumberMetricService
{
    public function __construct(private readonly QueueNumberSettingsService $settings) {}

    /**
     * Null hides the section: queue numbers are off now and the period has no numbered sale (BR-1).
     *
     * @param  array<int, int>  $warehouseIds  the outlet's warehouses
     * @return ?array{coverage: array{numbered: int, eligible: int, percent: ?int}, median_handover: ?float, time_limit: array{left: int, reached: int, percent: ?int, minutes: int}}
     */
    public function build(Outlet $outlet, array $warehouseIds, CarbonInterface $from, CarbonInterface $to): ?array
    {
        $current = $this->settings->get($outlet);
        // Add-ons copy their order's number and count as that order, so only root sales are counted (TC-3).
        $sales = Transaction::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereNull('parent_transaction_id')
            ->whereBetween('created_at', [$from, $to]);
        $roots = (clone $sales)->whereNotNull('queue_number')->pluck('id');

        if (! $current['queue_enabled'] && $roots->isEmpty()) {
            return null;
        }

        $eligible = $this->eligible($sales, $outlet, $current['queue_enabled'], $from, $to);
        $total = (clone $eligible)->count();
        $numbered = $eligible->whereNotNull('queue_number')->count();

        $orders = $this->kitchenOrders($roots);
        $limit = $current['queue_ready_minutes'];
        // Reached "Siap diambil": every live item has a ready time.
        $reached = $orders
            ->map(fn (Collection $items) => $items->where('status', '!=', KitchenItem::STATUS_CANCELLED))
            ->filter(fn (Collection $items) => $items->isNotEmpty() && $items->every(fn (KitchenItem $item) => $item->ready_at !== null));
        // An item never handed over counts as still waiting now.
        $left = $reached->filter(function (Collection $items) use ($limit) {
            $deadline = $items->max(fn (KitchenItem $item) => $item->ready_at->getTimestamp()) + $limit * 60;

            return $items->contains(fn (KitchenItem $item) => ($item->served_at ?? now())->getTimestamp() > $deadline);
        });

        return [
            'coverage' => ['numbered' => $numbered, 'eligible' => $total, 'percent' => $this->percent($numbered, $total)],
            'median_handover' => $this->medianHandover($orders),
            'time_limit' => [
                'left' => $left->count(), 'reached' => $reached->count(),
                'percent' => $this->percent($left->count(), $reached->count()), 'minutes' => $limit,
            ],
        ];
    }

    /**
     * The sales that should have a number: what QueueNumberService::assign() numbers, rebuilt from what a sale stores
     * (TC-1), and paid or pay-later (BR-2).
     *
     * @param  Builder<Transaction>  $sales
     * @return Builder<Transaction>
     */
    private function eligible(Builder $sales, Outlet $outlet, bool $enabledNow, CarbonInterface $from, CarbonInterface $to): Builder
    {
        // Nothing before the outlet's first numbered sale counts: nothing is backfilled.
        $first = Transaction::where('queue_outlet_id', $outlet->id)->whereNotNull('queue_number')->min('created_at');
        $periods = $first === null ? [] : $this->enabledPeriods($outlet, $enabledNow, $from, $to);

        if ($periods === []) {
            return $sales->whereRaw('1 = 0');
        }

        return $sales
            ->where('created_at', '>=', $first)
            ->where(function (Builder $during) use ($periods) {
                foreach ($periods as $period) {
                    $during->orWhereBetween('created_at', $period);
                }
            })
            ->whereIn('order_type', ['in_store', 'takeaway'])
            ->whereHas('details', fn (Builder $lines) => $lines->goesToKitchen())
            // A QR or table bill also says "in_store", but it is not made at checkout and is never numbered.
            ->whereDoesntHave('dineOrder')
            // shortcut: an offline sale is told apart only by a client_uuid without a number, so an online API sale that
            // sent one and found every number held drops out too; store a flag at checkout if that stops being rare.
            ->where(fn (Builder $online) => $online->whereNull('client_uuid')->orWhereNotNull('queue_number'))
            ->where(fn (Builder $owed) => $owed->where('payment_status', 'paid')->orWhere('is_pay_later', true));
    }

    /**
     * When the feature was on, from the settings audit rows: no column records it on a sale (TC-2). Without a row,
     * today's setting held throughout.
     *
     * @return array<int, array{CarbonInterface, CarbonInterface}>
     */
    private function enabledPeriods(Outlet $outlet, bool $enabledNow, CarbonInterface $from, CarbonInterface $to): array
    {
        $changes = AuditLog::where('event', 'outlet.queue_settings_updated')
            ->where('auditable_type', $outlet->getMorphClass())
            ->where('auditable_id', $outlet->id)
            ->orderBy('created_at')->orderBy('id')
            ->get(['before', 'after', 'created_at'])
            ->filter(fn (AuditLog $change) => isset($change->after['queue_enabled']));
        $first = $changes->first();
        $start = ($first ? $first->before['queue_enabled'] : $enabledNow) ? $from : null;
        $periods = [];

        foreach ($changes as $change) {
            if ($change->after['queue_enabled']) {
                $start ??= $change->created_at;
            } elseif ($start) {
                $periods[] = [$start, $change->created_at];
                $start = null;
            }
        }

        return $start ? [...$periods, [$start, $to]] : $periods;
    }

    /**
     * The kitchen items of each numbered order, its add-ons' items included.
     *
     * @param  Collection<int, int>  $roots
     * @return Collection<int|string, Collection<int, KitchenItem>>
     */
    private function kitchenOrders(Collection $roots): Collection
    {
        // Raw integer lists: a long range holds more ids than MySQL takes as placeholders (65,535).
        // shortcut: one period of one outlet's items held in memory; aggregate in SQL if long ranges get slow or run out.
        $addOns = Transaction::query()->whereIntegerInRaw('parent_transaction_id', $roots)->pluck('parent_transaction_id', 'id');

        return KitchenItem::query()->whereIntegerInRaw('transaction_id', $roots->merge($addOns->keys()))
            ->get(['transaction_id', 'transaction_detail_id', 'status', 'ready_at', 'served_at'])
            ->toBase()
            ->groupBy(fn (KitchenItem $item) => $addOns->get($item->transaction_id, $item->transaction_id));
    }

    /**
     * Last handover minus last ready over the orders handed over in full; one with a cancelled, not collected or
     * returned item is left out (BR-3).
     *
     * @param  Collection<int|string, Collection<int, KitchenItem>>  $orders
     */
    private function medianHandover(Collection $orders): ?float
    {
        $returned = SalesReturnItem::query()
            ->whereIntegerInRaw('transaction_detail_id', $orders->flatten(1)->pluck('transaction_detail_id'))
            ->whereHas('salesReturn', fn (Builder $return) => $return->where('status', 'completed'))
            ->pluck('transaction_detail_id')
            ->flip();
        $minutes = $orders
            ->filter(fn (Collection $items) => $items->every(fn (KitchenItem $item) => $item->status === KitchenItem::STATUS_SERVED
                && ! $returned->has($item->transaction_detail_id)))
            ->map(function (Collection $items) {
                $ready = $items->max(fn (KitchenItem $item) => $item->ready_at?->getTimestamp());
                $served = $items->max(fn (KitchenItem $item) => $item->served_at?->getTimestamp());

                return $ready === null || $served === null ? null : ($served - $ready) / 60;
            })
            ->filter(fn ($minutes) => $minutes !== null);

        return KitchenSpeedReportService::median($minutes->values());
    }

    private function percent(int $part, int $whole): ?int
    {
        return $whole === 0 ? null : (int) round(100 * $part / $whole);
    }
}
