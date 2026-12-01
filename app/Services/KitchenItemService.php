<?php

namespace App\Services;

use App\Models\DineOrder;
use App\Models\KitchenCancellation;
use App\Models\KitchenItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KitchenItemService
{
    /** Forward-only order of the steps a kitchen item goes through. */
    private const RANK = [
        KitchenItem::STATUS_ACCEPTED => 0,
        KitchenItem::STATUS_PREPARING => 1,
        KitchenItem::STATUS_READY => 2,
        KitchenItem::STATUS_SERVED => 3,
    ];

    /** Mulai buat: accepted -> preparing. */
    public function start(KitchenItem $item, User $user): void
    {
        $this->step($item, KitchenItem::STATUS_ACCEPTED, KitchenItem::STATUS_PREPARING, $user);
    }

    /** Siap: preparing -> ready. */
    public function ready(KitchenItem $item, User $user): void
    {
        $this->step($item, KitchenItem::STATUS_PREPARING, KitchenItem::STATUS_READY, $user);
    }

    /**
     * Semua siap: every open item of the sale becomes ready; one never started gets its preparing time at the same moment.
     * $stationIds limits it to those stations' items (a station display must not mark other stations' food ready); null = all.
     *
     * @param  array<int, int>|null  $stationIds
     */
    public function allReady(Transaction $transaction, User $user, ?array $stationIds = null): void
    {
        DB::transaction(function () use ($transaction, $user, $stationIds) {
            $this->lockKitchenRows([$transaction->id]);
            $now = now();

            $items = KitchenItem::where('transaction_id', $transaction->id)
                ->whereIn('status', [KitchenItem::STATUS_ACCEPTED, KitchenItem::STATUS_PREPARING])
                ->when($stationIds !== null, fn ($query) => $query->inStations($stationIds)) // the Dapur button also covers removed stations (B1)
                ->lockForUpdate()
                ->get();

            foreach ($items as $item) {
                $item->update([
                    'status' => KitchenItem::STATUS_READY,
                    'preparing_at' => $item->preparing_at ?? $now,
                    'preparing_by' => $item->preparing_at ? $item->preparing_by : $user->id,
                    'ready_at' => $now,
                    'ready_by' => $user->id,
                ]);
            }

            $this->syncDineOrder($transaction);
        });
    }

    /** Serahkan: ready -> served. */
    public function handOver(KitchenItem $item, User $user): void
    {
        $this->step($item, KitchenItem::STATUS_READY, KitchenItem::STATUS_SERVED, $user);
    }

    /**
     * Serahkan semua: only the sale's ready items are served; the others stay where they are.
     * $stationIds limits it to those stations' items, as in allReady (a Bar display must not hand over Dapur's food); null = all.
     *
     * @param  array<int, int>|null  $stationIds
     */
    public function handOverAll(Transaction $transaction, User $user, ?array $stationIds = null): void
    {
        DB::transaction(function () use ($transaction, $user, $stationIds) {
            $this->lockKitchenRows([$transaction->id]);
            $now = now();

            KitchenItem::where('transaction_id', $transaction->id)
                ->where('status', KitchenItem::STATUS_READY)
                ->when($stationIds !== null, fn ($query) => $query->inStations($stationIds))
                ->lockForUpdate()
                ->get()
                ->each(fn (KitchenItem $item) => $item->update([
                    'status' => KitchenItem::STATUS_SERVED,
                    'served_at' => $now,
                    'served_by' => $user->id,
                ]));

            $this->syncDineOrder($transaction);
        });
    }

    /**
     * The card's Semua siap over the original order and its add-ons (#251).
     *
     * @param  array<int, int>|null  $stationIds
     * @param  array<int, int>|null  $saleIds  only the sales the screen shows (#540); null = every sale of the order
     */
    public function allReadyOrderGroup(Transaction $root, User $user, ?array $stationIds = null, ?array $saleIds = null): void
    {
        if ($saleIds !== null && $stationIds !== null) {
            // An id the screen can't show (another station) is refused, not silently left to the rest of the order.
            $shown = KitchenItem::whereIn('transaction_id', $saleIds)->inStations($stationIds)
                ->distinct()->pluck('transaction_id')->all();

            if (array_diff(array_map('intval', $saleIds), $shown) !== []) {
                throw ValidationException::withMessages(['sale_ids' => 'Penjualan tidak termasuk stasiun ini.']);
            }
        }

        $this->tapOrderGroup($root, fn (Transaction $sale) => $this->allReady($sale, $user, $stationIds), $saleIds);
    }

    /** @param  array<int, int>|null  $stationIds  Serahkan semua over the group (#251): each sale syncs its own dine order. */
    public function handOverOrderGroup(Transaction $root, User $user, ?array $stationIds = null): void
    {
        $this->tapOrderGroup($root, fn (Transaction $sale) => $this->handOverAll($sale, $user, $stationIds));
    }

    /**
     * @param  Closure(Transaction): void  $tap  run over the sale and its add-ons, newest first: an add-on's bill is locked before its original's
     * @param  array<int, int>|null  $saleIds  only these sales; an id outside the order is refused (#540)
     */
    private function tapOrderGroup(Transaction $root, Closure $tap, ?array $saleIds = null): void
    {
        // Read before the transaction: a plain read inside it would fix MySQL's snapshot before the rows are locked.
        $sales = Transaction::whereKey($root->id)->orWhere('parent_transaction_id', $root->id)->orderByDesc('id')->get();

        if ($saleIds !== null) {
            $unknown = array_diff(array_unique(array_map('intval', $saleIds)), $sales->modelKeys());

            if ($unknown !== []) {
                throw ValidationException::withMessages(['sale_ids' => 'Penjualan tidak termasuk pesanan ini.']);
            }

            $sales = $sales->whereIn('id', $saleIds)->values();
        }

        DB::transaction(function () use ($sales, $tap) {
            $this->lockKitchenRows($sales->modelKeys());
            $sales->each($tap);
        });
    }

    /** Taken first by every kitchen write, in a shift close's order: all the items, then the dine orders, then any bill. */
    public function lockKitchenRows(array $transactionIds): void
    {
        KitchenItem::whereIn('transaction_id', $transactionIds)->lockForUpdate()->get(['id']);
        // By the order's own id, as a move takes them (#638): a POS add-on can carry an older sale than its root's.
        DineOrder::whereIn('transaction_id', $transactionIds)->orderByDesc('id')->lockForUpdate()->get(['id']);
    }

    /**
     * A forced shift close over food not handed over: the items become Tidak diambil (REQ-003 AC-13). Call it inside the
     * close's DB::transaction with open items already locked.
     *
     * @param  Collection<int, KitchenItem>  $items
     */
    public function markNotCollected(Collection $items): void
    {
        $items->each(fn (KitchenItem $item) => $item->update(['status' => KitchenItem::STATUS_NOT_COLLECTED]));

        Transaction::findMany($items->pluck('transaction_id')->unique())
            ->each(fn (Transaction $transaction) => $this->syncDineOrder($transaction));
    }

    /**
     * BR-1: a paid dine order with nothing to make (no line whose product needs preparation) needs no kitchen step, so it
     * is served at payment (by the system, served_by null) and completed at once. Decided from the sale's lines, not from
     * the kitchen rows: no rows can also mean a sale without a warehouse or an intake that has not run yet (#289), and
     * those orders must still reach the kitchen. Pay later (served at accept, completed once paid) lands in #279 (T6c).
     */
    public function serveIfNoKitchenItems(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            $order = DineOrder::where('transaction_id', $transaction->id)->lockForUpdate()->first();

            if (! $order || $order->status !== DineOrder::STATUS_ACCEPTED || $this->hasLinesToMake($transaction)) {
                return;
            }

            $order->update(['status' => DineOrder::STATUS_SERVED, 'served_at' => now(), 'served_by' => null]);
            $order->completeIfSettled();
        });
    }

    private function hasLinesToMake(Transaction $transaction): bool
    {
        return $transaction->details()->goesToKitchen()->exists();
    }

    /**
     * A completed sales return takes its lines off the kitchen: a partial return lowers the item's qty, a full one cancels it
     * (BR-3). Served items are a normal return and are left alone (BR-5). Call it inside the return's DB::transaction and before
     * any stock row is locked: the item locks come first, as in a start tap, so the return wins the race (BR-7) without a deadlock.
     */
    public function cancelForReturn(SalesReturn $return): void
    {
        $this->lockKitchenRows([$return->transaction_id]);
        // items() and a query, not the property: Larastan cannot see the untyped SalesReturn relations.
        $lines = $return->items()->get();
        $items = KitchenItem::whereIn('transaction_detail_id', $lines->pluck('transaction_detail_id'))
            ->open()->lockForUpdate()->get()->keyBy('transaction_detail_id');

        foreach ($lines as $line) {
            if ($item = $items->get($line->transaction_detail_id)) {
                $qty = max(0, $item->qty - $line->qty_return);
                // #332: the event the DIBATALKAN ticket is built from; it commits or rolls back with the return
                KitchenCancellation::create([
                    'kitchen_item_id' => $item->id,
                    'sales_return_id' => $return->id,
                    'qty_cancelled' => min($line->qty_return, $item->qty),
                ]);
                // a cancelled item keeps its last qty: the display shows what was cancelled
                $item->update($qty > 0 ? ['qty' => $qty] : ['status' => KitchenItem::STATUS_CANCELLED]);
            }
        }

        // Also without a kitchen item of its own: returning the last plain line can complete the cancellation of the order.
        $this->syncDineOrder(Transaction::findOrFail($return->transaction_id), $return);
    }

    /** One step: valid only from `$from`. The row lock makes the first tap win; a later one is told who did it (AC-23). */
    private function step(KitchenItem $item, string $from, string $to, User $user): void
    {
        DB::transaction(function () use ($item, $from, $to, $user) {
            $this->lockKitchenRows([$item->transaction_id]);
            $item = KitchenItem::whereKey($item->id)->lockForUpdate()->firstOrFail();

            // BR-7: a return that won the race has already cancelled the item
            if ($item->status === KitchenItem::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['item' => 'Sudah dibatalkan']);
            }

            if ((self::RANK[$item->status] ?? -1) >= self::RANK[$to]) {
                $who = $item->{"{$to}User"}->name ?? 'staf lain';

                throw ValidationException::withMessages(['item' => "Sudah diproses oleh {$who}"]);
            }

            if ($item->status !== $from) {
                throw ValidationException::withMessages(['item' => 'Langkah tidak valid untuk item ini']);
            }

            $item->update(['status' => $to, "{$to}_at" => now(), "{$to}_by" => $user->id]);

            $this->syncDineOrder($item->transaction);
        });
    }

    /**
     * BR-11 (Business, 2026-11-26): a dine order counts as cancelled only when every sale LINE is fully returned. Returning
     * just the dishes cancels their kitchen items, but the order still owes the plain lines (a packaged drink), so it is
     * served and completed as usual. `$including` is the return being completed: it is not marked completed yet.
     */
    private function allLinesReturned(Transaction $transaction, ?SalesReturn $including): bool
    {
        $returned = SalesReturnItem::query()
            ->whereIn('sales_return_id', SalesReturn::where('transaction_id', $transaction->id)
                ->where('status', 'completed')->where('id', '!=', $including->id ?? 0)->select('id'))
            ->selectRaw('transaction_detail_id, SUM(qty_return) as qty')->groupBy('transaction_detail_id')
            ->pluck('qty', 'transaction_detail_id')->all();

        foreach ($including?->items()->get() ?? [] as $line) {
            $returned[$line->transaction_detail_id] = ($returned[$line->transaction_detail_id] ?? 0) + $line->qty_return;
        }

        return TransactionDetail::where('transaction_id', $transaction->id)->get(['id', 'qty'])
            ->every(fn (TransactionDetail $detail) => ($returned[$detail->id] ?? 0) >= $detail->qty);
    }

    /**
     * The dine order's own status and trail follow its items: the first item preparing starts the order,
     * every item ready completes it. Direct updates: items exist for a paid bill, or for a pay-later one (#279), which skips the pay-first gate by design.
     */
    private function syncDineOrder(Transaction $transaction, ?SalesReturn $including = null): void
    {
        $order = DineOrder::where('transaction_id', $transaction->id)->lockForUpdate()->first();

        if (! $order) {
            return;
        }

        // A locking read: the snapshot misses a tap of another station that committed while this one waited.
        $all = KitchenItem::where('transaction_id', $transaction->id)->lockForUpdate()->get();
        $items = $all->where('status', '!=', KitchenItem::STATUS_CANCELLED); // a cancelled item no longer holds the order back

        // BR-11: nothing left to make. Every item cancelled cancels the order; a served one means it was fulfilled, so it completes as usual.
        // A Tidak diambil item is as finished as a served one: it must not hold its order open.
        if ($all->isNotEmpty() && $items->every(fn (KitchenItem $item) => in_array($item->status, [KitchenItem::STATUS_SERVED, KitchenItem::STATUS_NOT_COLLECTED], true))
            && in_array($order->status, [DineOrder::STATUS_ACCEPTED, DineOrder::STATUS_PREPARING, DineOrder::STATUS_READY], true)) {
            if ($items->isEmpty() && $this->allLinesReturned($transaction, $including)) {
                $order->update(['status' => DineOrder::STATUS_CANCELLED]);
            } else {
                // Served by whoever handed over the last item (id breaks a same-second tie); with none served (a mixed order whose
                // dishes were all returned) the system serves it now. It completes only once paid: a pay-later order waits for the paid hook.
                $last = $items->sortBy([['served_at', 'desc'], ['id', 'desc']])->first();
                $order->update(['status' => DineOrder::STATUS_SERVED, 'served_at' => $last->served_at ?? now(), 'served_by' => $last->served_by ?? null]);
                $order->completeIfSettled();
            }

            return;
        }

        if ($order->status === DineOrder::STATUS_ACCEPTED && $first = $items->whereNotNull('preparing_at')->sortBy('preparing_at')->first()) {
            $order->update([
                'status' => DineOrder::STATUS_PREPARING,
                'preparing_at' => $first->preparing_at,
                'preparing_by' => $first->preparing_by,
            ]);
        }

        $allReady = $items->isNotEmpty() && $items->every(fn (KitchenItem $item) => in_array($item->status, [KitchenItem::STATUS_READY, KitchenItem::STATUS_SERVED], true));

        if ($order->status === DineOrder::STATUS_PREPARING && $allReady) {
            $last = $items->whereNotNull('ready_at')->sortByDesc('ready_at')->first();
            $order->update([
                'status' => DineOrder::STATUS_READY,
                'ready_at' => $last->ready_at ?? now(),
                'ready_by' => $last?->ready_by,
            ]);
        }
    }
}
