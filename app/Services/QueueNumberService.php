<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\QueueCounter;
use App\Models\Transaction;
use App\Models\Warehouse;
use App\Support\Checkout\CheckoutContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Gives a counter or takeaway sale its queue number (REQ-012 AC-04 to AC-11).
 */
class QueueNumberService
{
    private const ORDER_TYPES = ['in_store', 'takeaway'];

    // An order still open after this long no longer holds its number (business, #655 Q2).
    private const HOLD_HOURS = 48;

    public function __construct(private readonly QueueNumberSettingsService $settings) {}

    /**
     * Call it last inside the checkout transaction, never for an add-on. The counter row it locks is the last lock the
     * sale takes, so it can close no deadlock cycle.
     *
     * @return ?string what to tell the cashier when the sale should have a number and every one is held
     */
    public function assign(Transaction $sale, CheckoutContext $ctx): ?string
    {
        if ($ctx->isOfflineSync() || ! $ctx->outlet || ! in_array($ctx->orderType, self::ORDER_TYPES, true)) {
            return null;
        }

        $settings = $this->settings->get($ctx->outlet);

        if (! $settings['queue_enabled'] || ! $sale->details()->goesToKitchen()->exists()) {
            return null;
        }

        $today = $this->settings->businessDay($settings);
        $counter = $this->lockCounter($ctx->outlet, $today);
        // The day never moves backwards: a reset time moved later would otherwise reopen a day that has numbers.
        $day = max($today, $counter->queue_day);
        $last = $day === $counter->queue_day ? $counter->last_seq : 0;

        $held = $this->heldNumbers($ctx->outlet);
        $highest = 10 ** $settings['queue_digits'] - 1;

        for ($seq = $last + 1; $seq <= $last + $highest; $seq++) {
            // The running number never wraps; the printed one starts again at 1 after the highest (AC-06).
            $number = $this->settings->format(($seq - 1) % $highest + 1, $settings);

            if ($held->has($number)) {
                continue;
            }

            $counter->update(['queue_day' => $day, 'last_seq' => $seq]);
            $sale->forceFill([
                'queue_outlet_id' => $ctx->outlet->id,
                'queue_day' => $day,
                'queue_seq' => $seq,
                'queue_number' => $number,
            ])->save();

            return null;
        }

        // A queue number never stops a sale: it goes through without one (#655 Q4).
        Log::warning('queue_number.exhausted', ['outlet_id' => $ctx->outlet->id, 'day' => $day]);

        return __('messages.queue_number.exhausted');
    }

    private function lockCounter(Outlet $outlet, string $today): QueueCounter
    {
        $locked = fn () => QueueCounter::where('outlet_id', $outlet->id)->lockForUpdate()->first();

        if ($counter = $locked()) {
            return $counter;
        }

        // The outlet's first numbered sale, or a lost counter: start after the numbers the day already has. Insert or
        // ignore, because a checkout that lost the creation race must still find the other's row, which only a locking
        // read sees inside this transaction.
        QueueCounter::query()->insertOrIgnore([
            'outlet_id' => $outlet->id,
            'queue_day' => $today,
            'last_seq' => (int) Transaction::where('queue_outlet_id', $outlet->id)->where('queue_day', $today)->max('queue_seq'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $locked();
    }

    /**
     * The numbers of the outlet's orders that are still open: food accepted, being made or waiting to be handed over,
     * or not in the kitchen yet because payment is awaited.
     *
     * A plain read, on purpose, after the counter lock: a locking one would take sale and kitchen rows after the stock
     * rows, the reverse of a return or a cancellation. It stays safe: only this allocator opens an order under a new
     * number, one at a time, and a stale view can only show a closed order as open, which skips a number (#655 TC-5).
     *
     * @return Collection<string, int> keyed by the number
     */
    private function heldNumbers(Outlet $outlet): Collection
    {
        return Transaction::query()
            ->whereIn('warehouse_id', Warehouse::where('outlet_id', $outlet->id)->select('id'))
            ->whereNotNull('queue_number')
            ->where('created_at', '>=', now()->subHours(self::HOLD_HOURS))
            ->where(fn ($sale) => $sale
                ->whereHas('kitchenItems', fn ($items) => $items->open())
                ->orWhere(fn ($waiting) => $waiting
                    ->whereDoesntHave('kitchenItems')
                    ->whereIn('payment_status', ['pending', 'pending_approval', 'unpaid'])))
            ->pluck('queue_number')
            ->flip();
    }
}
