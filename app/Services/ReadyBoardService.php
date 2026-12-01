<?php

namespace App\Services;

use App\Models\KitchenItem;
use App\Models\Outlet;
use App\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * The two columns of an outlet's order-ready screen (REQ-012 AC-14 to AC-22, AC-30), derived from the open kitchen items
 * on every poll: nothing is stored, written or locked. An order is its printed number, which an add-on copies.
 */
class ReadyBoardService
{
    public const PER_COLUMN = 30;

    /** How long a number may stay in Sedang dibuat, counted from its oldest item still accepted or preparing. */
    public const MAKING_HOURS = 2;

    public const EMPTY = ['preparing' => [], 'ready' => [], 'preparing_more' => 0, 'ready_more' => 0];

    /**
     * @param  array{queue_ready_minutes: int}  $queueSettings
     * @return array{preparing: list<string>, ready: list<string>, preparing_more: int, ready_more: int}
     */
    public function forOutlet(Outlet $outlet, array $queueSettings): array
    {
        $makingSince = now()->subHours(self::MAKING_HOURS);
        $readySince = now()->subMinutes($queueSettings['queue_ready_minutes']);
        // Release data has items without an accepted time.
        $entered = fn (KitchenItem $item) => $item->accepted_at ?? $item->created_at;

        // Joined as a subquery of two columns, so the item's own status and warehouse stay unambiguous.
        $numbers = Transaction::query()->whereNotNull('queue_number')->select('id as sale_id', 'queue_number');
        $orders = KitchenItem::open()->inOutlet($outlet->id)
            ->joinSub($numbers, 'sales', 'sales.sale_id', '=', 'kitchen_items.transaction_id')
            ->get(['kitchen_items.status', 'kitchen_items.accepted_at', 'kitchen_items.ready_at', 'kitchen_items.created_at', 'sales.queue_number'])
            ->groupBy('queue_number');

        $preparing = collect();
        $ready = collect();

        foreach ($orders as $number => $items) {
            $number = (string) $number; // a number without a prefix ("100") became an integer key
            $making = $items->where('status', '!=', KitchenItem::STATUS_READY);

            if ($making->isNotEmpty()) {
                if ($making->min($entered)->gte($makingSince)) {
                    $preparing->push(['number' => $number, 'at' => $items->min($entered)->getTimestamp()]);
                }

                continue;
            }

            $lastReady = $items->max(fn (KitchenItem $item) => $item->ready_at ?? $entered($item));

            if ($lastReady->gt($readySince)) {
                $ready->push(['number' => $number, 'at' => $lastReady->getTimestamp()]);
            }
        }

        // Sedang dibuat oldest first, Siap diambil newest first.
        $preparing = $preparing->sortBy([['at', 'asc'], ['number', 'asc']]);
        $ready = $ready->sortBy([['at', 'desc'], ['number', 'asc']]);

        return [
            'preparing' => $this->column($preparing),
            'ready' => $this->column($ready),
            'preparing_more' => max(0, $preparing->count() - self::PER_COLUMN),
            'ready_more' => max(0, $ready->count() - self::PER_COLUMN),
        ];
    }

    /**
     * @param  Collection<int, array{number: string, at: int}>  $orders
     * @return list<string>
     */
    private function column(Collection $orders): array
    {
        return $orders->take(self::PER_COLUMN)->pluck('number')->values()->all();
    }
}
