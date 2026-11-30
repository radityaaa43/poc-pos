<?php

namespace App\Services;

use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Makes and cancels an equal split of a table's open bills (#427). Part payment is #427 slice 2. */
class BillSplitService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly CashierShiftService $cashierShiftService,
    ) {}

    /**
     * The in-progress dine bills of these tables, a list of ids so #430's pay-together reuses it.
     *
     * @return Builder<Transaction>
     */
    public function openBillsFor(Collection $tableIds): Builder
    {
        return Transaction::query()
            ->whereIn('payment_status', [...Transaction::OPEN_BILL_PAYABLE, 'pending'])
            ->whereHas('dineOrder', fn (Builder $order) => $order
                ->whereIn('dine_table_id', $tableIds)
                ->whereIn('status', DineOrder::IN_PROGRESS));
    }

    /** Split one table's open bills into $parts equal parts, the remainder on the last (AC-08). */
    public function create(DiningTable $table, int $parts, User $by): BillSplit
    {
        return $this->createForTables(collect([$table]), $parts, $by);
    }

    /**
     * Split the union of several tables' open bills (#430, AC-14). The first table is the anchor; the scope stays the
     * bills, so `payPart`, `cancel` and the recap need no change.
     *
     * @param  Collection<int, DiningTable>  $tables
     */
    public function createForTables(Collection $tables, int $parts, User $by): BillSplit
    {
        if ($parts < 2 || $parts > 20) {
            throw ValidationException::withMessages(['parts' => 'Jumlah bagian harus 2 sampai 20.']);
        }

        return DB::transaction(function () use ($tables, $parts, $by) {
            // Lock order: shift, then sales by id. This entry point locks no order rows, which still respects the order.
            $shift = $this->cashierShiftService->requireActiveShiftForUser($by->id, lockForUpdate: true);
            // Locking reads for both outlets: a plain lazy load here would fix the REPEATABLE READ read view before the
            // bills lock, so owedTotal() below would miss an allocation or part payment committed while this waits.
            $outletId = $shift->warehouse()->sharedLock()->value('outlet_id');

            // Every table must be the cashier's to bill; a table with no area falls back to the shift outlet.
            foreach ($tables as $table) {
                $tableOutletId = $table->area()->sharedLock()->value('outlet_id');
                if ($tableOutletId !== null && (int) $tableOutletId !== (int) $outletId) {
                    throw ValidationException::withMessages(['table' => 'Meja ini bukan milik outlet shift kasir.']);
                }
            }

            $anchor = $tables->first();
            $bills = $this->openBillsFor($tables->pluck('id')->map(fn ($id) => (int) $id)->unique()->values())
                ->orderBy('transactions.id')
                ->lockForUpdate()
                ->get()
                ->filter(fn (Transaction $bill) => $bill->owedTotal() > 0)
                ->values();

            $this->refuseBills($bills);

            $total = (int) $bills->sum(fn (Transaction $bill) => $bill->owedTotal());

            if ($total < 1) {
                throw ValidationException::withMessages(['bill' => 'Tidak ada tagihan belum lunas untuk di-split.']);
            }

            // Each part must hold at least one rupiah: a 2-way split of a 1,000 bill is fine, of a 1 bill is not.
            if ($total < $parts) {
                throw ValidationException::withMessages(['parts' => 'Jumlah bagian melebihi total tagihan.']);
            }

            $split = BillSplit::create([
                'outlet_id' => $outletId,
                'dine_table_id' => $anchor->id,
                'type' => BillSplit::TYPE_EQUAL,
                'parts_count' => $parts,
                'status' => BillSplit::STATUS_OPEN,
                'created_by' => $by->id,
            ]);

            foreach ($bills as $bill) {
                $split->billSplitTransactions()->create(['transaction_id' => $bill->id]);
            }

            foreach ($this->equalPartAmounts($total, $parts) as $position => $amount) {
                $split->parts()->create([
                    'position' => $position + 1,
                    'amount' => $amount,
                    'status' => BillSplitPart::STATUS_UNPAID,
                ]);
            }

            $this->auditLogService->log(
                event: 'bill_split.created',
                module: 'transactions',
                auditable: $split,
                description: 'Split tagihan '.$tables->pluck('name')->implode(', ')." menjadi {$parts} bagian.",
                meta: ['split_id' => $split->id, 'total' => $total, 'bill_ids' => $bills->modelKeys(), 'tables' => $tables->pluck('id')->all()],
                actor: $by,
            );

            return $split;
        });
    }

    /**
     * N equal part amounts in rupiah, the remainder on the last (AC-08). Keys are 0-based; the caller adds the position.
     *
     * @return array<int, int>
     */
    public function equalPartAmounts(int $total, int $parts): array
    {
        $base = intdiv($total, $parts);
        $remainder = $total - ($base * $parts);

        return array_map(fn (int $index) => $base + ($index === $parts - 1 ? $remainder : 0), range(0, $parts - 1));
    }

    /** Cancel a split's unpaid parts (AC-11); paid parts and their payments stay. */
    public function cancel(BillSplit $split, User $by): void
    {
        DB::transaction(function () use ($split, $by) {
            // A2's one lock order, the same as payPart: cashier shift -> the split's bills by id -> the split and its parts.
            $this->cashierShiftService->requireActiveShiftForUser($by->id, lockForUpdate: true);
            Transaction::whereIn('id', $split->billSplitTransactions()->sharedLock()->pluck('transaction_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $split = BillSplit::whereKey($split->id)->lockForUpdate()->firstOrFail();

            if ($split->status !== BillSplit::STATUS_OPEN) {
                return;
            }

            $parts = $split->parts()->orderBy('id')->lockForUpdate()->get();
            $anyPaid = $parts->contains(fn (BillSplitPart $part) => $part->status === BillSplitPart::STATUS_PAID);

            foreach ($parts->where('status', BillSplitPart::STATUS_UNPAID) as $part) {
                $part->update(['status' => BillSplitPart::STATUS_CANCELLED]);
            }

            $split->update(['status' => $anyPaid ? BillSplit::STATUS_COMPLETED : BillSplit::STATUS_CANCELLED]);

            $this->auditLogService->log(
                event: 'bill_split.cancelled',
                module: 'transactions',
                auditable: $split,
                description: 'Split tagihan dibatalkan.',
                meta: ['split_id' => $split->id, 'kept_paid_parts' => $anyPaid],
            );
        });
    }

    /**
     * Refusals decide across all locked bills, not per bill: the guest's waiting payment is the most urgent, then the
     * cashier's own pending charge, then an already-split bill. Otherwise id order would pick the message.
     *
     * @param  Collection<int, Transaction>  $bills
     */
    private function refuseBills(Collection $bills): void
    {
        if ($bills->contains(fn (Transaction $bill) => $bill->isAwaitingGuestPayment())) {
            throw ValidationException::withMessages(['bill' => 'Tamu sedang membayar online. Tunggu pembayarannya atau ambil alih pembayaran.']);
        }

        // The cashier's own gateway charge or unconfirmed transfer holds the bill, as DineOrderService::pay reads it.
        if ($bills->contains(fn (Transaction $bill) => $bill->payment_status === 'pending' && ! $bill->tenders()->abandonedClaim()->exists())) {
            throw ValidationException::withMessages(['bill' => 'Tagihan ini sedang menunggu pembayaran — selesaikan pembayaran itu dulu']);
        }

        if ($bills->contains(fn (Transaction $bill) => $this->isInOpenSplit($bill))) {
            throw ValidationException::withMessages(['bill' => 'Tagihan ini sudah di-split. Batalkan split yang terbuka dulu.']);
        }
    }

    /** A bill in at most one open split, found through the bills so a moved bill (#430) is still seen. */
    private function isInOpenSplit(Transaction $bill): bool
    {
        return BillSplit::openFor($bill->id) !== null;
    }
}
