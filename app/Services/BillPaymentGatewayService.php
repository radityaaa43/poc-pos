<?php

namespace App\Services;

use App\Exceptions\PaymentGatewayException;
use App\Models\AuditLog;
use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\BillSplitTransaction;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Gateway charges for a split part (#429, REQ-009 AC-09/AC-12/BR-1/BR-2): claim a pending row under the shift/part/bills
 * lock, charge the gateway with no transaction open, store the result guarded, and book or flag a notification in the
 * webhook. Mirrors #411's sale rules (shortcut: mirrors the sale decider; extract a shared one when a third owner appears).
 */
class BillPaymentGatewayService
{
    /** The gateway's own expiry (the gateway closes the charge), 5 minutes of grace on top for staleness. */
    public const EXPIRES_IN_MINUTES = 15;

    public function __construct(
        private readonly BillPaymentService $payments,
        private readonly TransactionTenderService $tenderService,
        private readonly PaymentGatewayManager $gatewayManager,
        private readonly AuditLogService $auditLogService,
        private readonly CashierShiftService $cashierShiftService,
    ) {}

    /**
     * Claim a gateway charge for a part: open shift -> the split's bills newest first (#638) -> the split and its parts,
     * no network call. Inserts one pending row and returns it with the locked models the charge needs.
     *
     * @param  array<int, array<string, mixed>>  $tenderInput  exactly one gateway tender
     * @return array{payment: BillPayment, part: BillSplitPart, split: BillSplit, bills: EloquentCollection<int, Transaction>, outlet: ?Outlet, cashier: User}
     *
     * @throws ValidationException
     */
    public function claim(BillSplitPart $part, array $tenderInput, User $cashier): array
    {
        return DB::transaction(function () use ($part, $tenderInput, $cashier) {
            $shift = $this->cashierShiftService->requireActiveShiftForUser($cashier->id, lockForUpdate: true);

            // The one lock order, never a second: the split's bills newest first (#638), then the split and its parts.
            $billIds = BillSplitTransaction::where('bill_split_id', $part->bill_split_id)->sharedLock()->pluck('transaction_id')->all();
            $bills = Transaction::whereIn('id', $billIds)->orderByDesc('id')->lockForUpdate()->get()->sortBy('id')->values();
            $split = BillSplit::whereKey($part->bill_split_id)->lockForUpdate()->firstOrFail();
            $lockedPart = $split->parts()->orderBy('id')->lockForUpdate()->get()->keyBy('id')->get($part->id)
                ?? throw ValidationException::withMessages(['part' => 'Bagian tidak ditemukan.']);

            // BR-4: the first payment wins.
            if ($lockedPart->status !== BillSplitPart::STATUS_UNPAID) {
                throw ValidationException::withMessages(['part' => 'Bagian ini sudah dibayar.']);
            }

            $shift->load('warehouse');
            if ($split->outlet_id !== null && (int) $split->outlet_id !== (int) $shift->warehouse?->outlet_id) {
                throw ValidationException::withMessages(['shift' => 'Shift kasir harus berada di outlet yang sama dengan tagihan.']);
            }

            // Decision 23 already blocks guest pay; this is the defensive check the plan asks for.
            if ($bills->contains(fn (Transaction $bill) => $bill->isAwaitingGuestPayment())) {
                throw ValidationException::withMessages(['part' => 'Tamu sedang membayar online. Tunggu pembayarannya atau ambil alih pembayaran.']);
            }

            $outlet = $shift->warehouse?->outlet;

            // A stale pending gateway row fails first, so a retry can claim; a live one refuses (AC-12, no second charge).
            BillPayment::failStale([$lockedPart->id]);
            if ($live = $lockedPart->payments()->live()->first()) {
                throw ValidationException::withMessages(['part' => $live->waitingMessage()]);
            }

            // A split that no longer fits its bills (a return, or a bill paid another way) is refused before the charge.
            if (! $this->payments->allocatable($lockedPart, $split, $bills)) {
                throw ValidationException::withMessages(['part' => __('messages.dine_split.stale')]);
            }

            $normalized = $this->tenderService->normalize($tenderInput, $lockedPart->amount, allowEmpty: false, outlet: $outlet);
            if (count($normalized) !== 1) {
                throw ValidationException::withMessages(['tenders' => 'Satu metode pembayaran per bagian.']);
            }
            $method = $normalized[0]['method'];

            $attempt = $lockedPart->payments()->whereIn('method', TransactionTenderService::GATEWAY_METHODS)->count() + 1;

            $payment = BillPayment::create([
                'outlet_id' => $split->outlet_id ?? $outlet?->id,
                'cashier_shift_id' => $shift->id,
                'cashier_id' => $cashier->id,
                'amount' => $lockedPart->amount,
                'method' => $method,
                'status' => BillPayment::STATUS_PENDING,
                'attempt' => $attempt,
                'bill_split_part_id' => $lockedPart->id,
            ]);

            $this->auditLogService->log(
                event: 'bill_payment.gateway_charge_started',
                module: 'transactions',
                auditable: $payment,
                description: "Pembayaran gateway bagian {$lockedPart->position} split {$split->id} dimulai ({$method}).",
                meta: [
                    'split_id' => $split->id,
                    'part_id' => $lockedPart->id,
                    'amount' => $payment->amount,
                    'method' => $method,
                    'attempt' => $attempt,
                    'bill_ids' => $bills->modelKeys(),
                ],
                actor: $cashier,
            );

            return ['payment' => $payment, 'part' => $lockedPart, 'split' => $split, 'bills' => $bills, 'outlet' => $outlet, 'cashier' => $cashier];
        });
    }

    /**
     * Create the claim's gateway charge, with no transaction open (a timeout must not hold a row lock), then store it
     * only while the row is still pending. Returns the refreshed row.
     *
     * @param  array{payment: BillPayment, part: BillSplitPart, split: BillSplit, bills: EloquentCollection<int, Transaction>, outlet: ?Outlet, cashier: User}  $claim
     *
     * @throws ValidationException tenders: the charge failed and the part is payable again (BR-2)
     */
    public function charge(array $claim): BillPayment
    {
        ['payment' => $payment, 'bills' => $bills, 'outlet' => $outlet] = $claim;

        $orderId = $payment->orderId();

        try {
            // The bill passed to the gateway is cosmetic (customer/return URL/description); amount and order id are explicit.
            $representative = $bills->first();
            if (! $representative) {
                throw new PaymentGatewayException('Tidak ada tagihan untuk ditagih melalui gateway.');
            }
            $setting = PaymentSetting::forOutlet($outlet);
            if (! $setting) {
                throw new PaymentGatewayException('Gateway pembayaran belum dikonfigurasi untuk outlet ini.');
            }

            $charge = $payment->method === TransactionTender::METHOD_QRIS
                ? $this->gatewayManager->createQrisPayment($representative, $setting, $payment->amount, $orderId, null, self::EXPIRES_IN_MINUTES)
                : $this->gatewayManager->createPayment($representative, $payment->method, $setting, $payment->amount, $orderId, null, self::EXPIRES_IN_MINUTES);

            // A charge with neither a page nor a QR gives the guest nothing to pay with and would hold the part.
            if (blank($charge['payment_url'] ?? null) && blank($charge['qr_string'] ?? null)) {
                throw new PaymentGatewayException('Gateway tidak mengembalikan halaman atau QR pembayaran.');
            }
        } catch (Throwable $exception) {
            // Any failure counts, a timeout too: a pending part without a QR or page could not be paid.
            $this->restore($payment, $exception);
        }

        $values = [
            'payment_reference' => $charge['reference'] ?? null,
            'payment_url' => $charge['payment_url'] ?? null,
            'qr_string' => $charge['qr_string'] ?? null,
        ];

        DB::transaction(function () use ($payment, $values, $orderId) {
            if (! BillPayment::storeChargeResult($payment->id, $values)) {
                // The charge exists at the gateway but the row moved on (a webhook, or a newer claim).
                Log::warning('Bill part charge not stored', ['bill_payment_id' => $payment->id, 'order_id' => $orderId, 'reference' => $values['payment_reference']]);
            }
        });

        return $payment->refresh();
    }

    /**
     * The charge failed: guarded UPDATE to failed with a reason, audit without the exception message (a gateway answer
     * may echo request data), and refuse so the cashier sees it. The row is kept: the gateway may still know BP{id}.
     *
     * @throws ValidationException
     */
    private function restore(BillPayment $payment, Throwable $exception): never
    {
        $refused = $exception instanceof PaymentGatewayException;
        if (! $refused) {
            report($exception);
        }

        DB::transaction(function () use ($payment, $exception) {
            BillPayment::storeChargeResult($payment->id, [
                'status' => BillPayment::STATUS_FAILED,
                'failure_reason' => BillPayment::FAILURE_GATEWAY_ERROR,
            ]);
            Log::warning('Bill part charge failed', ['bill_payment_id' => $payment->id, 'method' => $payment->method, 'exception' => $exception::class]);
            $this->auditLogService->log(
                event: 'bill_payment.gateway_charge_failed',
                module: 'transactions',
                auditable: $payment,
                description: 'Pembayaran gateway bagian split gagal dibuat.',
                meta: ['bill_payment_id' => $payment->id, 'attempt' => $payment->attempt, 'method' => $payment->method, 'exception' => $exception::class],
            );
        });

        throw ValidationException::withMessages([
            'tenders' => $refused ? $exception->getMessage() : 'Gagal menghubungi gateway pembayaran. Coba lagi.',
        ]);
    }

    /**
     * Apply a gateway notification to a split-part charge under the shift (shared) -> bills (newest first, #638) -> split and parts -> row lock.
     * Books when it is safe, flags otherwise, never drops money (BR-1). No network call inside.
     */
    public function applyNotification(BillPayment $payment, string $gateway, string $orderId, string $newStatus, bool $expired, ?string $reference, mixed $amount): void
    {
        // A part's bill_split_id is a static FK: read it before the transaction (a plain read of money state would fix
        // MySQL's snapshot before the locks). The split's bills are locked first, per the #427 order.
        $splitId = (int) BillSplitPart::whereKey($payment->bill_split_part_id)->value('bill_split_id');

        DB::transaction(function () use ($payment, $gateway, $orderId, $newStatus, $expired, $reference, $amount, $splitId) {
            CashierShift::whereKey($payment->cashier_shift_id)->sharedLock()->first();

            $billIds = BillSplitTransaction::where('bill_split_id', $splitId)->sharedLock()->pluck('transaction_id')->all();
            DineOrder::lockForBills($billIds); // before the bills (#664)
            $bills = Transaction::whereIn('id', $billIds)->orderByDesc('id')->lockForUpdate()->get()->sortBy('id')->values();
            $split = BillSplit::whereKey($splitId)->lockForUpdate()->firstOrFail();
            $part = $split->parts()->orderBy('id')->lockForUpdate()->get()->keyBy('id')->get($payment->bill_split_part_id)
                ?? throw ValidationException::withMessages(['part' => 'Bagian tidak ditemukan.']);

            $row = BillPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            match ($this->decide($row, $part, $split, $bills, $newStatus, $reference, $amount)) {
                'fail' => $this->failCharge($row, $gateway, $orderId, $expired),
                'book' => $this->book($row, $part, $split, $bills, $reference),
                'flag' => $this->flag($row, $part, $split, $bills, $gateway, $orderId, $reference, $amount),
                'unmatched' => $this->auditUnmatched($row, $gateway, $orderId, $reference, $amount),
                default => Log::info('Bill part webhook: ignored', ['bill_payment_id' => $row->id, 'gateway' => $gateway, 'order_id' => $orderId, 'status' => $row->status]),
            };
        });
    }

    /**
     * What a notification does to the row, read under the lock (plan 5.6): fail / ignore / book / flag / unmatched.
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     */
    private function decide(BillPayment $row, BillSplitPart $part, BillSplit $split, EloquentCollection $bills, string $newStatus, ?string $reference, mixed $amount): string
    {
        // Only a failed or expired notification frees a live charge; pending (and an unknown status, which maps to
        // pending) must be ignored — the guest may still be paying, and freeing the part would let the cashier take cash.
        if ($newStatus !== 'paid') {
            if (in_array($newStatus, ['failed', 'expired'], true)) {
                return $row->status === BillPayment::STATUS_PENDING ? 'fail' : 'ignore';
            }

            return 'ignore';
        }

        // On a paid row: the same reference, or none on the notification, is a redelivery.
        if ($row->status === BillPayment::STATUS_PAID) {
            if (blank($reference) || $row->payment_reference === $reference) {
                return 'ignore';
            }

            return blank($row->payment_reference) ? 'unmatched' : 'flag';
        }

        // pending or failed row now paid: book only when the part is still open to this exact payment, and nothing else holds it.
        $othersPaidOrLive = $part->payments()
            ->where('id', '!=', $row->id)
            ->where(fn (Builder $q) => $q->where('status', BillPayment::STATUS_PAID)->orWhere(fn (Builder $w) => $w->live()))
            ->exists();
        $amountMatches = is_numeric($amount) && (int) $amount === (int) $row->amount && (int) $row->amount === (int) $part->amount;

        $bookable = $part->status === BillSplitPart::STATUS_UNPAID
            && $split->status === BillSplit::STATUS_OPEN
            && $amountMatches
            && ! $othersPaidOrLive
            && $this->payments->allocatable($part, $split, $bills);

        return $bookable ? 'book' : 'flag';
    }

    /**
     * Book the payment: row paid, paid-after-close marker, a late-book audit, reverse an earlier flag of this row, then
     * the one allocation/part/split/audit tail via BillPaymentService::markPaid.
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     */
    private function book(BillPayment $row, BillSplitPart $part, BillSplit $split, EloquentCollection $bills, ?string $reference): void
    {
        $lateBook = $row->status === BillPayment::STATUS_FAILED
            || $row->created_at->lte(now()->subMinutes(BillPayment::GATEWAY_STALE_MINUTES));
        $wasFlagged = $row->refund_flagged_at !== null;

        $row->update([
            'status' => BillPayment::STATUS_PAID,
            'paid_at' => now(),
            'payment_reference' => $reference ?? $row->payment_reference,
            'refund_flagged_at' => null,
        ]);

        $shift = CashierShift::find($row->cashier_shift_id);
        if (! $shift || $shift->status !== CashierShift::STATUS_OPEN) {
            $row->update(['paid_after_close_at' => now()]);
            $this->auditLogService->log(event: 'bill_payment.paid_after_close', module: 'transactions', auditable: $row, description: "Pembayaran gateway bagian {$part->position} dibukukan setelah shiftnya ditutup.", meta: ['bill_payment_id' => $row->id, 'amount' => $row->amount]);
        }

        if ($lateBook) {
            $this->auditLogService->log(event: 'bill_payment.late_after_failed', module: 'transactions', auditable: $row, description: "Pembayaran gateway bagian {$part->position} yang sebelumnya gagal dibukukan.", meta: ['bill_payment_id' => $row->id, 'booked' => true, 'reference' => $reference]);
        }

        // The bills' marker is shared: it goes only when this payment was the one thing flagged on them.
        if ($wasFlagged && ! $this->otherFlagRemains($split, $bills, $this->lateKey($reference, $row->orderId()))) {
            Transaction::whereIn('id', $bills->modelKeys())->update(['late_superseded_payment_at' => null]);
        }

        $this->payments->markPaid($row, $part, $split, $bills, null, $reference);
    }

    /** A failed / expired / denied notification: the row fails, the part stays unpaid and payable another way (BR-2). */
    private function failCharge(BillPayment $row, string $gateway, string $orderId, bool $expired): void
    {
        $row->update([
            'status' => BillPayment::STATUS_FAILED,
            'failure_reason' => $expired ? BillPayment::FAILURE_EXPIRED : BillPayment::FAILURE_GATEWAY_ERROR,
        ]);

        $this->auditLogService->log(event: 'bill_payment.gateway_charge_failed', module: 'transactions', auditable: $row, description: 'Pembayaran gateway bagian split gagal atau kedaluwarsa.', meta: ['bill_payment_id' => $row->id, 'gateway' => $gateway, 'order_id' => $orderId, 'expired' => $expired]);
    }

    /**
     * A payment that cannot be booked: mark the row and the bills once for a manual refund, never drop it (BR-1).
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     */
    private function flag(BillPayment $row, BillSplitPart $part, BillSplit $split, EloquentCollection $bills, string $gateway, string $orderId, ?string $reference, mixed $amount): void
    {
        BillPayment::whereKey($row->id)->whereNull('refund_flagged_at')->update(['refund_flagged_at' => now()]);
        Transaction::whereIn('id', $bills->modelKeys())->whereNull('late_superseded_payment_at')->update(['late_superseded_payment_at' => now()]);

        $table = $split->dineTable?->name;
        $this->auditLate($row, "Pembayaran gateway bagian {$part->position} meja {$table} diterima tapi tidak dibukukan; perlu refund manual.", ['split_id' => $split->id, 'bill_payment_id' => $row->id, 'gateway' => $gateway, 'order_id' => $orderId, 'reference' => $reference, 'amount' => $amount, 'flagged' => true]);
    }

    /** Paid on a paid row that stores no reference: audit only, no refund flag (it cannot be told from a redelivery). */
    private function auditUnmatched(BillPayment $row, string $gateway, string $orderId, ?string $reference, mixed $amount): void
    {
        $this->auditLate($row, 'Pembayaran gateway diterima untuk bagian yang sudah lunas tanpa referensi tersimpan; cocokkan manual.', ['bill_payment_id' => $row->id, 'gateway' => $gateway, 'order_id' => $orderId, 'reference' => $reference, 'amount' => $amount, 'flagged' => false]);
    }

    /** One audit per payment: a redelivery adds none, and a second distinct payment is not lost behind the first. */
    private function auditLate(BillPayment $row, string $description, array $meta): void
    {
        $key = $this->lateKey($meta['reference'], $meta['order_id']);

        if (! $this->audits(['bill_payment.late_superseded'], $row, [$row->id])->contains(fn (AuditLog $log) => $this->lateKey($log->meta['reference'] ?? null, $log->meta['order_id'] ?? '') === $key)) {
            $this->auditLogService->log(event: 'bill_payment.late_superseded', module: 'transactions', auditable: $row, description: $description, meta: $meta);
        }
    }

    /**
     * Whether another payment still needs a refund on these bills: another flagged part row, a second payment of a row,
     * or a flag the sale path raised on one of the bills.
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     */
    private function otherFlagRemains(BillSplit $split, EloquentCollection $bills, string $key): bool
    {
        $rowIds = BillPayment::whereIn('bill_split_part_id', $split->parts()->pluck('id'))->pluck('id')->all();

        return BillPayment::whereKey($rowIds)->whereNotNull('refund_flagged_at')->exists()
            || $this->audits(['bill_payment.late_superseded'], new BillPayment, $rowIds)
                ->contains(fn (AuditLog $log) => ($log->meta['flagged'] ?? false)
                    && $this->lateKey($log->meta['reference'] ?? null, $log->meta['order_id'] ?? '') !== $key)
            || $this->audits(['payment.late_superseded', 'payment.late_after_failed'], new Transaction, $bills->modelKeys())
                ->contains(fn (AuditLog $log) => ($log->meta['flagged'] ?? true) !== false && ($log->meta['booked'] ?? false) !== true);
    }

    /** @return Collection<int, AuditLog> */
    private function audits(array $events, Model $type, array $ids): Collection
    {
        return AuditLog::whereIn('event', $events)->where('auditable_type', $type->getMorphClass())->whereIn('auditable_id', $ids)->get();
    }

    /** A payment is known by the gateway's reference, or by the order id when it sends none. */
    private function lateKey(?string $reference, string $orderId): string
    {
        return filled($reference) ? $reference : $orderId;
    }

    /**
     * Confirm a pending bank-transfer part (TC-12): book its pending row under the #427 lock order, counted in the
     * confirming shift (BR-3). A second confirm is refused (the row is no longer pending), and so is any received amount
     * but the part's own (BR-5): a short receipt is cancelled and paid another way.
     */
    public function confirmTransfer(BillSplitPart $part, User $cashier, ?int $received = null): BillPayment
    {
        return DB::transaction(function () use ($part, $cashier, $received) {
            $shift = $this->cashierShiftService->requireActiveShiftForUser($cashier->id, lockForUpdate: true);

            $billIds = BillSplitTransaction::where('bill_split_id', $part->bill_split_id)->sharedLock()->pluck('transaction_id')->all();
            DineOrder::lockForBills($billIds); // before the bills (#664)
            $bills = Transaction::whereIn('id', $billIds)->orderByDesc('id')->lockForUpdate()->get()->sortBy('id')->values();
            $split = BillSplit::whereKey($part->bill_split_id)->lockForUpdate()->firstOrFail();
            $lockedPart = $split->parts()->orderBy('id')->lockForUpdate()->get()->keyBy('id')->get($part->id)
                ?? throw ValidationException::withMessages(['part' => 'Bagian tidak ditemukan.']);

            $row = $lockedPart->payments()
                ->where('method', TransactionTender::METHOD_BANK_TRANSFER)
                ->where('status', BillPayment::STATUS_PENDING)
                ->lockForUpdate()
                ->first();

            if (! $row || $lockedPart->status !== BillSplitPart::STATUS_UNPAID || $split->status !== BillSplit::STATUS_OPEN) {
                throw ValidationException::withMessages(['part' => 'Tidak ada transfer yang menunggu konfirmasi untuk bagian ini.']);
            }

            $shift->load('warehouse');
            if ($split->outlet_id !== null && (int) $split->outlet_id !== (int) $shift->warehouse?->outlet_id) {
                throw ValidationException::withMessages(['shift' => 'Shift kasir harus berada di outlet yang sama dengan tagihan.']);
            }

            if ($received !== null && $received !== (int) $row->amount) {
                throw ValidationException::withMessages(['received_amount' => 'Transfer bagian hanya bisa dikonfirmasi untuk jumlah penuh. Batalkan transfer lalu bayar dengan cara lain.']);
            }

            // The confirming shift takes the money: it is counted in non-cash there (BR-3).
            $row->update(['status' => BillPayment::STATUS_PAID, 'paid_at' => now(), 'cashier_shift_id' => $shift->id, 'confirmed_at' => now(), 'confirmed_by' => $cashier->id]);
            $this->auditLogService->log(event: 'bill_payment.transfer_confirmed', module: 'transactions', auditable: $row, description: "Transfer bagian {$lockedPart->position} split {$split->id} dikonfirmasi.", meta: ['split_id' => $split->id, 'part_id' => $lockedPart->id, 'amount' => $row->amount, 'shift_id' => $shift->id], actor: $cashier);

            $this->payments->markPaid($row, $lockedPart, $split, $bills, $cashier);

            return $row;
        });
    }

    /**
     * A cashier cancels an unconfirmed transfer (BR-4): fail its pending bank-transfer row (audited) so the part is
     * payable again by any method and no longer holds the shift close. The part stays unpaid.
     */
    public function cancelTransfer(BillSplitPart $part, User $cashier): void
    {
        DB::transaction(function () use ($part, $cashier) {
            $this->cashierShiftService->requireActiveShiftForUser($cashier->id, lockForUpdate: true);

            $billIds = BillSplitTransaction::where('bill_split_id', $part->bill_split_id)->sharedLock()->pluck('transaction_id')->all();
            Transaction::whereIn('id', $billIds)->orderByDesc('id')->lockForUpdate()->get();
            $split = BillSplit::whereKey($part->bill_split_id)->lockForUpdate()->firstOrFail();
            $lockedPart = $split->parts()->orderBy('id')->lockForUpdate()->get()->keyBy('id')->get($part->id)
                ?? throw ValidationException::withMessages(['part' => 'Bagian tidak ditemukan.']);

            $row = $lockedPart->payments()
                ->where('method', TransactionTender::METHOD_BANK_TRANSFER)
                ->where('status', BillPayment::STATUS_PENDING)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                throw ValidationException::withMessages(['part' => 'Tidak ada transfer yang menunggu untuk dibatalkan.']);
            }

            $row->update(['status' => BillPayment::STATUS_FAILED, 'failure_reason' => BillPayment::FAILURE_CANCELLED]);
            $this->auditLogService->log(event: 'bill_payment.transfer_cancelled', module: 'transactions', auditable: $row, description: "Transfer bagian {$lockedPart->position} split {$split->id} dibatalkan kasir.", meta: ['split_id' => $split->id, 'part_id' => $lockedPart->id, 'amount' => $row->amount, 'cancelled_by' => $cashier->id, 'cancelled_at' => now()->toIso8601String()], actor: $cashier);
        });
    }
}
