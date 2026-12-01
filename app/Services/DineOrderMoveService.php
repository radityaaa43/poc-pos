<?php

namespace App\Services;

use App\Models\BillSplit;
use App\Models\DineOrder;
use App\Models\DineReservation;
use App\Models\DiningTable;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a dine order and its add-ons to another table (#430, AC-13, AC-15, BR-1). No migration: the table is a value
 * on the order, so the bill, the kitchen card and ticket, the open-bill list and the guest status page all follow.
 */
class DineOrderMoveService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly TableStatusService $tableStatusService,
    ) {}

    /** The outlet's other active tables with their status, for the picker (no QR token, no phone). */
    public function moveTargets(DineOrder $order): Collection
    {
        $order->loadMissing('table.area.outlet');
        $tables = DiningTable::active()
            ->with('area')
            ->forOutlet($order->table?->area?->outlet)
            ->whereKeyNot($order->dine_table_id)
            ->orderBy('dine_area_id')
            ->orderBy('sort_order')
            ->get();

        $states = $this->tableStatusService->forTables($tables);
        $reservations = DineReservation::bookedSoonByTable($tables->modelKeys());

        return $tables->map(fn (DiningTable $table) => [
            'id' => $table->id,
            'name' => $table->name,
            'area_name' => $table->area?->name,
            'status' => $states[$table->id]['status'],
            'open_bills' => $states[$table->id]['open_bills'],
            // Trimmed to what the warning shows; the phone never leaves the reservation page.
            'reservation' => ($reservation = $reservations->get($table->id)) ? [
                'guest_name' => $reservation->guest_name,
                'starts_at' => $reservation->reserved_at->toIso8601String(),
            ] : null,
        ])->values();
    }

    /**
     * Move the order's whole group (root, accepted add-ons, pending add-ons) to $target.
     *
     * @throws ValidationException when the move is refused; it writes nothing then
     */
    public function move(DineOrder $order, DiningTable $target, int $fromTableId, User $by): DineOrder
    {
        // A hint for the first lock read; the add-ons are re-read under the root's lock inside the transaction.
        $groupIds = $this->groupOrderIds($order);

        return DB::transaction(function () use ($order, $target, $fromTableId, $by, $groupIds) {
            // The target row first, the same row lock #426 takes when it retires a table: it cannot turn inactive now.
            $target = DiningTable::whereKey($target->id)->lockForUpdate()->firstOrFail();

            // One lock order (#638): orders, then sales, each newest first, as the add-on paths take a group.
            $orders = DineOrder::query()
                ->whereIn('id', $groupIds)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();
            // Read under the root's lock, so an add-on that committed after the pre-lock read above still moves.
            $orders = $this->lockAddOns($orders);

            $sales = Transaction::whereIn('id', $orders->pluck('transaction_id')->filter()->unique())
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get()
                ->sortBy('id')
                ->keyBy('id');

            // Oldest first again: the lock order is not the order anything is listed in.
            $orders = $orders->sortBy('id')->values();

            // BR-1 is the live group: a finished member stays where it is and never blocks the move.
            $live = $orders->filter(fn (DineOrder $member) => in_array($member->status, [DineOrder::STATUS_SUBMITTED, ...DineOrder::IN_PROGRESS], true))->values();
            $liveSales = $sales->only($live->pluck('transaction_id')->filter()->unique()->all());

            // The last locking reads, judged below: a plain read before them would fix MySQL's view too early.
            $guestPaying = $liveSales->contains(fn (Transaction $sale) => $sale->isAwaitingGuestPayment(locking: true));
            $openSplit = $liveSales->contains(fn (Transaction $sale) => BillSplit::openFor($sale->id, locking: true) !== null);

            // Plain reads only from here.
            $orders->load('table.area');
            $target->load('area');

            $moving = $orders->firstWhere('id', $order->id) ?? $orders->firstOrFail();
            $currentTableId = (int) $moving->dine_table_id;

            // A double tap: already there, so it succeeds without a second audit row.
            if ($currentTableId === (int) $target->id) {
                return $moving;
            }

            if ($currentTableId !== $fromTableId) {
                throw ValidationException::withMessages(['order' => __('messages.dine_move.stale', [
                    'table' => $moving->table->name ?? '-',
                ])]);
            }

            $this->assertTarget($target, $moving);

            if (! $live->contains(fn (DineOrder $member) => (int) $member->id === (int) $moving->id)) {
                throw ValidationException::withMessages(['order' => __('messages.dine_move.finished')]);
            }

            if ($guestPaying) {
                throw ValidationException::withMessages(['order' => __('messages.dine_move.guest_paying')]);
            }

            if ($openSplit) {
                throw ValidationException::withMessages(['order' => __('messages.dine_move.open_split')]);
            }

            $fromName = $moving->table->name;
            $invoices = $liveSales->pluck('invoice')->filter()->values()->all();

            foreach ($live as $member) {
                $member->update(['dine_table_id' => $target->id]);
            }

            $this->auditLogService->log(
                event: 'dine_order.moved',
                module: 'dine_orders',
                auditable: $moving,
                description: __('messages.dine_move.audit', ['order' => $moving->id, 'from' => $fromName, 'to' => $target->name]),
                before: ['table_id' => $currentTableId, 'table' => $fromName],
                after: ['table_id' => $target->id, 'table' => $target->name],
                meta: [
                    'order_ids' => $live->modelKeys(),
                    'invoices' => $invoices,
                    'moved_add_ons' => max(0, $live->count() - 1),
                ],
                actor: $by,
            );

            return $moving->refresh();
        }, 3);
    }

    /** The root order of the group the given order belongs to (a sale's root, else the add-on chain, else itself). */
    private function rootOrder(DineOrder $order): DineOrder
    {
        $seen = [];

        while (true) {
            if (isset($seen[$order->id])) {
                return $order;
            }
            $seen[$order->id] = true;

            $sale = $order->transaction_id ? Transaction::find($order->transaction_id) : null;

            if ($sale?->parent_transaction_id) {
                $parent = DineOrder::where('transaction_id', $sale->parent_transaction_id)->first();
                if ($parent) {
                    $order = $parent;

                    continue;
                }
            }

            if ($sale) {
                $owner = DineOrder::where('transaction_id', $sale->orderRootId())->first();
                if ($owner && (int) $owner->id !== (int) $order->id) {
                    $order = $owner;

                    continue;
                }

                return $order;
            }

            // A pending add-on has no sale yet: it belongs to the order it was made from.
            if ($order->add_on_to_dine_order_id) {
                $parent = DineOrder::find($order->add_on_to_dine_order_id);
                if ($parent) {
                    $order = $parent;

                    continue;
                }
            }

            return $order;
        }
    }

    /**
     * The root order, the orders of the root's add-on sales, and the pending add-on orders hanging off them (BR-1).
     *
     * @return Collection<int, int>
     */
    private function groupOrderIds(DineOrder $order): Collection
    {
        $root = $this->rootOrder($order);
        $ids = collect([$root->id]);

        if ($root->transaction_id) {
            $rootSaleId = Transaction::whereKey($root->transaction_id)->value('parent_transaction_id') ?? $root->transaction_id;
            $saleIds = Transaction::where('parent_transaction_id', $rootSaleId)->pluck('id')->push($rootSaleId)->unique();
            $ids = $ids->merge(DineOrder::whereIn('transaction_id', $saleIds)->pluck('id'))->unique()->values();
        }

        // Pending add-ons point at an accepted order; repeat in case one points at another pending add-on.
        do {
            $new = DineOrder::whereNull('transaction_id')
                ->whereIn('add_on_to_dine_order_id', $ids)
                ->whereNotIn('id', $ids)
                ->pluck('id');
            $ids = $ids->merge($new)->values();
        } while ($new->isNotEmpty());

        return $ids;
    }

    private function assertTarget(DiningTable $target, DineOrder $order): void
    {
        if (! $target->is_active) {
            throw ValidationException::withMessages(['table' => __('messages.dine_move.inactive')]);
        }

        $current = $order->table?->area?->outlet_id;
        $destination = $target->area?->outlet_id;
        $sameOutlet = ($current === null && $destination === null)
            || ($current !== null && $destination !== null && (int) $current === (int) $destination);

        if (! $sameOutlet) {
            throw ValidationException::withMessages(['table' => __('messages.dine_move.other_outlet')]);
        }
    }

    /**
     * The live group's add-ons, re-read under lock. Run after the root order is locked: a POS add-on takes the root's
     * lock too, so it blocks until the move commits and then lands in this read. The guest QR submit takes no lock by
     * design (AddOnQrTest), so an add-on submitted in the gap can still stay at the old table; that is a stated limit.
     *
     * @param  EloquentCollection<int, DineOrder>  $orders
     * @return EloquentCollection<int, DineOrder>
     */
    private function lockAddOns(EloquentCollection $orders): EloquentCollection
    {
        $parents = $orders->modelKeys();

        do {
            $new = DineOrder::query()
                ->whereIn('add_on_to_dine_order_id', $parents)
                ->whereNotIn('id', $orders->modelKeys())
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();
            $orders = $orders->concat($new);
            $parents = $new->modelKeys();
        } while ($new->isNotEmpty());

        return $orders;
    }
}
