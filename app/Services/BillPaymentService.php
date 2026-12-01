<?php

namespace App\Services;

use App\Models\BillPayment;
use App\Models\BillPaymentAllocation;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\BillSplitPartItem;
use App\Models\BillSplitTransaction;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pays one part of an open split from the ledger (#427 decision 10): one method, the first payment wins (BR-4),
 * and the money is counted in the shift that took it. A bank transfer waits for its confirmation (#429); gateway
 * methods go to BillPaymentGatewayService.
 */
class BillPaymentService
{
    private const METHOD_REFUSED = 'Metode pembayaran ini tidak bisa dipakai untuk bagian split.';

    public function __construct(
        private readonly TransactionTenderService $tenderService,
        private readonly AuditLogService $auditLogService,
        private readonly CashierShiftService $cashierShiftService,
        private readonly BillSplitService $billSplitService,
    ) {}

    /**
     * Pay the open bills of several tables in one cash payment (#430, AC-14): one `bill_payment`, one allocation per
     * bill in id order, all or nothing.
     *
     * @param  Collection<int, DiningTable>  $tables  the anchor table and the chosen ones
     * @param  array<int, array<string, mixed>>  $tenderInput  exactly one tender: cash books now, a bank transfer waits
     *
     * @throws ValidationException when a bill cannot be paid or the amount changed; nothing is written then
     */
    public function payBills(Collection $tables, int $expectedTotal, array $tenderInput, User $cashier): BillPayment
    {
        return DB::transaction(function () use ($tables, $expectedTotal, $tenderInput, $cashier) {
            // The one lock order: the shift, then the orders, then the bills (sales), each newest first (#638).
            $shift = $this->cashierShiftService->requireActiveShiftForUser($cashier->id, lockForUpdate: true);
            // A locking read for the outlet, like BillSplitService::create: no plain read may fix the REPEATABLE READ
            // view before the bills lock, or owedTotal() and assertBillsPayable() would miss a payment made while we wait.
            $outletId = $shift->warehouse()->sharedLock()->value('outlet_id');

            $tableIds = $tables->pluck('id')->map(fn ($id) => (int) $id)->unique()->values();

            foreach ($tables as $table) {
                $tableOutletId = $table->area()->sharedLock()->value('outlet_id');
                if ($tableOutletId !== null && (int) $tableOutletId !== (int) $outletId) {
                    throw ValidationException::withMessages(['table' => 'Meja ini bukan milik outlet shift kasir.']);
                }
            }

            // Locking read (latest committed); table names come from $tables, so no eager load reads before the lock.
            $orders = DineOrder::query()
                ->whereIn('dine_table_id', $tableIds)
                ->whereIn('status', DineOrder::IN_PROGRESS)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get()
                ->sortBy('id')
                ->keyBy('transaction_id');

            // One id-ordered locking read for every selected table's open bills; the same scope as a table's bill page.
            $bills = $this->billSplitService->openBillsFor($tableIds)
                ->whereIn('transactions.id', $orders->keys()->filter())
                ->orderByDesc('transactions.id')
                ->lockForUpdate()
                ->get()
                ->sortBy('id') // locked newest first (#638); paid oldest first
                ->filter(fn (Transaction $bill) => $bill->owedTotal() > 0)
                ->values();

            // Membership re-checked on the locked rows: a plain subquery read on MySQL would use the older snapshot.
            foreach ($bills as $bill) {
                $order = $orders->get($bill->id);
                if (! $order || ! in_array($order->status, DineOrder::IN_PROGRESS, true)
                    || ! $tableIds->contains((int) $order->dine_table_id)) {
                    throw ValidationException::withMessages(['bill' => __('messages.bill_together.changed')]);
                }
            }

            // Keyed by transaction id: Eloquent's only() reindexes by the order's own key and would miss them.
            $billOrders = $orders->intersectByKeys(array_flip($bills->modelKeys()));

            $this->assertBillsPayable($bills, $billOrders, $tables);

            $tableCount = $billOrders->pluck('dine_table_id')->unique()->count();
            if ($bills->isEmpty() || $tableCount < 2) {
                throw ValidationException::withMessages(['bill' => __('messages.bill_together.empty')]);
            }

            $total = (int) $bills->sum(fn (Transaction $bill) => $bill->owedTotal());
            if ($total !== $expectedTotal) {
                throw ValidationException::withMessages(['expected_total' => __('messages.bill_together.total_changed')]);
            }

            // The outlet is read after the bills lock, for the same REPEATABLE READ reason as $outletId above.
            $tender = $this->togetherTender($tenderInput, $total, Outlet::find($outletId));
            $paid = $tender['method'] === TransactionTender::METHOD_CASH;

            $payment = BillPayment::create([
                'outlet_id' => $outletId,
                'cashier_shift_id' => $shift->id,
                'cashier_id' => $cashier->id,
                'amount' => $total,
                'method' => $tender['method'],
                'status' => $paid ? BillPayment::STATUS_PAID : BillPayment::STATUS_PENDING,
                'cash_received' => $tender['cash_received'],
                'change' => $tender['change'],
                'rounding' => $tender['rounding'],
                'bank_account_id' => $tender['bank_account_id'],
                'paid_at' => $paid ? now() : null,
            ]);

            $allocations = $this->allocate($payment, $bills, $orders);

            $this->auditLogService->log(
                event: $paid ? 'bill_payment.together_paid' : 'bill_payment.together_pending',
                module: 'transactions',
                auditable: $payment,
                description: $paid ? 'Tagihan beberapa meja dibayar bersama.' : 'Transfer bayar bersama menunggu konfirmasi.',
                meta: [
                    'payment_id' => $payment->id,
                    'method' => $payment->method,
                    'shift_id' => $shift->id,
                    'bills' => $allocations,
                ],
                actor: $cashier,
            );

            return $payment;
        }, 3);
    }

    /**
     * Confirm a pay-together transfer (#663): every bill it was recorded for is paid, counted in the confirming shift.
     * All or nothing, and only for the full amount, like a split part's transfer.
     *
     * @throws ValidationException when nothing waits, the amount is short or a bill changed; nothing is written then
     */
    public function confirmTogetherTransfer(BillPayment $payment, User $cashier, ?int $received = null): BillPayment
    {
        return DB::transaction(function () use ($payment, $cashier, $received) {
            [$shift, $bills, $row, $amounts] = $this->lockTogetherTransfer($payment, $cashier);

            if ($received !== null && $received !== (int) $row->amount) {
                throw ValidationException::withMessages(['received_amount' => __('messages.bill_together.full_amount')]);
            }

            foreach ($bills as $bill) {
                if ($bill->payment_status === 'paid' || $bill->wasRestocked(locking: true)
                    || $bill->owedTotal() !== (int) $amounts[$bill->id]) {
                    throw ValidationException::withMessages(['payment' => __('messages.bill_together.transfer_stale')]);
                }
            }

            // The row first: the bills' paid hook reads what is paid.
            $row->update(['status' => BillPayment::STATUS_PAID, 'paid_at' => now(), 'cashier_shift_id' => $shift->id, 'confirmed_at' => now(), 'confirmed_by' => $cashier->id]);
            $bills->each(fn (Transaction $bill) => $this->markBillPaid($bill));

            $this->auditLogService->log(event: 'bill_payment.transfer_confirmed', module: 'transactions', auditable: $row, description: 'Transfer bayar bersama dikonfirmasi.', meta: ['payment_id' => $row->id, 'bill_ids' => $bills->modelKeys(), 'amount' => $row->amount, 'shift_id' => $shift->id], actor: $cashier);

            return $row;
        }, 3);
    }

    /** Cancel an unconfirmed pay-together transfer (#663): the row fails and its bills are payable again. */
    public function cancelTogetherTransfer(BillPayment $payment, User $cashier): void
    {
        DB::transaction(function () use ($payment, $cashier) {
            [, $bills, $row] = $this->lockTogetherTransfer($payment, $cashier);

            $row->update(['status' => BillPayment::STATUS_FAILED, 'failure_reason' => BillPayment::FAILURE_CANCELLED]);

            $this->auditLogService->log(event: 'bill_payment.transfer_cancelled', module: 'transactions', auditable: $row, description: 'Transfer bayar bersama dibatalkan kasir.', meta: ['payment_id' => $row->id, 'bill_ids' => $bills->modelKeys(), 'amount' => $row->amount, 'cancelled_by' => $cashier->id, 'cancelled_at' => now()->toIso8601String()], actor: $cashier);
        }, 3);
    }

    /**
     * The one lock order (#638): the shift, the orders newest first, the bills newest first, then the payment row.
     * Returns the shift, the bills oldest first, the waiting row and its amount per bill id.
     *
     * @return array{0: CashierShift, 1: EloquentCollection<int, Transaction>, 2: BillPayment, 3: Collection<int, int>}
     *
     * @throws ValidationException when no transfer waits or the shift is at another outlet
     */
    private function lockTogetherTransfer(BillPayment $payment, User $cashier): array
    {
        $shift = $this->cashierShiftService->requireActiveShiftForUser($cashier->id, lockForUpdate: true);

        // A locking read: a plain one would fix the REPEATABLE READ view before the bills lock.
        $amounts = BillPaymentAllocation::where('bill_payment_id', $payment->id)->sharedLock()->pluck('amount', 'transaction_id');
        DineOrder::whereIn('transaction_id', $amounts->keys())->orderByDesc('id')->lockForUpdate()->get(['id']);
        $bills = Transaction::whereIn('id', $amounts->keys())->orderByDesc('id')->lockForUpdate()->get()->sortBy('id')->values();

        $row = BillPayment::whereKey($payment->id)
            ->whereNull('bill_split_part_id')
            ->where('method', TransactionTender::METHOD_BANK_TRANSFER)
            ->where('status', BillPayment::STATUS_PENDING)
            ->lockForUpdate()
            ->first()
            ?? throw ValidationException::withMessages(['payment' => __('messages.bill_together.no_transfer')]);

        if ($row->outlet_id !== null && (int) $row->outlet_id !== (int) $shift->warehouse()->value('outlet_id')) {
            throw ValidationException::withMessages(['shift' => 'Shift kasir harus berada di outlet yang sama dengan tagihan.']);
        }

        return [$shift, $bills, $row, $amounts];
    }

    /**
     * @param  array<int, array<string, mixed>>  $tenderInput  exactly one tender (decision 20)
     *
     * @throws ValidationException when the part is not unpaid or is held, the shift is not open, or the tender is refused
     */
    public function payPart(BillSplitPart $part, array $tenderInput, User $cashier): BillPayment
    {
        // Gateway methods take their own claim+charge path (#429); cash and bank transfer share the locked ledger path.
        if (in_array($this->methodOf($tenderInput), TransactionTenderService::GATEWAY_METHODS, true)) {
            $gateway = app(BillPaymentGatewayService::class);

            return $gateway->charge($gateway->claim($part, $tenderInput, $cashier));
        }

        return DB::transaction(function () use ($part, $tenderInput, $cashier) {
            // The one lock order: shift -> the split's bills, newest first (#638) -> the split and its parts (as cancel does).
            // Read the shift as an ACTIVE shift under the lock, so a close cannot race this payment into a closed recap.
            $shift = $this->cashierShiftService->requireActiveShiftForUser($cashier->id, lockForUpdate: true);

            // A locking read, not a plain pluck: a plain read here would fix the REPEATABLE READ read view before the
            // bills lock, so allocate()'s owedTotal() would miss a payment committed while this waited on that lock.
            $billIds = BillSplitTransaction::where('bill_split_id', $part->bill_split_id)->sharedLock()->pluck('transaction_id')->all();
            DineOrder::lockForBills($billIds); // before the bills (#664)
            $bills = Transaction::whereIn('id', $billIds)->orderByDesc('id')->lockForUpdate()->get()->sortBy('id')->values();

            $split = BillSplit::whereKey($part->bill_split_id)->lockForUpdate()->firstOrFail();
            $parts = $split->parts()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $part = $parts->get($part->id);

            // BR-4: the first payment wins. The lock above makes the second cashier see paid here.
            if (! $part || $part->status !== BillSplitPart::STATUS_UNPAID) {
                throw ValidationException::withMessages(['part' => 'Bagian ini sudah dibayar.']);
            }

            // AC-12: a live gateway charge holds the part against cash or transfer too.
            if ($live = $part->payments()->live()->first()) {
                throw ValidationException::withMessages(['part' => $live->waitingMessage()]);
            }

            $shift->load('warehouse');
            if ($split->outlet_id !== null && (int) $split->outlet_id !== (int) $shift->warehouse?->outlet_id) {
                throw ValidationException::withMessages(['shift' => 'Shift kasir harus berada di outlet yang sama dengan tagihan.']);
            }

            // Decision 23 already blocks guest pay; this is the defensive check the plan asks for.
            if ($bills->contains(fn (Transaction $bill) => $bill->isAwaitingGuestPayment())) {
                throw ValidationException::withMessages(['part' => 'Tamu sedang membayar online. Tunggu pembayarannya atau ambil alih pembayaran.']);
            }

            $tender = $this->tender($tenderInput, $part->amount, $shift->warehouse?->outlet);
            $isCash = $tender['method'] === TransactionTender::METHOD_CASH;
            // A transfer books at its confirm: refuse a stale split now, before the guest sends money.
            if (! $isCash && ! $this->allocatable($part, $split, $bills)) {
                throw ValidationException::withMessages(['part' => __('messages.dine_split.stale')]);
            }

            $payment = BillPayment::create([
                'outlet_id' => $split->outlet_id ?? $shift->warehouse?->outlet_id,
                'cashier_shift_id' => $shift->id,
                'cashier_id' => $cashier->id,
                'amount' => $part->amount,
                'method' => $tender['method'],
                'status' => $isCash ? BillPayment::STATUS_PAID : BillPayment::STATUS_PENDING,
                'cash_received' => $tender['cash_received'],
                'change' => $tender['change'],
                'rounding' => $tender['rounding'],
                'bank_account_id' => $tender['bank_account_id'],
                'bill_split_part_id' => $isCash ? null : $part->id,
                'paid_at' => $isCash ? now() : null,
            ]);

            // Cash books now; a bank transfer waits for its confirmation (#429 TC-12), so the part stays unpaid.
            if ($isCash) {
                $this->markPaid($payment, $part, $split, $bills, $cashier);
            }

            return $payment;
        });
    }

    /**
     * Book a paid row: allocate it to the bills, mark the part paid, complete the split, audit. Runs inside the
     * caller's locked transaction (the cash path, and #429's gateway webhook and transfer confirm). The caller passes
     * the models it already locked; a cash payment row has no bill_split_part_id (#427 links via the part).
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     */
    public function markPaid(BillPayment $payment, BillSplitPart $part, BillSplit $split, EloquentCollection $bills, ?User $actor, ?string $reference = null): void
    {
        // An item part is allocated by its own rows per sale, not by the bill-id waterfall (#428).
        if ($split->type === BillSplit::TYPE_ITEM) {
            $this->allocateByItems($payment, $bills, $part);
        } else {
            $this->allocate($payment, $bills);
        }

        $part->update(['status' => BillSplitPart::STATUS_PAID, 'bill_payment_id' => $payment->id]);

        $completed = $split->parts()->where('status', '!=', BillSplitPart::STATUS_PAID)->doesntExist();
        if ($completed) {
            // Every sale's rows were allocated in full, so its owed total must be 0 (#428 §7).
            if ($split->type === BillSplit::TYPE_ITEM) {
                foreach ($bills as $bill) {
                    if ($bill->owedTotal() !== 0) {
                        throw ValidationException::withMessages(['part' => __('messages.dine_split.stale')]);
                    }
                }
            }
            $split->update(['status' => BillSplit::STATUS_COMPLETED]);
        }

        $this->auditLogService->log(
            event: 'bill_split.part_paid',
            module: 'transactions',
            auditable: $part,
            description: "Bagian {$part->position} dari split {$split->id} dibayar.",
            meta: [
                'split_id' => $split->id,
                'part_id' => $part->id,
                'position' => $part->position,
                'amount' => $payment->amount,
                'method' => $payment->method,
                'bill_ids' => $bills->modelKeys(),
                'completed' => $completed,
                ...($reference !== null ? ['reference' => $reference] : []),
            ],
            actor: $actor,
        );
    }

    /**
     * Whether markPaid can book this part now. Reads only, so a webhook flags a stale part instead of throwing, and a
     * charge or transfer is refused before the guest pays.
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     */
    public function allocatable(BillSplitPart $part, BillSplit $split, EloquentCollection $bills): bool
    {
        if ($split->type !== BillSplit::TYPE_ITEM) {
            return (int) $bills->sum(fn (Transaction $bill) => $bill->owedTotal()) >= (int) $part->amount;
        }

        $allocations = $this->itemAllocations($part, $bills);
        if ($allocations === null) {
            return false;
        }

        $last = $split->parts()->where('status', '!=', BillSplitPart::STATUS_PAID)->whereKeyNot($part->id)->doesntExist();

        return ! $last || $bills->every(fn (Transaction $bill) => $bill->owedTotal() === ($allocations[$bill->id] ?? 0));
    }

    /**
     * An item part's allocation is the part's own rows grouped by sale (#428 §7), not the waterfall: each sale is
     * charged what its items in this part are worth. Null when the rows no longer fit the sales (a return, or a sale
     * paid another way).
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     * @return array<int, int>|null amount per sale id
     */
    private function itemAllocations(BillSplitPart $part, EloquentCollection $bills): ?array
    {
        $rows = BillSplitPartItem::query()
            ->join('transaction_details', 'transaction_details.id', '=', 'bill_split_part_items.transaction_detail_id')
            ->where('bill_split_part_items.bill_split_part_id', $part->id)
            ->get([
                'bill_split_part_items.amount',
                'bill_split_part_items.adjustment',
                'transaction_details.transaction_id',
            ]);

        $allocations = $rows
            ->groupBy('transaction_id')
            ->map(fn ($group) => (int) $group->sum(fn ($row) => (int) $row->amount + (int) $row->adjustment));

        if ((int) $allocations->sum() !== (int) $part->amount
            || $bills->contains(fn (Transaction $bill) => (int) ($allocations[$bill->id] ?? 0) > $bill->owedTotal())) {
            return null;
        }

        return $allocations->all();
    }

    /** The paid hook fires on this update: kitchen already took the order at accept, so it does not run twice. */
    private function markBillPaid(Transaction $bill): void
    {
        $bill->update([
            'payment_status' => 'paid',
            'payment_method' => Transaction::METHOD_BILL_SPLIT,
            'paid_at' => now(),
        ]);
    }

    /** @param  EloquentCollection<int, Transaction>  $bills */
    private function allocateByItems(BillPayment $payment, EloquentCollection $bills, BillSplitPart $part): void
    {
        // The check runs before any write: a stale split is refused whole.
        $allocations = $this->itemAllocations($part, $bills)
            ?? throw ValidationException::withMessages(['part' => __('messages.dine_split.stale')]);

        foreach ($bills as $bill) {
            $take = $allocations[$bill->id] ?? 0;
            if ($take < 1) {
                continue;
            }

            $owed = $bill->owedTotal();
            BillPaymentAllocation::create([
                'bill_payment_id' => $payment->id,
                'transaction_id' => $bill->id,
                'amount' => $take,
            ]);

            if ($take === $owed) {
                $this->markBillPaid($bill);
            }
        }
    }

    /**
     * Fill each bill's owed amount in id order, oldest first, until the part's amount is used (the locks go newest first).
     * A pending transfer writes its allocations but leaves the bills unpaid until it is confirmed.
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     * @param  Collection<int, DineOrder>|null  $orders  keyed by transaction id (for the audit's table ids)
     * @return array<int, array{table_id: int, transaction_id: int, amount: int}> the allocation rows, for the audit
     */
    private function allocate(BillPayment $payment, EloquentCollection $bills, ?Collection $orders = null): array
    {
        $orders ??= collect();

        $remaining = $payment->amount;
        $markPaid = $payment->status === BillPayment::STATUS_PAID;
        $written = [];

        foreach ($bills as $bill) {
            $owed = $bill->owedTotal();
            if ($owed < 1) {
                continue;
            }

            $take = min($remaining, $owed);
            BillPaymentAllocation::create([
                'bill_payment_id' => $payment->id,
                'transaction_id' => $bill->id,
                'amount' => $take,
            ]);
            $written[] = [
                'table_id' => (int) $orders->get($bill->id)?->dine_table_id,
                'transaction_id' => $bill->id,
                'amount' => $take,
            ];

            $remaining -= $take;

            if ($markPaid && $take === $owed) {
                $this->markBillPaid($bill);
            }

            if ($remaining === 0) {
                break;
            }
        }

        // The payment's amount always fits the bills' owed total; a gap means a concurrent change we must not swallow.
        if ($remaining > 0) {
            throw ValidationException::withMessages(['bill' => 'Jumlah pembayaran melebihi sisa tagihan.']);
        }

        return $written;
    }

    /**
     * Refusals across all locked bills: a guest's waiting charge, then an unconfirmed payment of ours, then an open split.
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     * @param  Collection<int, DineOrder>  $orders  keyed by transaction id
     */
    private function assertBillsPayable(EloquentCollection $bills, Collection $orders, Collection $tables): void
    {
        foreach ($bills as $bill) {
            if ($bill->isAwaitingGuestPayment()) {
                $tableId = $orders->get($bill->id)?->dine_table_id;
                throw ValidationException::withMessages(['bill' => __('messages.bill_together.guest', [
                    'table' => $tables->firstWhere('id', $tableId)->name ?? '-',
                ])]);
            }
        }

        if (BillPayment::heldBillIds($bills->modelKeys(), locking: true) !== []) {
            throw ValidationException::withMessages(['bill' => __('messages.bill_together.waiting')]);
        }

        foreach ($bills as $bill) {
            if ($bill->payment_status === 'pending' && ! $bill->tenders()->abandonedClaim()->exists()) {
                throw ValidationException::withMessages(['bill' => __('messages.bill_together.pending')]);
            }

            if (BillSplit::openFor($bill->id, locking: true) !== null) {
                throw ValidationException::withMessages(['bill' => __('messages.bill_together.split')]);
            }
        }

        BillSplitService::refuseReceivedMoney($bills, true);
    }

    /**
     * Exactly one tender for the whole union: cash, or a bank transfer to an outlet account (#663).
     *
     * @param  array<int, array<string, mixed>>  $input
     * @return array{method: string, cash_received: ?int, change: int, rounding: int, bank_account_id: ?int}
     */
    private function togetherTender(array $input, int $total, ?Outlet $outlet): array
    {
        if (count($input) !== 1) {
            throw ValidationException::withMessages(['tenders' => __('messages.bill_together.one_method')]);
        }

        $method = strtolower(trim((string) ($input[0]['method'] ?? '')));
        if (! in_array($method, [TransactionTender::METHOD_CASH, TransactionTender::METHOD_BANK_TRANSFER], true)) {
            throw ValidationException::withMessages(['tenders' => __('messages.bill_together.method')]);
        }

        $normalized = $this->tenderService->normalize($input, $total, allowEmpty: false, outlet: $outlet)[0];

        return [
            'method' => $normalized['method'],
            'cash_received' => $normalized['cash_received'],
            'change' => (int) $normalized['change'],
            'rounding' => (int) $normalized['rounding'],
            'bank_account_id' => $normalized['bank_account_id'],
        ];
    }

    /**
     * Exactly one tender (decision 20): cash books now, a bank transfer waits for its confirmation, and gateway methods
     * take their own path before this transaction. A part never goes on credit.
     *
     * @param  array<int, array<string, mixed>>  $input
     * @return array{method: string, cash_received: ?int, change: ?int, bank_account_id: ?int, rounding: int}
     */
    private function tender(array $input, int $amount, ?Outlet $outlet): array
    {
        if (count($input) !== 1) {
            throw ValidationException::withMessages(['tenders' => 'Satu metode pembayaran per bagian.']);
        }

        $method = strtolower(trim((string) ($input[0]['method'] ?? '')));

        if ($method === 'pay_later') {
            throw ValidationException::withMessages(['tenders' => 'Bagian split tidak bisa dijadikan piutang.']);
        }

        if (! in_array($method, [TransactionTender::METHOD_CASH, TransactionTender::METHOD_BANK_TRANSFER], true)) {
            throw ValidationException::withMessages(['tenders' => self::METHOD_REFUSED]);
        }

        $normalized = $this->tenderService->normalize($input, $amount, allowEmpty: false, outlet: $outlet);

        return [
            'method' => $normalized[0]['method'],
            'cash_received' => $normalized[0]['cash_received'],
            'change' => $normalized[0]['change'],
            'bank_account_id' => $normalized[0]['bank_account_id'] ?? null,
            'rounding' => (int) $normalized[0]['rounding'],
        ];
    }

    /** The single tender's method, lowercased, read before the transaction so a gateway method takes its own path. */
    private function methodOf(array $tenderInput): string
    {
        return strtolower(trim((string) ($tenderInput[0]['method'] ?? '')));
    }
}
