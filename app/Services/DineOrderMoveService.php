<?php

namespace App\Services;

use App\Models\BillSplit;
use App\Models\DineOrder;
use App\Models\DineReservation;
use App\Models\DiningTable;
use App\Models\Transaction;
use App\Models\User;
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
        // Resolved before the transaction so the first reads inside it are the locked rows, in lock order.
        $groupIds = $this->groupOrderIds($order);

        return DB::transaction(function () use ($order, $target, $fromTableId, $by, $groupIds) {
            // The target row first, the same row lock #426 takes when it retires a table: it cannot turn inactive now.
            $target = DiningTable::with('area')->whereKey($target->id)->lockForUpdate()->firstOrFail();

            // #427 A2's one lock order: orders by id, then sales by id.
            $orders = DineOrder::with('table.area')
                ->whereIn('id', $groupIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $sales = Transaction::whereIn('id', $orders->pluck('transaction_id')->filter()->unique())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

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
            $this->assertGroupCanMove($orders, $sales);
            $this->assertNoOpenSplit($sales);

            $fromName = $moving->table->name;
            $invoices = $sales->pluck('invoice')->filter()->values()->all();

            foreach ($orders as $member) {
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
                    'order_ids' => $orders->modelKeys(),
                    'invoices' => $invoices,
                    'moved_add_ons' => max(0, $orders->count() - 1),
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

    /** @param  Collection<int, DineOrder>  $orders */
    private function assertGroupCanMove(Collection $orders, Collection $sales): void
    {
        foreach ($orders as $order) {
            if (! in_array($order->status, [DineOrder::STATUS_SUBMITTED, ...DineOrder::IN_PROGRESS], true)) {
                throw ValidationException::withMessages(['order' => __('messages.dine_move.finished')]);
            }
        }

        foreach ($sales as $sale) {
            if ($sale->isAwaitingGuestPayment()) {
                throw ValidationException::withMessages(['order' => __('messages.dine_move.guest_paying')]);
            }
        }
    }

    /** @param  Collection<int, Transaction>  $sales keyed by id */
    private function assertNoOpenSplit(Collection $sales): void
    {
        foreach ($sales as $sale) {
            if (BillSplit::openFor($sale->id, locking: true) !== null) {
                throw ValidationException::withMessages(['order' => __('messages.dine_move.open_split')]);
            }
        }
    }
}
