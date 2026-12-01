<?php

namespace App\Services;

use App\Models\BillPayment;
use App\Models\BillPaymentAllocation;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\BillSplitPartItem;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\TransactionTender;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Makes an equal (#427) or per-item (#428) split of a table's open bills, and cancels one. */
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
            // Lock order: shift, then sales newest first (#638). This entry point locks no order rows, which still respects it.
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
                ->orderByDesc('transactions.id')
                ->lockForUpdate()
                ->get()
                ->sortBy('id') // locked newest first (#638); the split lists them oldest first
                ->filter(fn (Transaction $bill) => $bill->owedTotal() > 0)
                ->values();

            $this->refuseBills($bills, true);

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
     * Split the table's open bills per item over $assignment (AC-07): each part is
     * [transaction_detail_id => qty], every owed unit assigned; the amounts come from plan().
     *
     * @param  array<int, array<int, int>>  $assignment
     */
    public function createByItems(DiningTable $table, array $assignment, User $by): BillSplit
    {
        return DB::transaction(function () use ($table, $assignment, $by) {
            $outletId = $this->shiftOutletFor($table, $by);

            $bills = $this->scope($table);
            $billIds = $bills->pluck('id')->all();

            // BR-3: a re-split is allowed over the units a cancelled split's paid item parts did not take.
            $paidParts = $this->paidItemParts($bills, locking: true);

            // Read the lines and returns after the locks, so a return that committed first is seen.
            $parts = self::plan($this->linesFor($bills, $paidParts, locking: true), $assignment);

            $split = BillSplit::create([
                'outlet_id' => $outletId,
                'dine_table_id' => $table->id,
                'type' => BillSplit::TYPE_ITEM,
                'parts_count' => count($parts),
                'status' => BillSplit::STATUS_OPEN,
                'created_by' => $by->id,
            ]);

            foreach ($bills as $bill) {
                $split->billSplitTransactions()->create(['transaction_id' => $bill->id]);
            }

            foreach ($parts as $partData) {
                $part = $split->parts()->create([
                    'position' => $partData['position'],
                    'amount' => $partData['total'],
                    'status' => BillSplitPart::STATUS_UNPAID,
                ]);

                foreach ($partData['items'] as $item) {
                    $part->partItems()->create([
                        'transaction_detail_id' => $item['transaction_detail_id'],
                        'qty' => $item['qty'],
                        'amount' => $item['amount'],
                        'adjustment' => $item['adjustment'],
                    ]);
                }
            }

            $this->auditLogService->log(
                event: 'bill_split.created',
                module: 'transactions',
                auditable: $split,
                description: "Split tagihan {$table->name} per item menjadi {$split->parts_count} bagian.",
                meta: [
                    'split_id' => $split->id,
                    'type' => BillSplit::TYPE_ITEM,
                    'parts' => count($parts),
                    'amounts' => array_column($parts, 'total'),
                    'bill_ids' => $billIds,
                ],
                actor: $by,
            );

            return $split;
        });
    }

    /**
     * The same math as createByItems without locks or writes (TC-4): units still unassigned go into one
     * hidden last part so the visible parts show their floor values, then it is stripped from the answer.
     *
     * @param  array<int, array<int, int>>  $assignment
     * @return array{parts: array<int, array{position: int, items: array<int, array{transaction_detail_id: int, name: string, qty: int, amount: int}>, subtotal: int, discount_share: int, total: int}>, unassigned: array<int, array{transaction_detail_id: int, qty: int}>, complete: bool}
     */
    public function previewItems(DiningTable $table, array $assignment): array
    {
        $bills = $this->scope($table, lock: false);
        $paidParts = $this->paidItemParts($bills);
        $lines = $this->linesFor($bills, $paidParts);

        $assigned = [];
        foreach ($assignment as $items) {
            foreach ($items as $detailId => $qty) {
                $detailId = (int) $detailId;
                $assigned[$detailId] = ($assigned[$detailId] ?? 0) + (int) $qty;
            }
        }

        $unassigned = [];
        $virtual = [];
        foreach ($lines as $sale) {
            foreach ($sale['items'] as $item) {
                $left = $item['qty'] - ($assigned[$item['transaction_detail_id']] ?? 0);
                if ($left > 0) {
                    $unassigned[] = ['transaction_detail_id' => $item['transaction_detail_id'], 'qty' => $left];
                    $virtual[$item['transaction_detail_id']] = $left;
                }
            }
        }

        if ($virtual !== []) {
            $assignment[] = $virtual;
        }

        $parts = self::plan($lines, $assignment);

        if ($virtual !== []) {
            array_pop($parts);
        }

        return [
            'parts' => array_map(fn (array $part) => [
                'position' => $part['position'],
                'items' => array_map(fn (array $item) => [
                    'transaction_detail_id' => $item['transaction_detail_id'],
                    'name' => $item['name'],
                    'qty' => $item['qty'],
                    'amount' => $item['amount'],
                ], $part['items']),
                'subtotal' => $part['subtotal'],
                'discount_share' => $part['discount_share'],
                'total' => $part['total'],
            ], $parts),
            'unassigned' => $unassigned,
            'complete' => $unassigned === [],
        ];
    }

    /**
     * The per-item amounts (#428 §3), computed before any insert. Each unit of a line is worth
     * intdiv(value, qty) and the last part holding the line takes the remainder; each sale's adjustment
     * (owed minus gross) is shared by row gross and its remainder goes to the sale's last row. Rows of a
     * sale sum to its owed_total, so the parts sum to the table's owed total.
     *
     * @param  array<int, array{transaction_id: int, owed: int, items: array<int, array{transaction_detail_id: int, name: string, qty: int, value: int}>}>  $lines
     * @param  array<int, array<int, int>>  $assignment  part index => [transaction_detail_id => qty]
     * @return array<int, array{position: int, items: array<int, array{transaction_detail_id: int, name: string, qty: int, amount: int, adjustment: int}>, subtotal: int, discount_share: int, total: int}>
     */
    public static function plan(array $lines, array $assignment): array
    {
        $index = [];
        $owedBySale = [];
        $salesById = [];
        foreach ($lines as $sale) {
            $owedBySale[$sale['transaction_id']] = (int) $sale['owed'];
            $salesById[$sale['transaction_id']] = $sale;
            foreach ($sale['items'] as $item) {
                $index[(int) $item['transaction_detail_id']] = $item + ['transaction_id' => $sale['transaction_id']];
            }
        }

        // A detail not in the scope, a unit above what is owed, an empty part, or a unit left unassigned.
        $assigned = [];
        foreach ($assignment as $items) {
            if ($items === []) {
                throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.part_empty')]);
            }
            foreach ($items as $detailId => $qty) {
                $detailId = (int) $detailId;
                $qty = (int) $qty;
                if (! isset($index[$detailId])) {
                    throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.foreign_line')]);
                }
                if ($qty < 1) {
                    throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.qty_over')]);
                }
                $assigned[$detailId] = ($assigned[$detailId] ?? 0) + $qty;
            }
        }

        foreach ($index as $detailId => $line) {
            if (($assigned[$detailId] ?? 0) > $line['qty']) {
                throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.qty_over')]);
            }
        }

        foreach ($index as $detailId => $line) {
            if ($line['qty'] - ($assigned[$detailId] ?? 0) > 0) {
                throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.unassigned')]);
            }
        }

        // One row per part and line: the gross per unit, and the line's remainder on its last part.
        $rows = [];
        foreach ($assignment as $part => $items) {
            foreach ($items as $detailId => $qty) {
                $detailId = (int) $detailId;
                $qty = (int) $qty;
                if ($qty < 1) {
                    continue;
                }
                $line = $index[$detailId];
                $rows[] = [
                    'part' => $part,
                    'transaction_detail_id' => $detailId,
                    'transaction_id' => $line['transaction_id'],
                    'name' => $line['name'],
                    'qty' => $qty,
                    'g' => 0,
                    'a' => 0,
                ];
            }
        }

        $rowsByLine = [];
        foreach ($rows as $key => $row) {
            $rowsByLine[$row['transaction_detail_id']][] = $key;
        }
        foreach ($rowsByLine as $detailId => $keys) {
            $line = $index[$detailId];
            $perUnit = $line['qty'] > 0 ? intdiv($line['value'], $line['qty']) : 0;
            $lastKey = null;
            $others = 0;
            foreach ($keys as $key) {
                $rows[$key]['g'] = $rows[$key]['qty'] * $perUnit;
                if ($lastKey === null || $rows[$key]['part'] > $rows[$lastKey]['part']) {
                    $lastKey = $key;
                }
                $others += $rows[$key]['g'];
            }
            $rows[$lastKey]['g'] = $line['value'] - ($others - $rows[$lastKey]['g']);
        }

        $rowsBySale = [];
        foreach ($rows as $key => $row) {
            $rowsBySale[$row['transaction_id']][] = $key;
        }
        foreach ($rowsBySale as $transactionId => $keys) {
            $gross = (int) array_sum(array_column($salesById[$transactionId]['items'], 'value'));
            $adjustment = $owedBySale[$transactionId] - $gross;

            // No item to share the owed amount with: the cashier must use Bagi rata.
            if ($gross === 0 && $adjustment > 0) {
                throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.no_items')]);
            }

            if ($gross > 0) {
                usort($keys, fn (int $a, int $b) => [$rows[$a]['part'], $rows[$a]['transaction_detail_id']]
                    <=> [$rows[$b]['part'], $rows[$b]['transaction_detail_id']]);
                $shared = 0;
                $last = count($keys) - 1;
                foreach ($keys as $i => $key) {
                    if ($i === $last) {
                        $rows[$key]['a'] = $adjustment - $shared;

                        continue;
                    }
                    // shortcut: no bcmath; A_t x g stays under PHP_INT_MAX for bills under ~Rp 3 billion, upgrade if a bill can pass it.
                    $rows[$key]['a'] = intdiv($adjustment * $rows[$key]['g'], $gross);
                    $shared += $rows[$key]['a'];
                }
            }

            $sum = 0;
            foreach ($keys as $key) {
                $sum += $rows[$key]['g'] + $rows[$key]['a'];
            }
            if ($sum !== $owedBySale[$transactionId]) {
                throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.invariant')]);
            }
        }

        foreach ($rows as $row) {
            if ($row['g'] + $row['a'] < 0) {
                throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.negative_row')]);
            }
        }

        $parts = [];
        for ($part = 0; $part < count($assignment); $part++) {
            $partRows = array_values(array_filter($rows, fn (array $row) => $row['part'] === $part));
            if ($partRows === []) {
                throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.part_empty')]);
            }
            usort($partRows, fn (array $a, array $b) => $a['transaction_detail_id'] <=> $b['transaction_detail_id']);

            $items = [];
            $subtotal = 0;
            $share = 0;
            foreach ($partRows as $row) {
                $subtotal += $row['g'];
                $share += $row['a'];
                $items[] = [
                    'transaction_detail_id' => $row['transaction_detail_id'],
                    'name' => $row['name'],
                    'qty' => $row['qty'],
                    'amount' => $row['g'],
                    'adjustment' => $row['a'],
                ];
            }

            $total = $subtotal + $share;
            // Preview runs the same rule, so a visible part that floors to Rp 0 is refused rather than shown.
            if ($total < 1) {
                throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.part_zero')]);
            }

            $parts[] = [
                'position' => $part + 1,
                'items' => $items,
                'subtotal' => $subtotal,
                'discount_share' => -$share,
                'total' => $total,
            ];
        }

        return $parts;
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
            // The one lock order, the same as payPart: cashier shift -> the split's bills newest first (#638) -> split and parts.
            $this->cashierShiftService->requireActiveShiftForUser($by->id, lockForUpdate: true);
            Transaction::whereIn('id', $split->billSplitTransactions()->sharedLock()->pluck('transaction_id'))
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            $split = BillSplit::whereKey($split->id)->lockForUpdate()->firstOrFail();

            if ($split->status !== BillSplit::STATUS_OPEN) {
                return;
            }

            $parts = $split->parts()->orderBy('id')->lockForUpdate()->get();

            // #429: a live gateway charge or a pending transfer holds the split against cancel (AC-12, TC-12). Stale
            // gateway rows are failed first, so an abandoned QR does not block cancelling forever.
            BillPayment::failStale($parts->modelKeys());
            if (BillPayment::whereIn('bill_split_part_id', $parts->modelKeys())->live()->exists()) {
                throw ValidationException::withMessages(['split' => 'Ada pembayaran gateway atau transfer yang menunggu; tunggu sampai berhasil, gagal atau kedaluwarsa.']);
            }

            $anyPaid = $parts->contains(fn (BillSplitPart $part) => $part->status === BillSplitPart::STATUS_PAID);

            $unpaid = $parts->where('status', BillSplitPart::STATUS_UNPAID);

            // Unpaid parts' rows go with the cancelled split (#428 §7): only paid rows still account for money.
            BillSplitPartItem::whereIn('bill_split_part_id', $unpaid->modelKeys())->delete();

            foreach ($unpaid as $part) {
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

    /** Locks the cashier's shift and checks the table belongs to its outlet, before the bill locks (#427 create). */
    private function shiftOutletFor(DiningTable $table, User $by): ?int
    {
        // Lock order: shift, then sales newest first (#638). This entry point locks no order rows, which still respects it.
        $shift = $this->cashierShiftService->requireActiveShiftForUser($by->id, lockForUpdate: true);
        // Locking reads for both outlets: a plain lazy load here would fix the REPEATABLE READ read view before the
        // bills lock, so owedTotal() below would miss an allocation or part payment committed while this waits.
        $outletId = $shift->warehouse()->sharedLock()->value('outlet_id');

        // The table is the cashier's to bill only when it belongs to the shift's outlet; a table with no area falls back to it.
        $tableOutletId = $table->area()->sharedLock()->value('outlet_id');
        if ($tableOutletId !== null && (int) $tableOutletId !== (int) $outletId) {
            throw ValidationException::withMessages(['table' => 'Meja ini bukan milik outlet shift kasir.']);
        }

        return $outletId;
    }

    /**
     * #427's shared guard: the table's unpaid bills, locked newest first and returned oldest first, refusing a guest payment in flight, a bill
     * already split, and a table with nothing owed. Preview reads without locks.
     *
     * @return Collection<int, Transaction>
     */
    private function scope(DiningTable $table, bool $lock = true): Collection
    {
        $query = $this->openBillsFor(collect([$table->id]))->orderByDesc('transactions.id');

        if ($lock) {
            $query->lockForUpdate();
        }

        // Locked newest first (#638); amounts, rows and screens go oldest first.
        $bills = $query->get()
            ->sortBy('id')
            ->filter(fn (Transaction $bill) => $bill->owedTotal() > 0)
            ->values();

        $this->refuseBills($bills, $lock);

        if ((int) $bills->sum(fn (Transaction $bill) => $bill->owedTotal()) < 1) {
            throw ValidationException::withMessages(['bill' => 'Tidak ada tagihan belum lunas untuk di-split.']);
        }

        return $bills;
    }

    /**
     * BR-3: the paid parts behind these bills' allocations, when every paid part was per item. An equal part (or a
     * payment not tied to a part) has unknown units, so a re-split over the rest is refused.
     *
     * @param  Collection<int, Transaction>  $bills
     * @return Collection<int, BillSplitPart>
     */
    private function paidItemParts(Collection $bills, bool $locking = false): Collection
    {
        // Every read that decides a refusal is its own locking read, in order: allocations, payments, parts (#616).
        $paymentIds = BillPaymentAllocation::query()
            ->whereIn('transaction_id', $bills->pluck('id')->all())
            ->when($locking, fn ($query) => $query->lockForUpdate())
            ->pluck('bill_payment_id')
            ->unique();

        if ($paymentIds->isEmpty()) {
            return collect();
        }

        $paidPaymentIds = BillPayment::query()
            ->whereIn('id', $paymentIds)
            ->when($locking, fn ($query) => $query->lockForUpdate())
            ->where('status', BillPayment::STATUS_PAID)
            ->pluck('id')
            ->unique();

        if ($paidPaymentIds->isEmpty()) {
            return collect();
        }

        $parts = BillSplitPart::query()
            ->whereIn('bill_payment_id', $paidPaymentIds)
            ->where('status', BillSplitPart::STATUS_PAID)
            ->when($locking, fn ($query) => $query->lockForUpdate())
            ->with('billSplit:id,type')
            ->get();

        $byPayment = $parts->groupBy('bill_payment_id');
        foreach ($paidPaymentIds as $paymentId) {
            $partsForPayment = $byPayment->get($paymentId) ?? collect();
            if ($partsForPayment->isEmpty()
                || $partsForPayment->contains(fn (BillSplitPart $part) => $part->billSplit?->type !== BillSplit::TYPE_ITEM)) {
                throw ValidationException::withMessages(['dine_split' => __('messages.dine_split.already_paid')]);
            }
        }

        return $parts;
    }

    /**
     * The owed lines the assignment panel lists (#428): what is left of each sale line after returns and units a paid
     * part already took, with no locks and no refusals (the page may still show them beside a refusal).
     *
     * @return array<int, array{transaction_id: int, transaction_detail_id: int, name: string, qty: int}>
     */
    public function owedLines(DiningTable $table): array
    {
        $bills = $this->openBillsFor(collect([$table->id]))
            ->orderBy('transactions.id')
            ->get()
            ->filter(fn (Transaction $bill) => $bill->owedTotal() > 0)
            ->values();

        // The page must render after any payment, so a bill whose paid part was an equal share (which paidItemParts
        // refuses, because its units are unknown) simply lists no lines: an item re-split is refused there anyway.
        try {
            $paidParts = $this->paidItemParts($bills);
        } catch (ValidationException) {
            return [];
        }

        $lines = [];
        foreach ($this->linesFor($bills, $paidParts) as $sale) {
            foreach ($sale['items'] as $item) {
                if ($item['qty'] > 0) {
                    $lines[] = [
                        'transaction_id' => $sale['transaction_id'],
                        'transaction_detail_id' => $item['transaction_detail_id'],
                        'name' => $item['name'],
                        'qty' => $item['qty'],
                    ];
                }
            }
        }

        return $lines;
    }

    private function linesFor(Collection $bills, Collection $paidParts, bool $locking = false): array
    {
        $details = TransactionDetail::query()
            ->whereIn('transaction_id', $bills->pluck('id')->all())
            ->when($locking, fn ($query) => $query->lockForUpdate())
            ->with('product:id,title')
            ->orderBy('id')
            ->get();

        $returned = $this->returnedQty($bills->pluck('id')->all(), $locking);

        // BR-3: the paid item rows' units and gross are already charged, so the re-split starts after them.
        $paidRows = $paidParts->isEmpty()
            ? collect()
            : BillSplitPartItem::query()->whereIn('bill_split_part_id', $paidParts->pluck('id')->all())
                ->when($locking, fn ($query) => $query->lockForUpdate())
                ->get();
        $paidQty = $paidRows->groupBy('transaction_detail_id')->map(fn ($rows) => (int) $rows->sum('qty'));
        $paidGross = $paidRows->groupBy('transaction_detail_id')->map(fn ($rows) => (int) $rows->sum('amount'));

        $sales = [];
        foreach ($bills as $bill) {
            $sales[$bill->id] = ['transaction_id' => $bill->id, 'owed' => $bill->owedTotal(), 'items' => []];
        }

        foreach ($details as $detail) {
            $returnedQty = (int) ($returned[$detail->id] ?? 0);
            $sales[(int) $detail->transaction_id]['items'][] = [
                'transaction_detail_id' => (int) $detail->id,
                'name' => (string) $detail->product?->title,
                'qty' => max(0, (int) $detail->qty - $returnedQty - (int) ($paidQty[$detail->id] ?? 0)),
                'value' => max(0, (int) $detail->price - $detail->returnAmount(0, $returnedQty) - (int) ($paidGross[$detail->id] ?? 0)),
            ];
        }

        return array_values($sales);
    }

    /**
     * Returned quantity per sale line over the sale's completed returns, the same read the return flow uses.
     *
     * @param  array<int, int>  $transactionIds
     * @return Collection<int, int>
     */
    private function returnedQty(array $transactionIds, bool $locking = false): Collection
    {
        // Returns are reference rows nothing else locks here; a sharedLock refreshes the read view for a write path.
        $returnIds = SalesReturn::query()
            ->whereIn('transaction_id', $transactionIds)
            ->where('status', 'completed')
            ->when($locking, fn ($query) => $query->sharedLock())
            ->pluck('id');

        if ($returnIds->isEmpty()) {
            return collect();
        }

        return SalesReturnItem::query()
            ->selectRaw('transaction_detail_id, COALESCE(SUM(qty_return), 0) as total_qty')
            ->whereIn('sales_return_id', $returnIds)
            ->when($locking, fn ($query) => $query->sharedLock())
            ->groupBy('transaction_detail_id')
            ->pluck('total_qty', 'transaction_detail_id');
    }

    /**
     * Refusals decide across all locked bills, not per bill: the guest's waiting payment is the most urgent, then the
     * cashier's own pending charge, then an already-split bill. Otherwise id order would pick the message.
     *
     * @param  Collection<int, Transaction>  $bills
     */
    private function refuseBills(Collection $bills, bool $locking = false): void
    {
        if ($bills->contains(fn (Transaction $bill) => $bill->isAwaitingGuestPayment())) {
            throw ValidationException::withMessages(['bill' => 'Tamu sedang membayar online. Tunggu pembayarannya atau ambil alih pembayaran.']);
        }

        // The cashier's own gateway charge or unconfirmed transfer holds the bill, as DineOrderService::pay reads it.
        if ($bills->contains(fn (Transaction $bill) => $bill->payment_status === 'pending' && ! $bill->tenders()->abandonedClaim()->exists())) {
            throw ValidationException::withMessages(['bill' => 'Tagihan ini sedang menunggu pembayaran — selesaikan pembayaran itu dulu']);
        }

        // #663: a pay-together transfer waiting for its confirm holds its bills.
        if (BillPayment::heldBillIds($bills->pluck('id')->all(), $locking) !== []) {
            throw ValidationException::withMessages(['bill' => __('messages.bill_together.waiting')]);
        }

        if ($bills->contains(fn (Transaction $bill) => $this->isInOpenSplit($bill, $locking))) {
            throw ValidationException::withMessages(['bill' => 'Tagihan ini sudah di-split. Batalkan split yang terbuka dulu.']);
        }

        self::refuseReceivedMoney($bills, $locking);
    }

    /**
     * A bill holding money received is paid from itself (#648): the ledger would move it off the 'split' method the
     * shift recap counts that money by.
     *
     * @param  Collection<int, Transaction>  $bills
     */
    public static function refuseReceivedMoney(Collection $bills, bool $locking): void
    {
        // A locking read when writing: a confirm may have recorded the money after this transaction's first read.
        $holder = TransactionTender::whereIn('transaction_id', $bills->pluck('id')->all())
            ->where('payment_status', TransactionTender::STATUS_PAID)
            ->when($locking, fn ($tenders) => $tenders->sharedLock())
            ->value('transaction_id');

        if ($holder !== null) {
            // Named: pay together picks several bills (#648 BR-4).
            throw ValidationException::withMessages(['bill' => __('messages.bill_split.has_received', ['invoice' => $bills->firstWhere('id', $holder)->invoice])]);
        }
    }

    /** A bill in at most one open split, found through the bills so a moved bill (#430) is still seen. */
    private function isInOpenSplit(Transaction $bill, bool $locking = false): bool
    {
        return BillSplit::openFor($bill->id, locking: $locking) !== null;
    }
}
