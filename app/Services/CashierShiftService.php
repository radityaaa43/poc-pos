<?php

namespace App\Services;

use App\Exceptions\ShiftCloseBlockedException;
use App\Models\AuditLog;
use App\Models\BillPayment;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\KitchenItem;
use App\Models\Outlet;
use App\Models\Receivable;
use App\Models\SalesReturn;
use App\Models\ShiftCashMovement;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use App\Support\CashRounding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashierShiftService
{
    /** A sale in one of these methods has taken nothing until it is paid: a single bank transfer counts like a gateway. */
    private const AWAITS_MONEY = [...TransactionTenderService::GATEWAY_METHODS, TransactionTender::METHOD_BANK_TRANSFER];

    public function __construct(
        private readonly OutletAccessService $outletAccessService,
        private readonly ShiftCloseBlockerService $blockerService,
        private readonly UnpaidSaleCancellationService $cancellationService,
        private readonly KitchenItemService $kitchenItemService,
        private readonly KitchenIntakeService $kitchenIntakeService,
        private readonly AuditLogService $auditLogService,
    ) {}

    public function getActiveShiftForUser(int $userId): ?CashierShift
    {
        return CashierShift::query()
            ->with(['user:id,name', 'openedBy:id,name'])
            ->open()
            ->where('user_id', $userId)
            ->latest('opened_at')
            ->first();
    }

    public function requireActiveShiftForUser(int $userId, bool $lockForUpdate = false): CashierShift
    {
        $query = CashierShift::query()
            ->open()
            ->where('user_id', $userId)
            ->latest('opened_at');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $shift = $query->first();

        if (! $shift) {
            throw ValidationException::withMessages([
                'shift' => 'Shift kasir belum dibuka.',
            ]);
        }

        return $shift;
    }

    public function openShift(User $cashier, User $actor, int $openingCash, ?string $notes = null, ?int $warehouseId = null): CashierShift
    {
        return DB::transaction(function () use ($cashier, $actor, $openingCash, $notes, $warehouseId) {
            // The cashier's row is the lock: two opens for one cashier take turns, so the second sees the first's shift.
            User::whereKey($cashier->id)->lockForUpdate()->first();

            $existing = CashierShift::query()
                ->open()
                ->where('user_id', $cashier->id)
                ->exists();

            if ($existing) {
                throw ValidationException::withMessages([
                    'opening_cash' => 'Kasir ini masih memiliki shift aktif.',
                ]);
            }

            return CashierShift::create([
                'user_id' => $cashier->id,
                'opened_by' => $actor->id,
                'opened_at' => now(),
                'opening_cash' => $openingCash,
                'expected_cash' => $openingCash,
                'notes' => $notes,
                'warehouse_id' => $warehouseId,
                'status' => CashierShift::STATUS_OPEN,
            ]);
        });
    }

    /**
     * Does a recap taken while a bill is unpaid already hold it? An unpaid bill (Belum Lunas), a sale that awaits money (a
     * gateway or a single bank transfer) or a pay-later sale without a receivable is left out, and a split sale counts only
     * the money received (calculateSummary), so once the money arrives after the shift closed, the closed recap lacks it and
     * the payment is flagged "paid after close". A credit sale (it has a receivable) or a cash sale was counted by its method.
     *
     * @param  string|null  $methodBefore  the payment_method before the payment, when the payment has already changed it
     */
    public static function countedInClosedRecap(Transaction $bill, ?string $methodBefore = null): bool
    {
        $method = $methodBefore ?? $bill->payment_method;

        if ($method === 'pay_later') {
            return $bill->receivable()->exists();
        }

        // A bill settled through the split ledger counts its bill_payments, never its own payment_method (decision 10).
        return ! in_array($method, [Transaction::METHOD_OPEN_BILL, 'split', Transaction::METHOD_BILL_SPLIT], true)
            && ! in_array($method, self::AWAITS_MONEY, true);
    }

    /**
     * The shift whose forced close booked this sale as a shortfall, if one did. A payment at the till moves the sale to
     * the paying shift while a transfer or gateway charge still waits, so the sale's own shift is open when the money
     * arrives: the booking is what says it is paid after a close (#396 TC-8). Covers every bill in the forced-close list,
     * dine-in included (#469); a credit sale is collected through its receivable and is not marked. A plain read: call it
     * after the caller's row locks.
     *
     * shortcut: the link is the invoice list of the forced close's audit entry, so a bill booked before #242 has none and
     * gets no mark; store the booking shift's id on the sale if that matters.
     */
    public static function forcedCloseThatBooked(Transaction $sale): ?CashierShift
    {
        if ($sale->receivable()->exists()) {
            return null;
        }

        $shiftId = AuditLog::query()
            ->where('module', 'cashier_shifts')
            ->where('event', 'cashier_shift.hold_overridden')
            ->whereJsonContains('meta->unpaid_bills', $sale->invoice)
            ->latest('id')
            ->value('auditable_id');

        return $shiftId ? CashierShift::find($shiftId) : null;
    }

    /** @param  array<int, int>  $bookedBillIds  unpaid bills a forced close books as a shortfall (see closeShift) */
    public function calculateSummary(CashierShift $shift, array $bookedBillIds = []): array
    {
        // A cancelled sale (expired, or unpaid at a shift close) is no sale: it leaves every total and the count.
        $transactions = Transaction::query()
            ->where('cashier_shift_id', $shift->id)
            ->notRestocked();

        $salesReturns = SalesReturn::query()
            ->where('cashier_shift_id', $shift->id)
            ->where('status', 'completed');

        // Cash already in the drawer counts, a sale whose discount still waits for approval included (#542 BR-5): its
        // money was taken at checkout, so leaving it out would show a false surplus at the force close that reads it.
        $cashSalesTotal = (int) (clone $transactions)
            ->where('payment_method', 'cash')
            ->whereIn('payment_status', ['paid', 'pending_approval'])
            ->sum('grand_total');

        // A split sale counts only the money received (#396): its paid cash tenders are in the drawer, its paid non-cash
        // tenders are non-cash sales, and its grand_total counts nowhere. Each tender counts in the shift that took it
        // (#530 BR-4): its own shift when another shift collected the rest, otherwise the sale's shift. The sale itself
        // and its count stay with its own shift.
        $splitTenders = TransactionTender::query()
            ->where('payment_status', TransactionTender::STATUS_PAID)
            ->whereHas('transaction', fn ($sale) => $sale->where('payment_method', 'split'))
            ->whereIn('transaction_id', Transaction::query()->notRestocked()->select('transactions.id'))
            ->where(fn ($tenders) => $tenders
                ->where('cashier_shift_id', $shift->id)
                ->orWhere(fn ($own) => $own->whereNull('cashier_shift_id')
                    ->whereHas('transaction', fn ($sale) => $sale->where('cashier_shift_id', $shift->id))));
        $paidTenders = TransactionTender::query()->where('payment_status', TransactionTender::STATUS_PAID);

        $cashSalesTotal += (int) (clone $splitTenders)->where('method', TransactionTender::METHOD_CASH)->sum('amount');

        // REQ-010: the rounding of every cash payment the shift took, from the same two sources as the cash it rounded.
        $cashRoundingTotal = (int) (clone $transactions)
            ->where('payment_method', 'cash')
            ->whereIn('payment_status', ['paid', 'pending_approval'])
            ->sum('cash_rounding');
        $cashRoundingTotal += (int) (clone $splitTenders)->where('method', TransactionTender::METHOD_CASH)->sum('rounding');

        // Only money received counts: an unpaid bill (Belum Lunas) has taken none yet, and a sale that awaits money (a
        // gateway or a single bank transfer) counts once it is paid (see countedInClosedRecap).
        $nonCashSales = (clone $transactions)
            ->whereNotIn('payment_method', ['cash', 'split', Transaction::METHOD_OPEN_BILL, Transaction::METHOD_BILL_SPLIT])
            ->where(fn ($sales) => $sales
                ->whereNotIn('payment_method', self::AWAITS_MONEY)
                ->orWhere('payment_status', 'paid'))
            // A pay-later sale without a receivable has taken nothing until it is paid; a credit sale counts at sale time.
            ->where(fn ($sales) => $sales
                ->where('payment_method', '!=', 'pay_later')
                ->orWhere('payment_status', 'paid')
                ->orWhereIn('transactions.id', Receivable::query()->select('transaction_id')));
        $nonCashSalesTotal = (int) (clone $nonCashSales)->whereKeyNot($bookedBillIds)->sum('grand_total');

        $nonCashSalesTotal += (int) (clone $splitTenders)->where('method', '!=', TransactionTender::METHOD_CASH)->sum('amount');

        // A booked bill is already a shortfall (BR-16): like a split, only the non-cash part it did receive counts here.
        // A split bill's tenders are counted above already, so they are not added twice.
        $nonCashSalesTotal += (int) (clone $paidTenders)
            ->where('method', '!=', TransactionTender::METHOD_CASH)
            ->whereIn('transaction_id', $bookedBillIds)
            ->whereHas('transaction', fn ($sale) => $sale->where('payment_method', '!=', 'split'))
            ->where(fn ($tenders) => $tenders->whereNull('cashier_shift_id')->orWhere('cashier_shift_id', $shift->id))
            ->sum('amount');

        // What a sale was never asked for is not money received, so it comes off the bucket the sale is counted in. Only an
        // open bill (pay-later or dine-in) or a retried payment is asked for less than its grand total. What a payment took
        // beyond what the sale owed after a return (overpaid_amount) is not a sale either: it is to be refunded (#444).
        $neverAsked = function ($sales) use ($bookedBillIds): int {
            $sales->whereKeyNot($bookedBillIds); // booked by a forced close: not counted above, so nothing to take off
            $overpaid = (int) (clone $sales)->sum('overpaid_amount');
            // A receipt above the ask (#507 BR-4) is asked-less too: it counts the grand total less the excess, so the
            // recap shows what was asked, not what the bank showed.
            $askedLater = $sales
                ->where(fn ($later) => $later->where('is_pay_later', true)->orWhere('payment_attempt', '>', 0)
                    ->orWhereHas('dineOrder')->orWhereNotNull('transfer_received_amount'))
                ->doesntHave('receivable');

            // A counter payment wrote tenders totalling what it asked, so a return completed later changes nothing here.
            $tenderedShort = (int) (clone $askedLater)->whereHas('tenders')->sum('grand_total')
                - (int) TransactionTender::query()->whereIn('transaction_id', (clone $askedLater)->select('id'))->sum('amount');

            // Without tenders (guest online, retry) a sale counts its total less the returns that refunded nothing: what it
            // owes. A payment of more, after a return made while it waited, is flagged and the excess stays out (#444).
            $unrefunded = SalesReturn::query()
                ->nothingRefunded()
                ->groupBy('transaction_id')
                ->selectRaw('transaction_id, sum(total_return_amount) as unrefunded_total');
            // Capped per sale: returns are priced before a bill discount, and a sale must not take off more than it added.
            $returnedShort = (int) (clone $askedLater)->doesntHave('tenders')
                ->joinSub($unrefunded, 'unrefunded', 'unrefunded.transaction_id', '=', 'transactions.id')
                ->sum(DB::raw('case when unrefunded_total > grand_total then grand_total else unrefunded_total end'));

            // Those sales already count only what they owe, so their excess is off with the returns.
            $overpaid -= (int) (clone $askedLater)->doesntHave('tenders')->sum('overpaid_amount');

            return $tenderedShort + $returnedShort + $overpaid;
        };

        $cashSalesTotal -= $neverAsked((clone $transactions)
            ->where('payment_method', 'cash')
            ->whereIn('payment_status', ['paid', 'pending_approval']));
        // The same sales as added above, so nothing comes off that never went in (no split, no unpaid pay later).
        $nonCashSalesTotal -= $neverAsked(clone $nonCashSales);

        // A split is counted by its paid tenders, not its grand total, so #464's overpaid part (a return recorded while a
        // transfer waited) is off here too; its cash part is cashExcess below.
        $nonCashSalesTotal -= (int) (clone $transactions)
            ->whereKeyNot($bookedBillIds)
            ->where('payment_method', 'split')
            ->sum('overpaid_amount');

        // A split's excess came off the non-cash sales above: its cash part (see cashExcess) is cash in the drawer.
        // One query per overpaid sale of the shift, a handful at most.
        $cashExcess = (int) (clone $transactions)
            ->whereKeyNot($bookedBillIds)
            ->where('overpaid_amount', '>', 0)
            ->get()
            ->sum(fn (Transaction $sale) => $sale->cashExcess());
        $cashSalesTotal -= $cashExcess;
        $nonCashSalesTotal += $cashExcess;

        // #427 decision 10: a bill settled through the ledger counts its payments once, in the shift that took them.
        // The bill_split sale itself is in neither transaction bucket above, so this adds no double count.
        $ledgerPayments = BillPayment::query()
            ->where('cashier_shift_id', $shift->id)
            ->where('status', BillPayment::STATUS_PAID);
        $cashSalesTotal += (int) (clone $ledgerPayments)->where('method', TransactionTender::METHOD_CASH)->sum('amount');
        $nonCashSalesTotal += (int) (clone $ledgerPayments)->where('method', '!=', TransactionTender::METHOD_CASH)->sum('amount');
        // REQ-010 (#427 T4b): a cash part taken through the ledger rounds at the till too; it is in the drawer.
        $cashRoundingTotal += (int) (clone $ledgerPayments)->where('method', TransactionTender::METHOD_CASH)->sum('rounding');

        $cashRefundTotal = (int) (clone $salesReturns)
            ->where('return_type', 'refund_cash')
            ->sum('refund_amount');

        $nonCashRefundTotal = (int) (clone $salesReturns)
            ->where('return_type', '!=', 'refund_cash')
            ->sum(DB::raw('COALESCE(credited_amount, 0)'));

        $transactionsCount = (int) (clone $transactions)->count();
        $salesReturnsCount = (int) (clone $salesReturns)->count();

        $cashInTotal = (int) $shift->cashMovements()
            ->where('type', ShiftCashMovement::TYPE_IN)
            ->sum('amount');
        $cashOutTotal = (int) $shift->cashMovements()
            ->where('type', ShiftCashMovement::TYPE_OUT)
            ->sum('amount');

        // Rounding is real money in the drawer (it is never refunded): it moves the expected cash, never the sale value.
        $expectedCash = (int) $shift->opening_cash + $cashSalesTotal - $cashRefundTotal + $cashInTotal - $cashOutTotal + $cashRoundingTotal;

        return [
            'cash_sales_total' => $cashSalesTotal,
            'non_cash_sales_total' => $nonCashSalesTotal,
            'cash_rounding_total' => $cashRoundingTotal,
            'cash_refund_total' => $cashRefundTotal,
            'non_cash_refund_total' => $nonCashRefundTotal,
            'cash_in_total' => $cashInTotal,
            'cash_out_total' => $cashOutTotal,
            'transactions_count' => $transactionsCount,
            'sales_returns_count' => $salesReturnsCount,
            'expected_cash' => $expectedCash,
        ];
    }

    public function recordCashMovement(CashierShift $shift, User $actor, string $type, int $amount, ?string $note = null): ShiftCashMovement
    {
        if (! $shift->isOpen()) {
            throw ValidationException::withMessages([
                'shift' => 'Shift sudah ditutup, tidak dapat mencatat pergerakan kas.',
            ]);
        }

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Nominal harus lebih besar dari nol.',
            ]);
        }

        if (! in_array($type, [ShiftCashMovement::TYPE_IN, ShiftCashMovement::TYPE_OUT], true)) {
            throw ValidationException::withMessages([
                'type' => 'Tipe pergerakan kas tidak valid.',
            ]);
        }

        return DB::transaction(function () use ($shift, $actor, $type, $amount, $note) {
            // closeShift locks the same row, so a movement lands before the close sums the drawer or is refused after it.
            if (! CashierShift::query()->lockForUpdate()->findOrFail($shift->id)->isOpen()) {
                throw ValidationException::withMessages([
                    'shift' => 'Shift sudah ditutup, tidak dapat mencatat pergerakan kas.',
                ]);
            }

            return ShiftCashMovement::create([
                'cashier_shift_id' => $shift->id,
                'type' => $type,
                'amount' => $amount,
                'note' => $note,
                'user_id' => $actor->id,
            ]);
        });
    }

    public function closeShift(
        CashierShift $shift,
        User $actor,
        int $actualCash,
        ?string $closeNotes = null,
        bool $forceClose = false,
        ?bool $overrideHold = null
    ): CashierShift {
        // Closing someone else's shift is a force close; overriding what holds it must still be asked for.
        $overrideHold ??= $forceClose;

        if (! $shift->isOpen()) {
            throw ValidationException::withMessages([
                'shift' => 'Shift yang sudah ditutup tidak dapat diubah.',
            ]);
        }

        // Outside the transaction, so a refused close keeps what it took in and the page lists it. A sale that cannot be
        // taken in is reported and left to the recovery command: it never blocks a close.
        $unrecoverable = $this->missedSales($shift)->reject(fn (Transaction $sale) => rescue(function () use ($sale) {
            $this->kitchenIntakeService->recover($sale);

            return true;
        }, false))->modelKeys();

        // Read before the transaction on purpose: a plain read inside it would fix MySQL's snapshot before the rows are locked.
        $saleIds = Transaction::where('cashier_shift_id', $shift->id)->pluck('id');

        return DB::transaction(function () use ($shift, $actor, $actualCash, $closeNotes, $forceClose, $overrideHold, $saleIds, $unrecoverable) {
            $lockedShift = CashierShift::query()->lockForUpdate()->findOrFail($shift->id);

            if (! $lockedShift->isOpen()) {
                throw ValidationException::withMessages([
                    'shift' => 'Shift yang sudah ditutup tidak dapat diubah.',
                ]);
            }

            $this->lockOrders($lockedShift, $saleIds);

            // A checkout this close just waited for may not have reached the kitchen yet: its food holds the close too.
            $this->missedSales($lockedShift)->except($unrecoverable)
                ->each(fn (Transaction $sale) => $this->kitchenIntakeService->recover($sale));

            $blockers = $this->blockerService->blockersFor($lockedShift);
            // #542: a sale whose discount still waits for approval is not final, so it holds the close like the rest.
            $held = $blockers['items']->isNotEmpty() || $blockers['bills']->isNotEmpty() || $blockers['splits']->isNotEmpty()
                || $blockers['discounts']->isNotEmpty() || $blockers['transfers']->isNotEmpty();

            // AC-12: a held shift closes only by force, and then only with a note (AC-13).
            if ($held && ! $overrideHold) {
                throw ShiftCloseBlockedException::withBlockers($this->blockerService->rows($blockers));
            }

            if ($held && mb_strlen(trim((string) $closeNotes)) < 3) {
                throw ValidationException::withMessages([
                    'close_notes' => 'Catatan wajib diisi (minimal 3 huruf) untuk menutup paksa shift yang tertahan.',
                ]);
            }

            $cancelled = $this->cancelUnpaidPayNowSales($lockedShift, $actor);
            // Resolved here: the approval service checks out through this one.
            app(CreditApprovalService::class)->cancelForShift($lockedShift, $actor);

            // #242: the amount the shift is short is what the bill still owes after any paid parts, not its grand total.
            $unpaidBillsTotal = (int) $blockers['bills']->sum(fn (Transaction $bill) => $bill->owedTotal());
            $this->kitchenItemService->markNotCollected($blockers['items']);

            $summary = $this->calculateSummary($lockedShift, $blockers['bills']->modelKeys());
            // BR-9: the booked bills are money the shift should have and does not.
            $cashDifference = $actualCash - $summary['expected_cash'] - $unpaidBillsTotal;

            if ($held) {
                $this->auditLogService->log(
                    event: 'cashier_shift.hold_overridden',
                    module: 'cashier_shifts',
                    auditable: $lockedShift,
                    description: 'Shift ditutup paksa dengan item belum diserahkan, tagihan atau split belum lunas.',
                    meta: [
                        'note' => trim((string) $closeNotes),
                        'not_collected_item_ids' => $blockers['items']->modelKeys(),
                        'unpaid_bills' => $blockers['bills']->pluck('invoice')->all(),
                        'unpaid_bills_total' => $unpaidBillsTotal,
                        // Left payable and never booked as a shortfall: the unpaid part of a split is not cash (#396).
                        'partly_paid_splits' => $blockers['splits']->toBase()
                            ->map(fn (Transaction $sale) => ['invoice' => $sale->invoice, 'owed' => $sale->unpaidAmount()])
                            ->all(),
                        // Left pending, and its cash may already be in the drawer: listed so the manager can reconcile (#542).
                        'pending_discounts' => $blockers['discounts']->toBase()
                            ->map(fn (Transaction $sale) => ['invoice' => $sale->invoice, 'discount' => (int) $sale->discount])
                            ->all(),
                        // Left pending: confirming it later counts the money in the confirming shift (#429 BR-3).
                        'pending_transfers' => $blockers['transfers']->toBase()
                            ->map(fn (BillPayment $payment) => ['bill_payment_id' => $payment->id, 'amount' => $payment->amount])
                            ->all(),
                        'cancelled_pay_now' => $cancelled,
                    ],
                    actor: $actor,
                );
            }

            $lockedShift->update([
                'unpaid_bills_total' => $unpaidBillsTotal,
                'actual_cash' => $actualCash,
                'expected_cash' => $summary['expected_cash'],
                'cash_sales_total' => $summary['cash_sales_total'],
                'non_cash_sales_total' => $summary['non_cash_sales_total'],
                'cash_refund_total' => $summary['cash_refund_total'],
                'non_cash_refund_total' => $summary['non_cash_refund_total'],
                'cash_rounding_total' => $summary['cash_rounding_total'],
                'transactions_count' => $summary['transactions_count'],
                'sales_returns_count' => $summary['sales_returns_count'],
                'cash_difference' => $cashDifference,
                'closed_at' => now(),
                'closed_by' => $actor->id,
                'close_notes' => $closeNotes,
                'status' => $forceClose
                    ? CashierShift::STATUS_FORCE_CLOSED
                    : CashierShift::STATUS_CLOSED,
            ]);

            return $lockedShift->fresh(['user:id,name', 'openedBy:id,name', 'closedBy:id,name']);
        }, 3); // retried on a deadlock; nothing leaves the database inside
    }

    /**
     * Every writer takes these in one order (kitchen step, dine payment, webhook, return completion): shift, kitchen
     * items, dine orders, sales. Locking reads only, so every plain read after them sees the latest committed rows.
     *
     * shortcut: a sale committed between reading $saleIds and the shift lock has its kitchen rows locked after the
     * sale; the close's deadlock retry covers it.
     *
     * @param  Collection<int, int>  $saleIds
     */
    private function lockOrders(CashierShift $shift, Collection $saleIds): void
    {
        $lockKitchen = function (Collection $ids): void {
            KitchenItem::whereIn('transaction_id', $ids)->lockForUpdate()->get(['id']);
            DineOrder::whereIn('transaction_id', $ids)->orderByDesc('id')->lockForUpdate()->get(['id']);
        };
        $lockKitchen($saleIds);
        // A late arrival's rows are locked too, or a kitchen tap on it could be overwritten with "not collected".
        $locked = Transaction::where('cashier_shift_id', $shift->id)->orderByDesc('id')->lockForUpdate()->pluck('id');
        $late = $locked->diff($saleIds);
        if ($late->isNotEmpty()) {
            $lockKitchen($late);
        }
    }

    /** @return EloquentCollection<int, Transaction> the shift's recent sales that never reached the kitchen */
    private function missedSales(CashierShift $shift): EloquentCollection
    {
        [$payNow, $payLater] = array_map(
            fn (Builder $missed) => $missed->where('cashier_shift_id', $shift->id)->get(),
            $this->kitchenIntakeService->missedSales(),
        );

        return $payNow->concat($payLater);
    }

    /**
     * AC-20: the shift's Bayar sekarang sales nobody paid are cancelled, restocked and audited. Call inside the close's
     * DB::transaction.
     *
     * @return array<int, string> the cancelled invoices
     */
    private function cancelUnpaidPayNowSales(CashierShift $shift, User $actor): array
    {
        $cancelled = [];

        // The close holds every sale of the shift locked, so these checks cannot go stale.
        foreach (Transaction::query()->unpaidPayNow()->where('cashier_shift_id', $shift->id)->orderBy('id')->get() as $sale) {
            $this->cancellationService->cancel(
                $sale,
                "Dibatalkan saat shift ditutup {$sale->invoice}",
                'Dibatalkan otomatis: belum dibayar saat shift ditutup.',
            );
            $sale->tenders()
                ->where('payment_status', TransactionTender::STATUS_PENDING)
                ->update(['payment_status' => TransactionTender::STATUS_FAILED]);

            $this->auditLogService->log(
                event: 'transaction.cancelled_on_shift_close',
                module: 'transactions',
                auditable: $sale,
                description: 'Pesanan Bayar sekarang dibatalkan otomatis saat shift ditutup.',
                meta: ['cashier_shift_id' => $shift->id, 'invoice' => $sale->invoice],
                actor: $actor,
            );

            $cancelled[] = $sale->invoice;
        }

        return $cancelled;
    }

    public function summarizeForDisplay(?CashierShift $shift): ?array
    {
        if (! $shift) {
            return null;
        }

        $summary = $this->calculateSummary($shift);

        return [
            'id' => $shift->id,
            'status' => $shift->status,
            'opening_cash' => (int) $shift->opening_cash,
            'opened_at' => optional($shift->opened_at)?->toISOString(),
            'notes' => $shift->notes,
            'warehouse' => $shift->warehouse ? [
                'id' => $shift->warehouse->id,
                'code' => $shift->warehouse->code,
                'name' => $shift->warehouse->name,
            ] : null,
            'user' => $shift->user ? [
                'id' => $shift->user->id,
                'name' => $shift->user->name,
            ] : null,
            ...$summary,
            // The POS page rounds the cash due with the shift's outlet unit (REQ-010).
            'cash_rounding_unit' => CashRounding::unitFor($shift->warehouse?->outlet),
        ];
    }

    public function visibleToUser(Builder $query, User $user): Builder
    {
        if ($user->isSuperAdmin()) {
            return $query;
        }

        if ($user->can('cashier-shifts-force-close')) {
            if (Outlet::active()->count() <= 1) {
                return $query;
            }

            $warehouseIds = $this->outletAccessService->warehousesFor($user)->pluck('id')->all();

            return $query->where(function (Builder $query) use ($user, $warehouseIds) {
                $query->where('user_id', $user->id);
                if ($warehouseIds !== []) {
                    $query->orWhereIn('warehouse_id', $warehouseIds);
                }
            });
        }

        return $query->where('user_id', $user->id);
    }
}
