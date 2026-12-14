<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use App\Support\CashRounding;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TransactionTenderService
{
    public const METHODS = [
        TransactionTender::METHOD_CASH,
        TransactionTender::METHOD_BANK_TRANSFER,
        TransactionTender::METHOD_MIDTRANS,
        TransactionTender::METHOD_XENDIT,
        TransactionTender::METHOD_QRIS,
    ];

    public const GATEWAY_METHODS = [
        TransactionTender::METHOD_MIDTRANS,
        TransactionTender::METHOD_XENDIT,
        TransactionTender::METHOD_QRIS,
    ];

    public function __construct(private readonly PaymentSetting $paymentSetting) {}

    /**
     * @param  array<int, array<string, mixed>>  $input
     * @param  array<int, array<string, mixed>>  $normalized
     */
    public function normalize(array $input, int $grandTotal, bool $allowEmpty = true, ?Outlet $outlet = null): array
    {
        if (empty($input)) {
            if ($allowEmpty) {
                return [];
            }

            throw ValidationException::withMessages([
                'tenders' => 'Metode pembayaran wajib diisi.',
            ]);
        }

        if (count($input) > 2) {
            throw ValidationException::withMessages([
                'tenders' => 'Maksimal dua metode pembayaran diperbolehkan.',
            ]);
        }

        $normalized = [];
        $gatewayCount = 0;
        $bankTransferCount = 0;

        foreach (array_values($input) as $index => $tender) {
            $method = strtolower(trim((string) ($tender['method'] ?? '')));

            if (! in_array($method, self::METHODS, true)) {
                throw ValidationException::withMessages([
                    "tenders.{$index}.method" => 'Metode pembayaran tidak valid.',
                ]);
            }

            if (in_array($method, self::GATEWAY_METHODS, true)) {
                $gatewayCount++;
            }

            if ($method === TransactionTender::METHOD_BANK_TRANSFER) {
                $bankTransferCount++;
            }

            $amount = (int) ($tender['amount'] ?? 0);

            if ($amount < 1) {
                throw ValidationException::withMessages([
                    "tenders.{$index}.amount" => 'Nominal pembayaran harus lebih besar dari nol.',
                ]);
            }

            $cashReceived = null;
            $change = 0;
            $rounding = 0;

            if ($method === TransactionTender::METHOD_CASH) {
                // REQ-010: the cash due is the nearest 100 or 500 (half up); the tender's amount stays the sale value.
                $rounding = CashRounding::adjustment($amount, CashRounding::unitFor($outlet));
                $cashReceived = isset($tender['cash_received'])
                    ? max(0, (int) $tender['cash_received'])
                    : $amount + $rounding;

                if ($cashReceived < $amount + $rounding) {
                    throw ValidationException::withMessages([
                        "tenders.{$index}.cash_received" => 'Uang tunai kurang dari nominal tender.',
                    ]);
                }

                $change = $cashReceived - $amount - $rounding;
            } elseif (isset($tender['cash_received']) && (int) $tender['cash_received'] > 0) {
                throw ValidationException::withMessages([
                    "tenders.{$index}.cash_received" => 'Uang diterima hanya berlaku untuk pembayaran tunai.',
                ]);
            }

            $bankAccountId = null;

            if ($method === TransactionTender::METHOD_BANK_TRANSFER) {
                $bankAccountId = $tender['bank_account_id'] ?? null;

                $account = $bankAccountId
                    ? BankAccount::where('id', $bankAccountId)->active()->forOutlet($outlet)->first()
                    : null;

                if (! $account) {
                    throw ValidationException::withMessages([
                        "tenders.{$index}.bank_account_id" => 'Rekening tujuan transfer wajib dipilih.',
                    ]);
                }

                $bankAccountId = $account->id;
            }

            $normalized[] = [
                'method' => $method,
                'amount' => $amount,
                'cash_received' => $cashReceived,
                'change' => $change,
                'rounding' => $rounding,
                'bank_account_id' => $bankAccountId,
                // A transfer waits for a user to confirm it (see confirmTransfer), like a single transfer.
                'payment_status' => $method === TransactionTender::METHOD_CASH
                    ? TransactionTender::STATUS_PAID
                    : TransactionTender::STATUS_PENDING,
            ];
        }

        if ($gatewayCount > 1) {
            throw ValidationException::withMessages([
                'tenders' => 'Hanya satu pembayaran gateway yang diperbolehkan per transaksi.',
            ]);
        }

        if ($bankTransferCount > 1) {
            throw ValidationException::withMessages([
                'tenders' => 'Hanya satu transfer bank yang diperbolehkan per transaksi.',
            ]);
        }

        $total = array_sum(array_column($normalized, 'amount'));

        if ($total !== $grandTotal) {
            throw ValidationException::withMessages([
                'tenders' => 'Jumlah pembayaran harus sama dengan total transaksi.',
            ]);
        }

        foreach ($normalized as $tender) {
            if (in_array($tender['method'], self::GATEWAY_METHODS, true)) {
                $gateway = $tender['method'] === TransactionTender::METHOD_QRIS
                     ? $this->resolveQrisGateway($outlet)
                    : $tender['method'];

                if (! $gateway || ! $this->setting($outlet)->isGatewayReady($gateway)) {
                    throw ValidationException::withMessages([
                        'tenders' => 'Gateway pembayaran belum dikonfigurasi.',
                    ]);
                }
            }
        }

        return $normalized;
    }

    /**
     * Aggregate tender statuses into a parent transaction status.
     *
     * @param  iterable<App\Models\TransactionTender>  $tenders
     */
    public function aggregateStatus(iterable $tenders): string
    {
        $statuses = [];

        foreach ($tenders as $tender) {
            $statuses[] = is_array($tender)
                ? ($tender['payment_status'] ?? null)
                : $tender->payment_status;
        }

        if (in_array(TransactionTender::STATUS_FAILED, $statuses, true)) {
            return 'failed';
        }

        if (in_array(TransactionTender::STATUS_PENDING, $statuses, true)) {
            return 'pending';
        }

        return 'paid';
    }

    /**
     * The one short-receipt rule (#507): paid tenders below what the sale owes after its returns mean it is not paid.
     * Used by a transfer confirm and by the gateway webhook, so neither can settle a sale on a partial amount.
     *
     * @param  Collection<int, TransactionTender>  $tenders
     */
    public function statusWithShortRule(Transaction $bill, Collection $tenders, string $status): string
    {
        if ($status !== 'paid' || $tenders->isEmpty()) {
            return $status;
        }

        // Both callers persist the tenders first, so owedTotal() (unpaidAmount minus paid allocations) is exactly what
        // is still owed after this money: anything left means the receipt was short.
        return $bill->owedTotal() > 0 ? 'unpaid' : $status;
    }

    /** The account a transfer confirm must show: the sale's, else the pending transfer tender's (a split keeps it there). */
    public function bankAccountIdFor(Transaction $transaction): ?int
    {
        return $transaction->bank_account_id
            ?: $transaction->tenders()
                ->where('method', TransactionTender::METHOD_BANK_TRANSFER)
                ->where('payment_status', TransactionTender::STATUS_PENDING)
                ->value('bank_account_id');
    }

    public function hasTransfer(Transaction $transaction): bool
    {
        return $transaction->payment_method === TransactionTender::METHOD_BANK_TRANSFER
            || $transaction->tenders()->where('method', TransactionTender::METHOD_BANK_TRANSFER)->exists();
    }

    /** Whether a bank transfer can be confirmed: a pending/pending_approval sale, or an unpaid one the denied discount
     *  left with a pending transfer tender (BR-5, #507). A QRIS check is not a transfer. The controller guard;
     *  confirmTransfer() re-checks under the lock. */
    public function canConfirmTransfer(Transaction $transaction): bool
    {
        return $this->canConfirmTransferWith(
            $transaction,
            $this->hasTransfer($transaction),
            $this->hasPendingTransfer($transaction),
        );
    }

    /**
     * The same guard for a whole page, in two queries: which of these sales can have a transfer confirmed. A list page
     * that computed it per row would query the tenders once for each row (#507).
     *
     * @param  iterable<int>  $ids
     * @return array<int, bool>
     */
    public function confirmableTransferIds(iterable $ids): array
    {
        $ids = collect($ids)->all();
        $tenders = TransactionTender::whereIn('transaction_id', $ids)
            ->where('method', TransactionTender::METHOD_BANK_TRANSFER)
            ->get(['transaction_id', 'payment_status'])
            ->groupBy('transaction_id');

        $confirmable = [];
        foreach (Transaction::whereIn('id', $ids)->get(['id', 'payment_status', 'payment_method', 'discount_approval_status']) as $sale) {
            $mine = $tenders->get($sale->id, collect());
            $confirmable[$sale->id] = $this->canConfirmTransferWith(
                $sale,
                $sale->payment_method === TransactionTender::METHOD_BANK_TRANSFER || $mine->isNotEmpty(),
                $mine->contains(fn (TransactionTender $tender) => $tender->payment_status === TransactionTender::STATUS_PENDING),
            );
        }

        return $confirmable;
    }

    /** The same rule with the transfer facts already read: a list page prefetches them for its whole page (#507). */
    public function canConfirmTransferWith(Transaction $transaction, bool $hasTransfer, bool $hasPendingTransfer): bool
    {
        // A single-method transfer checkout writes no tender row; a denied discount leaves it unpaid. The confirm then
        // records the received amount on the sale itself, with no tender to update (BR-5).
        $deniedNoTender = $transaction->payment_status === 'unpaid'
            && $transaction->payment_method === TransactionTender::METHOD_BANK_TRANSFER
            && $transaction->discount_approval_status === 'denied';

        return ($hasTransfer || $deniedNoTender)
            && (in_array($transaction->payment_status, ['pending', 'pending_approval'], true)
                || ($transaction->payment_status === 'unpaid' && ($hasPendingTransfer || $deniedNoTender)));
    }

    /** What the confirm dialog asks: the pending transfer's amount, else what the sale still owes (#507). */
    public function transferDue(Transaction $transaction): int
    {
        $pending = $transaction->tenders()
            ->where('method', TransactionTender::METHOD_BANK_TRANSFER)
            ->where('payment_status', TransactionTender::STATUS_PENDING)
            ->value('amount');

        return (int) ($pending ?? $transaction->amountDue());
    }

    public function hasPendingTransfer(Transaction $transaction): bool
    {
        return $transaction->tenders()
            ->where('method', TransactionTender::METHOD_BANK_TRANSFER)
            ->where('payment_status', TransactionTender::STATUS_PENDING)
            ->exists();
    }

    /**
     * A transfer receipt below this is a part payment, measured against what the sale owes, not the ask (#646): after a
     * return, a receipt between the two is an excess. A split's transfer part is short only below its own ask too
     * (#647): another part may still wait. The confirm dialog warns with the same figure.
     */
    public function shortBelow(Transaction $transaction, ?int $asked = null): int
    {
        $owed = $transaction->owedAfterReturns()
            - (int) $transaction->tenders()->where('payment_status', TransactionTender::STATUS_PAID)->sum('amount')
            - $transaction->paidAllocationsTotal();

        return $transaction->payment_method === TransactionTender::METHOD_BANK_TRANSFER
            ? $owed
            : min($asked ?? $this->transferDue($transaction), $owed);
    }

    /**
     * Mark the transfer tender paid, then store and return the sale's new status: a split sale with another pending
     * tender (a gateway) stays pending. Under the sale's row lock, because a shift close, the expiry command or a return
     * may have changed it since the page was read. Locks as lockTransferSale() orders them. A receipt below what a
     * sale or bill owes is recorded as a part payment, a split (#646, #648); one waiting for a discount approval is
     * refused.
     */
    public function confirmTransfer(Transaction $transaction, mixed $receivedAmount = null, ?User $actor = null): string
    {
        // The dialog's Jumlah diterima (web and API): one validation for both. Missing or blank keeps today's
        // behaviour; 0 is refused by min:1, like any other amount that is not a whole rupiah of at least 1.
        if (in_array($receivedAmount, [null, ''], true)) {
            $receivedAmount = null;
        } else {
            $wording = __('messages.transactions.received_at_least_one');
            $receivedAmount = (int) Validator::make(['received_amount' => $receivedAmount], [
                'received_amount' => ['required', 'integer', 'min:1'],
            ], ['received_amount.integer' => $wording, 'received_amount.min' => $wording])->validate()['received_amount'];
        }

        // The shifts whose recaps this confirmation may change: the sale's, the one that took a transfer part (#552)
        // and the confirming cashier's open one, where a short receipt for a closed shift is booked (#646).
        $actorShiftId = $actor ? app(CashierShiftService::class)->getActiveShiftForUser($actor->id)?->id : null;
        $shiftIds = collect($this->shiftIdsFor($transaction, TransactionTender::METHOD_BANK_TRANSFER))
            ->push($actorShiftId)->filter()->unique()->sort()->values()->all();

        return DB::transaction(function () use ($transaction, $receivedAmount, $shiftIds, $actorShiftId) {
            $bill = $this->lockTransferSale($transaction, $shiftIds);

            // A denied discount leaves the sale unpaid with its transfer tender pending; that can still be confirmed
            // with Jumlah diterima (business BR-5, #507 TC-4). A sale that moved to another shift meanwhile is refused
            // too: that shift is not the one locked.
            if (! $this->canConfirmTransfer($bill) || $bill->cashier_shift_id !== $transaction->cashier_shift_id) {
                throw ValidationException::withMessages(['payment' => 'Status transaksi tidak dapat dikonfirmasi saat ini.']);
            }

            // A receipt below the ask is a part payment (#646, #648). A sale that cannot take one records nothing: its
            // discount still waits, so what it owes may change.
            $asked = $this->transferDue($bill);
            $takesShort = $this->takesShortReceipt($bill);
            if ($receivedAmount !== null && $receivedAmount < $asked && ! $takesShort) {
                throw ValidationException::withMessages(['received_amount' => $bill->payment_status === 'pending_approval'
                    ? 'Diskon penjualan ini masih menunggu persetujuan.'
                    : 'Status transaksi tidak dapat dikonfirmasi saat ini.']);
            }

            // A pending transfer that carries a shift not locked above means the set changed before the lock: refuse, as a
            // moved sale is refused. #530 BR-5 refuses a rest over a pending transfer, so this cannot happen in practice.
            $stamped = $bill->tenders()->where('method', TransactionTender::METHOD_BANK_TRANSFER)
                ->where('payment_status', TransactionTender::STATUS_PENDING)
                ->pluck('cashier_shift_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();

            if (array_diff($stamped, $shiftIds) !== []) {
                throw ValidationException::withMessages(['payment' => 'Status transaksi tidak dapat dikonfirmasi saat ini.']);
            }

            // A short receipt's money belongs to one shift's recap.
            $short = $takesShort && $receivedAmount !== null && $receivedAmount < $this->shortBelow($bill, $asked);
            $shortShiftId = $short
                ? $this->shortReceiptShiftId($bill, reset($stamped) ?: $bill->cashier_shift_id, $actorShiftId, $shiftIds)
                : null;

            // What this confirmation collects, read before it does: what the sale was asked (a return recorded while it
            // waited changes nothing, #405) less the parts already received.
            $owed = max(0, $transaction->amountDue()
                - (int) $transaction->tenders()->where('payment_status', TransactionTender::STATUS_PAID)->sum('amount'));

            // Only the ones still waiting: a transfer already paid keeps the stamp it got when the money arrived. When
            // the cashier recorded what the bank showed, that is the tender's amount (#507).
            $tenderUpdate = ['payment_status' => TransactionTender::STATUS_PAID, 'paid_at' => now()];
            if ($receivedAmount !== null) {
                $tenderUpdate['amount'] = $receivedAmount;
            }
            if ($short) {
                $tenderUpdate['cashier_shift_id'] = $shortShiftId;
            }
            $updated = $transaction->tenders()
                ->where('method', TransactionTender::METHOD_BANK_TRANSFER)
                ->where('payment_status', TransactionTender::STATUS_PENDING)
                ->update($tenderUpdate);

            // A single-method checkout wrote no tender: the money received becomes one, as a denied discount's does (#509).
            if ($short && $updated === 0) {
                $transaction->tenders()->create($tenderUpdate + [
                    'method' => TransactionTender::METHOD_BANK_TRANSFER,
                    'bank_account_id' => $bill->bank_account_id,
                ]);
            }

            $tenders = $transaction->tenders()->get();
            $newStatus = $tenders->isEmpty() ? 'paid' : $this->aggregateStatus($tenders);

            // A short receipt leaves the sale owing the difference: it is not paid, and collect-rest takes the rest.
            // Only a confirm that recorded money (tenders exist) can be short; one without an amount keeps #444.
            $newStatus = $this->statusWithShortRule($bill, $tenders, $newStatus);

            // What the bank actually showed (#507): stored as given; null keeps #444's inference for older clients.
            $received = $receivedAmount;

            // A plain read after the sale's lock: a close that held the sale has committed and is seen; one still waiting
            // for it counts this payment in its recap ($owed is what this confirmation collects). The shift that took the
            // transfer part owns the mark when it is closed (#552): the sale's shift is only the fallback for an
            // unstamped tender.
            $this->flagPaidAfterClose(
                $transaction,
                $this->closedShiftOf($transaction->tenders()->where('method', TransactionTender::METHOD_BANK_TRANSFER)->get())
                    ?? CashierShift::find($transaction->cashier_shift_id),
                $newStatus, $owed, null, ['source' => 'transfer'],
            );
            // A short sale is counted by its tenders from now on: recap, close hold and Bayar selisih follow the split rules.
            $transaction->update(['payment_status' => $newStatus] + ($short ? ['payment_method' => 'split'] : []));
            if ($received !== null) {
                $bill->update(['transfer_received_amount' => $received]);
            }

            if ($newStatus === 'paid') {
                // Without tenders, what a transfer asked: the retry's ask when retried, else the grand total.
                $inferred = $bill->payment_attempt
                    ? AuditLog::where('event', 'transaction.payment_retried')
                        ->where('auditable_type', $bill->getMorphClass())
                        ->where('auditable_id', $bill->id)
                        ->latest('id')
                        ->first()?->meta['amount'] ?? null
                    : (int) $bill->grand_total;

                $this->flagOverpayment($bill, $bill->transferSettledAmount((int) $inferred), ['source' => 'transfer']);
            }

            if ($short) {
                Log::info('Transfer confirmed short', ['invoice' => $bill->invoice, 'asked' => $asked, 'received' => $receivedAmount]);
            }

            return $newStatus;
        });
    }

    /**
     * What a confirm's audit row records beside the statuses (#646). Call it after confirmTransfer() with the same
     * model. Short: the sale is a split still owing money, and the receipt was below its ask or turned a single
     * transfer into that split.
     *
     * @return array{asked: int, received: ?int, short: bool, shift_id: ?int}
     */
    public function confirmationMeta(Transaction $transaction, string $methodBefore, int $asked, mixed $received): array
    {
        $shiftId = $transaction->tenders()->where('method', TransactionTender::METHOD_BANK_TRANSFER)
            ->whereNotNull('cashier_shift_id')->latest('paid_at')->value('cashier_shift_id') ?? $transaction->cashier_shift_id;
        $received = in_array($received, [null, ''], true) ? null : (int) $received;

        return [
            'asked' => $asked,
            'received' => $received,
            'short' => $received !== null && $transaction->payment_method === 'split' && $transaction->payment_status !== 'paid'
                && ($received < $asked || $methodBefore === TransactionTender::METHOD_BANK_TRANSFER),
            'shift_id' => $shiftId === null ? null : (int) $shiftId,
        ];
    }

    /**
     * A return can bring what a partly paid split or a bill holding money owes to or below the money received (#647
     * BR-3, #648): it is then paid and the excess flagged. A pending sale is left to its waiting payment, so a rejected
     * one is checked again. Call it with the sale (and its dine order) locked, after the change is saved.
     */
    public function settleIfCovered(Transaction $sale): void
    {
        if (! in_array($sale->payment_status, ['unpaid', 'failed', 'expired'], true)) {
            return;
        }

        // #726: read with a lock, after the caller's sale lock. A plain read uses the snapshot a return took before that
        // lock, and misses a transfer confirmed while the return waited for it.
        $paid = $sale->tenders()->where('payment_status', TransactionTender::STATUS_PAID)->lockForUpdate()->get(['id', 'amount']);

        // The method comes from the locked row: that confirm turns a single transfer into a split (#646). The rest of
        // each kind is set before any money moves.
        $kind = ($sale->payment_method === 'split' && Transaction::payNowKind()->whereKey($sale->id)->exists())
            || Transaction::billKind()->whereKey($sale->id)->exists();

        // shortcut: returns and ledger allocations stay plain reads. A share lock on returns deadlocks a second return of
        // this sale; one on allocations adds a lock order against bill payments, which a bill holding money refuses.
        if ($paid->isEmpty() || ! $kind
            || $sale->remainingTotal() - (int) $paid->sum('amount') - $sale->paidAllocationsTotal() > 0) {
            return;
        }

        $sale->update(['payment_status' => 'paid']);
        $this->flagOverpayment($sale, null, ['source' => 'return']);
    }

    /** A sale or bill paid by transfer (never a credit sale), with no discount waiting (#646, #647, #648). */
    private function takesShortReceipt(Transaction $bill): bool
    {
        return in_array($bill->payment_method, [TransactionTender::METHOD_BANK_TRANSFER, 'split'], true)
            && $bill->payment_status !== 'pending_approval'
            && (Transaction::payNowKind()->whereKey($bill->id)->exists()
                || Transaction::billKind()->whereKey($bill->id)->exists());
    }

    /**
     * The shift that counts a short receipt (#646 BR-2): the one holding the transfer while it is open, else the
     * confirming cashier's open shift at the sale's outlet. A closed recap never changes.
     *
     * @param  array<int, int>  $lockedShiftIds  locked shared by the caller; read again, locking, to see a committed close
     */
    private function shortReceiptShiftId(Transaction $bill, ?int $holderId, ?int $actorShiftId, array $lockedShiftIds): ?int
    {
        // A sale that never had a shift is in no recap, short or not: nothing to move.
        if ($holderId === null) {
            return null;
        }

        $shifts = CashierShift::whereIn('id', $lockedShiftIds)->orderBy('id')->sharedLock()->get()->keyBy('id');

        if ($shifts->get($holderId)?->isOpen()) {
            return (int) $holderId;
        }

        $mine = $shifts->get($actorShiftId);

        if (! $mine?->isOpen()) {
            throw ValidationException::withMessages(['received_amount' => __('messages.transactions.short_receipt_needs_shift')]);
        }

        if ($mine->warehouse?->outlet_id !== $bill->warehouse?->outlet_id) {
            throw ValidationException::withMessages(['received_amount' => __('messages.transactions.short_receipt_other_outlet')]);
        }

        return $mine->id;
    }

    /**
     * Reject a pending transfer (#599 BR-5): nothing arrived, so the sale becomes a failed sale, which the existing
     * retry, collect-rest and open-bill payment already take by any method. No money, stock or shift row changes.
     * The tenders are read with a lock after the sale, so a confirm or a payment that got there first is seen.
     *
     * @throws ValidationException without a reason, or when no transfer waits to be rejected any more
     */
    public function rejectTransfer(Transaction $transaction, User $actor, mixed $reason): void
    {
        $missing = __('messages.transactions.reject_reason_required');
        $reason = Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:3', 'max:255']], [
            'reason.required' => $missing, 'reason.string' => $missing, 'reason.min' => $missing,
        ])->validate()['reason'];

        $shiftIds = $this->shiftIdsFor($transaction, TransactionTender::METHOD_BANK_TRANSFER);

        DB::transaction(function () use ($transaction, $actor, $reason, $shiftIds) {
            $bill = $this->lockTransferSale($transaction, $shiftIds);
            $tenders = $bill->tenders()->lockForUpdate()->get();
            $transfers = $tenders->where('method', TransactionTender::METHOD_BANK_TRANSFER);
            // values(): the audit stores the ids as a list, and a filtered collection keeps its keys.
            $pending = $transfers->where('payment_status', TransactionTender::STATUS_PENDING)->values();

            if ($bill->payment_status === 'pending_approval') {
                throw ValidationException::withMessages(['payment' => 'Diskon penjualan ini masih menunggu persetujuan.']);
            }

            // Something must still wait: a pending transfer tender, or a single transfer that has no tender at all. A
            // split whose transfer arrived and still waits for its gateway part passes the confirm guard, not this one.
            if (! $this->canConfirmTransferWith($bill, $bill->payment_method === TransactionTender::METHOD_BANK_TRANSFER || $transfers->isNotEmpty(), $pending->isNotEmpty())
                || ($pending->isEmpty() && $tenders->isNotEmpty())
                || $bill->cashier_shift_id !== $transaction->cashier_shift_id
                || array_diff($pending->pluck('cashier_shift_id')->filter()->map(fn ($id) => (int) $id)->all(), $shiftIds) !== []) {
                throw ValidationException::withMessages(['payment' => 'Status transaksi tidak dapat dikonfirmasi saat ini.']);
            }

            // Read before the status changes: a failed sale's amount due follows another rule.
            $asked = $pending->isNotEmpty() ? (int) $pending->sum('amount') : $bill->amountDue();
            $before = $bill->payment_status;

            TransactionTender::whereKey($pending->modelKeys())->update(['payment_status' => TransactionTender::STATUS_FAILED]);
            $bill->update(['payment_status' => 'failed']);

            app(AuditLogService::class)->log(
                event: 'transaction.transfer_rejected',
                module: 'transactions',
                auditable: $bill,
                description: "Transfer untuk invoice {$bill->invoice} ditolak.",
                before: ['payment_status' => $before],
                after: ['payment_status' => 'failed'],
                meta: [
                    'invoice' => $bill->invoice,
                    'asked' => $asked,
                    'reason' => $reason,
                    'tender_ids' => $pending->modelKeys(),
                    'bank_account_id' => $bill->bank_account_id ?: $pending->first()?->bank_account_id,
                ],
                actor: $actor,
            );

            Log::info('Transfer rejected', ['invoice' => $bill->invoice, 'asked' => $asked]);

            // A return that completed while the rest waited may already be covered by the money received (#648).
            $this->settleIfCovered($bill);
        });
    }

    /**
     * The sale under its row lock for a transfer action, taking the locks in the webhook's order
     * (PaymentWebhookController::applyNotification): every involved shift (shared, ascending id), dine order, receivable,
     * sale. Call it first inside a transaction.
     *
     * @param  array<int, int>  $shiftIds
     */
    private function lockTransferSale(Transaction $transaction, array $shiftIds): Transaction
    {
        CashierShift::whereIn('id', $shiftIds)->orderBy('id')->sharedLock()->pluck('id');
        DineOrder::where('transaction_id', $transaction->id)->lockForUpdate()->first();
        Receivable::where('transaction_id', $transaction->id)->lockForUpdate()->value('id'); // no row is fine

        return Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Money taken beyond what a sale owes after its returns (#444): kept in overpaid_amount, which the shift recap leaves
     * out, and marked "Bayar ganda — refund manual". A credit sale is left to its receivable. Call it with the sale
     * locked, from the payment that has just made it paid: a repeat of that payment is refused or ignored before this.
     *
     * @param  ?int  $untendered  what a sale without tenders was paid; null when unknown, then nothing is flagged
     * @param  array<string, string>  $meta  the source (gateway or transfer) and the gateway order id
     */
    public function flagOverpayment(Transaction $bill, ?int $untendered, array $meta): void
    {
        if ($bill->receivable()->exists()) {
            return;
        }

        // Locked for the same reason as in settleIfCovered (#726); every caller holds the sale lock first.
        $tenders = $bill->tenders()->lockForUpdate()->get();
        // A bill the split ledger collected part of settles by both (#648).
        $settled = $tenders->isEmpty()
            ? $untendered
            : (int) $tenders->where('payment_status', TransactionTender::STATUS_PAID)->sum('amount') + $bill->paidAllocationsTotal();
        $owed = $bill->owedAfterReturns();

        if ($settled === null || $settled <= $owed) {
            return;
        }

        $excess = $settled - $owed;
        $bill->update([
            'overpaid_amount' => $bill->overpaid_amount + $excess,
            'late_superseded_payment_at' => $bill->late_superseded_payment_at ?? now(),
        ]);

        app(AuditLogService::class)->log(
            event: 'payment.overpaid_after_return',
            module: 'transactions',
            auditable: $bill,
            description: "Pembayaran invoice {$bill->invoice} melebihi sisa tagihan setelah retur; kelebihan Rp ".number_format($excess, 0, ',', '.').' perlu refund manual.',
            // shift_open is decided now, under the shift's lock: the sale page picks the cash line by it (BR-6).
            meta: [
                'settled' => $settled,
                'owed' => $owed,
                'excess' => $excess,
                'cash_excess' => $bill->cashExcess(),
                'shift_open' => CashierShift::whereKey($bill->cashier_shift_id)->open()->exists(),
                ...$meta,
            ],
        );

        Log::warning('Payment beyond what the sale owed after returns', ['invoice' => $bill->invoice, 'excess' => $excess]);
    }

    /**
     * The closed shift that took one of these tenders (#552): its stored recap lacks that money. Null when every stamped
     * shift is still open, so the caller keeps the sale's shift as before.
     *
     * @param  iterable<int, TransactionTender>  $tenders
     */
    public function closedShiftOf(iterable $tenders): ?CashierShift
    {
        foreach ($tenders as $tender) {
            if (! $tender->cashier_shift_id) {
                continue;
            }

            $shift = CashierShift::find($tender->cashier_shift_id);

            if ($shift && ! $shift->isOpen()) {
                return $shift;
            }
        }

        return null;
    }

    /**
     * A bill a forced close booked as a shortfall is in no recap of that shift (REQ-003 BR-16): paid by a later
     * confirmation it stays on the shift, so it is marked "Dibayar setelah shift ditutup", as a gateway payment is.
     */
    public function flagPaidAfterClose(
        Transaction $transaction,
        ?CashierShift $shift,
        string $newStatus,
        int $owed,
        ?string $methodBefore = null,
        array $meta = [],
    ): ?CashierShift {
        if ($newStatus !== 'paid') {
            return null;
        }

        if (! $shift || $shift->isOpen()) {
            $shift = CashierShiftService::forcedCloseThatBooked($transaction);
        }

        if (! $shift) {
            return null;
        }

        $booked = $shift->unpaid_bills_total > 0
            && ($transaction->is_pay_later || $transaction->dineOrder()->exists())
            && ! $transaction->receivable()->exists();

        if (! $booked && CashierShiftService::countedInClosedRecap($transaction, $methodBefore)) {
            return null;
        }

        $transaction->paid_after_close_at = now();
        $transaction->paid_after_close_amount = $this->lateAmount($transaction, $shift, $owed);

        app(AuditLogService::class)->log(
            event: 'payment.paid_after_close',
            module: 'transactions',
            auditable: $transaction,
            description: "Invoice {$transaction->invoice} dibayar setelah shift ditutup; rekap shift tidak berubah.",
            meta: ['shift_id' => $shift->id, 'invoice' => $transaction->invoice, 'amount' => $owed, ...$meta],
        );

        return $shift;
    }

    /** The sale's own shift plus the shifts stamped on its unpaid tenders of one method, ascending (#552). */
    private function shiftIdsFor(Transaction $transaction, string $method): array
    {
        return $transaction->tenders()
            ->where('method', $method)
            ->where('payment_status', '!=', TransactionTender::STATUS_PAID)
            ->whereNotNull('cashier_shift_id')
            ->pluck('cashier_shift_id')
            ->push($transaction->cashier_shift_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * The money that arrived after the shift closed (#531), stored next to the flag: the paid tenders whose `paid_at` is
     * at or after the close (a split's late parts, one at a time), else what the payment asked. Null when unknown.
     */
    private function lateAmount(Transaction $transaction, CashierShift $shift, int $owed): ?int
    {
        $closedAt = $shift->closed_at;

        // Only a stamp decides it: every tender paid at the till now carries the time the money arrived, so a part of a
        // split that was in the closed recap can never be counted again, whatever second it shares with the close.
        $late = (int) $transaction->tenders()
            ->where('payment_status', TransactionTender::STATUS_PAID)
            ->when($closedAt, fn ($query) => $query->where('paid_at', '>=', $closedAt))
            ->sum('amount');

        if ($late > 0) {
            return $late;
        }

        return $owed > 0 ? $owed : null;
    }

    public function resolveQrisGateway(?Outlet $outlet = null): ?string
    {
        if ($this->setting($outlet)->isGatewayReady(PaymentSetting::GATEWAY_MIDTRANS)) {
            return PaymentSetting::GATEWAY_MIDTRANS;
        }

        if ($this->setting($outlet)->isGatewayReady(PaymentSetting::GATEWAY_XENDIT)) {
            return PaymentSetting::GATEWAY_XENDIT;
        }

        return null;
    }

    private function setting(?Outlet $outlet = null): PaymentSetting
    {
        return PaymentSetting::forOutlet($outlet) ?? $this->paymentSetting;
    }
}
