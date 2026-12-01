<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BillPayment;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\PaymentSetting;
use App\Models\Receivable;
use App\Models\ReceivablePayment;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Services\AuditLogService;
use App\Services\BillPaymentGatewayService;
use App\Services\TransactionTenderService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentWebhookController extends Controller
{
    /**
     * Handle Midtrans notification webhook
     * URL: POST /api/webhooks/midtrans
     */
    public function midtrans(Request $request)
    {
        try {
            $orderId = $request->input('order_id');

            // #429: a split-part charge uses BP{id}; route it to the part service before the sale lookup.
            $billPayment = BillPayment::forProviderOrder((string) $orderId);
            if ($billPayment) {
                return $this->midtransBillPayment($request, $billPayment, (string) $orderId);
            }

            $transaction = Transaction::where('invoice', $this->baseInvoice($orderId))->with('warehouse.outlet')->first();
            $paymentSetting = PaymentSetting::forOutlet($transaction?->warehouse?->outlet);

            if (! $paymentSetting || ! $paymentSetting->midtrans_enabled) {
                return response()->json(['status' => 'error', 'message' => 'Midtrans not configured'], 400);
            }

            // Get notification data
            $statusCode = $request->input('status_code');
            $grossAmount = $request->input('gross_amount');
            $serverKey = $paymentSetting->resolvedSecret('midtrans_server_key');

            // Verify signature
            $signatureKey = $request->input('signature_key');
            $expectedSignature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

            if (! is_string($signatureKey) || ! hash_equals($expectedSignature, $signatureKey)) {
                Log::warning('Midtrans Webhook: Invalid signature', [
                    'provider' => 'midtrans',
                    'order_id' => $orderId,
                    'verification_result' => 'invalid',
                    'error_category' => 'invalid_signature',
                ]);

                return response()->json(['status' => 'error', 'message' => 'Invalid signature'], 403);
            }

            // Split gateway tenders use invoice-method as the provider order id.
            $invoice = $this->baseInvoice($orderId);
            $transaction ??= Transaction::where('invoice', $invoice)->with('warehouse.outlet')->first();

            if (! $transaction) {
                Log::warning('Midtrans Webhook: Transaction not found', [
                    'provider' => 'midtrans',
                    'order_id' => $orderId,
                    'verification_result' => 'valid',
                    'error_category' => 'transaction_not_found',
                ]);

                return response()->json(['status' => 'error', 'message' => 'Transaction not found'], 404);
            }

            $transactionStatus = (string) $request->input('transaction_status');
            $this->applyNotification(
                $transaction,
                'midtrans',
                $orderId,
                $this->mapMidtransStatus($transactionStatus, $request->input('fraud_status')),
                $transactionStatus === 'expire',
                $request->input('transaction_id'),
                $request->input('gross_amount'),
            );

            return response()->json(['status' => 'success']);

        } catch (\Exception $e) {
            Log::error('Midtrans Webhook Error', [
                'provider' => 'midtrans',
                'order_id' => $request->input('order_id'),
                'verification_result' => 'unknown',
                'error_category' => 'exception',
                'message' => $e->getMessage(),
            ]);

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Handle Xendit notification webhook
     * URL: POST /api/webhooks/xendit
     */
    public function xendit(Request $request)
    {
        try {
            $externalId = $request->input('external_id');

            // #429: a split-part charge uses BP{id}; route it to the part service before the sale lookup.
            $billPayment = BillPayment::forProviderOrder((string) $externalId);
            if ($billPayment) {
                return $this->xenditBillPayment($request, $billPayment, (string) $externalId);
            }

            $transaction = Transaction::where('invoice', $this->baseInvoice($externalId))->with('warehouse.outlet')->first();
            $paymentSetting = PaymentSetting::forOutlet($transaction?->warehouse?->outlet);

            if (! $paymentSetting || ! $paymentSetting->xendit_enabled) {
                return response()->json(['status' => 'error', 'message' => 'Xendit not configured'], 400);
            }

            $callbackToken = $request->header('X-CALLBACK-TOKEN');
            $expectedToken = $paymentSetting->resolvedSecret('xendit_callback_token');

            if (blank($expectedToken)) {
                Log::warning('Xendit Webhook: Callback token is not configured.', [
                    'provider' => 'xendit',
                    'external_id' => $request->input('external_id'),
                    'verification_result' => 'misconfigured',
                    'error_category' => 'missing_callback_token',
                ]);

                return response()->json(['status' => 'error', 'message' => 'Xendit callback token is not configured'], 400);
            }

            if (! is_string($callbackToken) || ! hash_equals($expectedToken, $callbackToken)) {
                Log::warning('Xendit Webhook: Invalid callback token', [
                    'provider' => 'xendit',
                    'external_id' => $request->input('external_id'),
                    'verification_result' => 'invalid',
                    'error_category' => 'invalid_callback_token',
                ]);

                return response()->json(['status' => 'error', 'message' => 'Invalid callback token'], 403);
            }

            $status = $request->input('status');
            $paymentId = $request->input('id');

            if (blank($externalId) || blank($status) || blank($paymentId)) {
                return response()->json(['status' => 'error', 'message' => 'Invalid payload'], 422);
            }

            // Split gateway tenders use invoice-method as the provider external id.
            $invoice = $this->baseInvoice($externalId);
            $transaction ??= Transaction::where('invoice', $invoice)->with('warehouse.outlet')->first();

            if (! $transaction) {
                Log::warning('Xendit Webhook: Transaction not found', [
                    'provider' => 'xendit',
                    'external_id' => $externalId,
                    'verification_result' => 'valid',
                    'error_category' => 'transaction_not_found',
                ]);

                return response()->json(['status' => 'error', 'message' => 'Transaction not found'], 404);
            }

            $this->applyNotification(
                $transaction,
                'xendit',
                $externalId,
                $this->mapXenditStatus($status),
                strtoupper($status) === 'EXPIRED',
                $paymentId,
                $request->input('paid_amount') ?? $request->input('amount'),
            );

            return response()->json(['status' => 'success']);

        } catch (\Exception $e) {
            Log::error('Xendit Webhook Error', [
                'provider' => 'xendit',
                'external_id' => $request->input('external_id'),
                'verification_result' => 'unknown',
                'error_category' => 'exception',
                'message' => $e->getMessage(),
            ]);

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * A gateway payment of a pay-later sale settles its receivable like a manual receivable payment:
     * a ReceivablePayment for the amount actually paid, capped at what is still owed. Returns the
     * sale's payment_status ('paid' only once nothing is owed) and the part of the payment beyond the balance (not booked).
     * A sale without a receivable is paid.
     */
    private function settleReceivable(Transaction $transaction, mixed $paidAmount, string $method): array
    {
        return DB::transaction(function () use ($transaction, $paidAmount, $method) {
            $receivable = Receivable::where('transaction_id', $transaction->id)->lockForUpdate()->first();

            if (! $receivable) {
                return ['paid', 0.0];
            }

            // No amount in the notification: take it as the whole balance.
            $applied = min((float) ($paidAmount ?: $receivable->remaining), $receivable->remaining);
            // What the gateway took beyond the balance is not booked: record() flags it for a manual refund.
            $excess = $paidAmount ? max(0.0, (float) $paidAmount - $applied) : 0.0;

            if ($applied > 0) {
                ReceivablePayment::create([
                    'receivable_id' => $receivable->id,
                    'paid_at' => now(),
                    'amount' => $applied,
                    'method' => $method,
                    'note' => 'Pembayaran gateway '.$transaction->invoice,
                ]);
                $receivable->paid = ($receivable->paid ?? 0) + $applied;
            }

            $receivable->status = $receivable->remaining <= 0 ? 'paid' : 'partial';
            if ($receivable->status !== 'paid' && $receivable->due_date && now()->gt($receivable->due_date)) {
                $receivable->status = 'overdue';
            }
            $receivable->save();

            return [$receivable->status === 'paid' ? 'paid' : 'unpaid', $excess];
        });
    }

    /**
     * Why a bill failed, for the guest page (Kedaluwarsa vs Pembayaran gagal): both gateways report an expiry as `failed`.
     * Other statuses leave the column untouched.
     *
     * @return array<string, ?string>
     */
    private function failureReason(string $newStatus, bool $expired): array
    {
        return $newStatus === 'failed' ? ['payment_failure_reason' => $expired ? 'expired' : null] : [];
    }

    /**
     * Map Midtrans transaction status to our payment status
     */
    private function mapMidtransStatus(string $transactionStatus, ?string $fraudStatus = null): string
    {
        // Handle fraud status first
        if ($fraudStatus === 'challenge' || $fraudStatus === 'deny') {
            return 'failed';
        }

        return match ($transactionStatus) {
            'capture', 'settlement' => 'paid',
            'pending' => 'pending',
            'deny', 'cancel', 'expire' => 'failed',
            default => 'pending',
        };
    }

    /**
     * Map Xendit invoice status to our payment status
     */
    private function mapXenditStatus(string $status): string
    {
        return match (strtoupper($status)) {
            'PAID', 'SETTLED' => 'paid',
            'PENDING' => 'pending',
            'EXPIRED', 'FAILED' => 'failed',
            default => 'pending',
        };
    }

    /** #429: a split-part Midtrans notification: the same signature check, then the part service books or flags it. */
    private function midtransBillPayment(Request $request, BillPayment $payment, string $orderId)
    {
        // A QRIS charge is accepted from either provider; a Midtrans or Xendit charge only from its own.
        if (! in_array($payment->method, [TransactionTender::METHOD_QRIS, TransactionTender::METHOD_MIDTRANS], true)) {
            return response()->json(['status' => 'error', 'message' => 'Transaction not found'], 404);
        }

        $paymentSetting = PaymentSetting::forOutlet($payment->outlet);
        if (! $paymentSetting || ! $paymentSetting->midtrans_enabled) {
            return response()->json(['status' => 'error', 'message' => 'Midtrans not configured'], 400);
        }

        $statusCode = $request->input('status_code');
        $grossAmount = $request->input('gross_amount');
        $serverKey = $paymentSetting->resolvedSecret('midtrans_server_key');
        $signatureKey = $request->input('signature_key');
        $expectedSignature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

        if (! is_string($signatureKey) || ! hash_equals($expectedSignature, $signatureKey)) {
            Log::warning('Midtrans Webhook: Invalid signature', ['provider' => 'midtrans', 'order_id' => $orderId, 'verification_result' => 'invalid', 'error_category' => 'invalid_signature']);

            return response()->json(['status' => 'error', 'message' => 'Invalid signature'], 403);
        }

        $transactionStatus = (string) $request->input('transaction_status');
        app(BillPaymentGatewayService::class)->applyNotification(
            $payment, 'midtrans', $orderId,
            $this->mapMidtransStatus($transactionStatus, $request->input('fraud_status')),
            $transactionStatus === 'expire',
            $request->input('transaction_id'),
            $request->input('gross_amount'),
        );

        return response()->json(['status' => 'success']);
    }

    /** #429: a split-part Xendit notification: the same callback-token check, then the part service books or flags it. */
    private function xenditBillPayment(Request $request, BillPayment $payment, string $externalId)
    {
        // A QRIS charge is accepted from either provider; a Xendit or Midtrans charge only from its own.
        if (! in_array($payment->method, [TransactionTender::METHOD_QRIS, TransactionTender::METHOD_XENDIT], true)) {
            return response()->json(['status' => 'error', 'message' => 'Transaction not found'], 404);
        }

        $paymentSetting = PaymentSetting::forOutlet($payment->outlet);
        if (! $paymentSetting || ! $paymentSetting->xendit_enabled) {
            return response()->json(['status' => 'error', 'message' => 'Xendit not configured'], 400);
        }

        $callbackToken = $request->header('X-CALLBACK-TOKEN');
        $expectedToken = $paymentSetting->resolvedSecret('xendit_callback_token');
        if (blank($expectedToken)) {
            return response()->json(['status' => 'error', 'message' => 'Xendit callback token is not configured'], 400);
        }
        if (! is_string($callbackToken) || ! hash_equals($expectedToken, $callbackToken)) {
            Log::warning('Xendit Webhook: Invalid callback token', ['provider' => 'xendit', 'external_id' => $externalId, 'verification_result' => 'invalid', 'error_category' => 'invalid_callback_token']);

            return response()->json(['status' => 'error', 'message' => 'Invalid callback token'], 403);
        }

        $status = $request->input('status');
        $paymentId = $request->input('id');
        if (blank($externalId) || blank($status) || blank($paymentId)) {
            return response()->json(['status' => 'error', 'message' => 'Invalid payload'], 422);
        }

        app(BillPaymentGatewayService::class)->applyNotification(
            $payment, 'xendit', $externalId,
            $this->mapXenditStatus($status),
            strtoupper((string) $status) === 'EXPIRED',
            $paymentId,
            $request->input('paid_amount') ?? $request->input('amount'),
        );

        return response()->json(['status' => 'success']);
    }

    /**
     * One gateway notification, decided on current data.
     *
     * Lock order, the same as DineOrderService::pay and closeShift where they overlap, and the receivable controllers
     * (receivable first, then its bill): every shift whose recap the settlement may change (shared, ascending id, so a
     * close and a settlement are ordered: the closed recap holds the payment or the payment is flagged, never neither),
     * the dine order (its completion runs inside the
     * bill's update), the receivable (a gateway payment of a pay-later sale settles it inside the bill's update), then the
     * bill. The bill is re-read under its lock, so a cashier payment
     * or a new guest charge that committed after the caller's read is seen. No network call runs in here.
     *
     * The shift ids are known before the bill is locked, so a takeover, a retry or a rest collected in another shift can
     * change the set in between. It is re-read under the bill's lock; on a new id the transaction ends (nothing written,
     * so no lock on a second shift is ever taken while the bill is locked) and runs once more with the full set. A second
     * mismatch fails closed: nothing is booked, the gateway gets a 500 and redelivers, and the decision is idempotent.
     */
    private function applyNotification(Transaction $transaction, string $gateway, string $providerId, string $newStatus, bool $expired, ?string $reference, mixed $amount): void
    {
        // Read before the transaction: a plain read inside it would fix MySQL's snapshot before the rows are locked.
        $shiftIds = $this->shiftIdsOf($transaction);

        for ($round = 1; $round <= 2; $round++) {
            $settled = DB::transaction(function () use ($transaction, $gateway, $providerId, $newStatus, $expired, $reference, $amount, &$shiftIds) {
                $locked = CashierShift::whereIn('id', $shiftIds)->orderBy('id')->sharedLock()->get()->keyBy('id');
                DineOrder::where('transaction_id', $transaction->id)->lockForUpdate()->value('id');
                Receivable::where('transaction_id', $transaction->id)->lockForUpdate()->value('id'); // no row is fine
                $bill = Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

                // A shift that appeared between the read and the lock (or the sale moved) is not held: end this round with
                // nothing written and run again with the new set.
                $wanted = $this->shiftIdsOf($bill);

                if (array_diff($wanted, $shiftIds) !== []) {
                    $shiftIds = $wanted;

                    return false;
                }

                $shift = $locked->get($bill->cashier_shift_id);

                $attempt = $this->attemptOf($providerId);
                $outcome = $this->decide($bill, $attempt, $newStatus === 'paid', $reference);

                if ($outcome === 'flag') {
                    $this->markLatePayment($bill, 'payment.late_superseded', "Pembayaran lama invoice {$bill->invoice} diterima setelah dibayar ulang; perlu refund manual.", ['gateway' => $gateway, 'order_id' => $providerId, 'amount' => $amount, 'bill_attempt' => $bill->payment_attempt], $reference);
                } elseif ($outcome === 'unmatched') {
                    $this->markLatePayment($bill, 'payment.late_superseded', "Pembayaran gateway invoice {$bill->invoice} diterima setelah lunas, tanpa referensi tersimpan untuk dibandingkan; tidak ditandai, cocokkan dengan laporan gateway.", ['gateway' => $gateway, 'order_id' => $providerId, 'amount' => $amount, 'flagged' => false], $reference);
                } elseif ($outcome === 'late') {
                    $this->settleLatePayment($bill, $shift, $gateway, $providerId, $attempt, $reference, $amount);
                } elseif ($outcome === 'record') {
                    $this->record($bill, $shift, $gateway, $providerId, $newStatus, $expired, $reference, $amount);
                } else {
                    Log::info(ucfirst($gateway).' Webhook: notification ignored', [
                        'provider' => $gateway,
                        'order_id' => $providerId,
                        'payment_status' => $bill->payment_status,
                        'payment_attempt' => $bill->payment_attempt,
                    ]);
                }

                return true;
            });

            if ($settled) {
                return;
            }
        }

        Log::warning(ucfirst($gateway).' Webhook: the bill kept moving between shifts, not booked; the gateway will redeliver', [
            'provider' => $gateway,
            'order_id' => $providerId,
            'transaction_id' => $transaction->id,
        ]);

        throw new \RuntimeException('The bill moved to another shift while the notification was being applied; try again.');
    }

    /** Every shift whose recap the settling tenders of this sale may change, ascending (#552). */
    private function shiftIdsOf(Transaction $bill): array
    {
        return $bill->tenders()
            ->where('payment_status', '!=', TransactionTender::STATUS_PAID)
            ->whereNotNull('cashier_shift_id')
            ->pluck('cashier_shift_id')
            ->push($bill->cashier_shift_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * What a notification does to the bill, read under its lock.
     * record = the normal update; flag = a second or stale payment, never booked, marked for a manual refund;
     * unmatched = paid on a paid bill that stores no reference to compare with: audited only, not marked;
     * late = a paid notification for an older or failed attempt (booked or flagged by settleLatePayment); ignore = nothing.
     */
    private function decide(Transaction $bill, int $attempt, bool $paid, ?string $reference): string
    {
        $current = (int) $bill->payment_attempt;
        $terminal = in_array($bill->payment_status, ['paid', 'failed'], true);

        if (! $paid) {
            return $attempt === $current && ! $terminal ? 'record' : 'ignore';
        }

        if ($bill->payment_status === 'paid') {
            // A bill the cashier settled without a gateway (cash after the QR expired) has no gateway payment to repeat.
            if ($attempt === 0 && $current === 0 && $this->settledWithoutGateway($bill)) {
                return 'flag';
            }

            // The same charge booked a second time is nothing new; but a charge that was failed (its rest expired after the
            // sale was covered another way) arriving paid is a second payment of that money: flag it, never ignore it.
            $referenceStatus = $this->referenceStatus($bill, $reference);

            if ($referenceStatus === TransactionTender::STATUS_PAID) {
                return 'ignore';
            }

            if ($referenceStatus !== null) {
                return 'flag';
            }

            if (! $this->isRedelivery($bill, $attempt, $reference)) {
                return 'flag';
            }

            return $this->knownReferences($bill) === [] ? 'unmatched' : 'ignore';
        }

        // A payment already booked on this bill (the gateway sends the same charge again, e.g. Xendit PAID then
        // SETTLED) is a redelivery, not a second one to refund (#530 BR-7).
        if ($this->referenceBooked($bill, $reference)) {
            return 'ignore';
        }

        if ($attempt === $current) {
            if ($bill->payment_status !== 'failed') {
                return 'record';
            }

            // A bill with a payment history, or a sale whose own gateway charge failed (see hasOwnGatewayCharge), can still
            // receive its late payment: the money must not be recorded nowhere. Any other failed sale at attempt 0 stays final.
            return $current === 0 && ! $this->hasOwnGatewayCharge($bill) ? 'ignore' : 'late';
        }

        return $current > 0 && $attempt < $current ? 'late' : 'flag';
    }

    /**
     * Did a gateway charge of this sale's own (a cashier's, or the customer portal's) end up failed at attempt 0? Then a
     * payment that still arrives is a late payment (booked or flagged), never silently dropped. The one place that rule lives.
     * Not so for a sale that has no gateway charge of its own, which keeps "failed is final".
     *
     * - A gateway tender row, whatever its status: a sale transactions:expire failed leaves its tender pending.
     * - A credit sale (a receivable): the customer portal charges the receivable's balance under the bare invoice and writes
     *   no tender; the late payment then settles the receivable (BR-4 on #380).
     * - A single-method sale (qris, midtrans, xendit) of the web POS: it writes no tender rows, only payment_method.
     *   A pay-later sale is not one: its method is not a gateway method until a cashier settles it (and then it has tenders).
     */
    private function hasOwnGatewayCharge(Transaction $bill): bool
    {
        $methods = $bill->tenders()->pluck('method');

        if ($methods->isNotEmpty()) {
            return $methods->intersect(TransactionTenderService::GATEWAY_METHODS)->isNotEmpty();
        }

        return $bill->receivable()->exists()
            || (! $bill->is_pay_later && in_array($bill->payment_method, TransactionTenderService::GATEWAY_METHODS, true));
    }

    /**
     * Was this paid attempt-0 bill settled without a gateway? Then any gateway payment on it is a second payment.
     * - Paid by tenders and none of them a gateway one (cash, transfer): there is no gateway payment of its own to repeat.
     * - A credit sale pays through receivable payments, not tenders: it is a second payment unless a gateway receivable payment
     *   booked some of it (then the reference decides, see isRedelivery).
     */
    private function settledWithoutGateway(Transaction $bill): bool
    {
        $receivable = $bill->receivable()->first();

        if ($receivable) {
            return ! $receivable->payments()->whereIn('method', TransactionTenderService::GATEWAY_METHODS)->exists();
        }

        $methods = $bill->tenders()->pluck('method');

        return $methods->isNotEmpty() && $methods->intersect(TransactionTenderService::GATEWAY_METHODS)->isEmpty();
    }

    /**
     * The same payment again, or a second one? The gateway's transaction id is the key (the bill's own or its tenders'):
     * when either side has none, fall back to the order id's attempt.
     */
    private function isRedelivery(Transaction $bill, int $attempt, ?string $reference): bool
    {
        $known = $this->knownReferences($bill);

        return filled($reference) && $known !== []
            ? in_array($reference, $known, true)
            : $attempt === (int) $bill->payment_attempt;
    }

    /**
     * The status of the tender that stores this gateway reference, or null when no tender of the bill carries it.
     */
    private function referenceStatus(Transaction $bill, ?string $reference): ?string
    {
        if (blank($reference)) {
            return null;
        }

        return $bill->tenders()->where('payment_reference', $reference)->value('payment_status');
    }

    /**
     * Was this gateway reference already booked on the bill? A paid tender stores the reference of the payment that
     * settled it, so the same charge delivered again is recognised before it can be counted twice.
     */
    private function referenceBooked(Transaction $bill, ?string $reference): bool
    {
        return filled($reference) && $bill->tenders()
            ->where('payment_status', TransactionTender::STATUS_PAID)
            ->where('payment_reference', $reference)
            ->exists();
    }

    /**
     * Every gateway reference the bill stores. A tender's settlement updates only the tender, so the bill's own is not enough.
     *
     * @return array<int, string>
     */
    private function knownReferences(Transaction $bill): array
    {
        return $bill->tenders()->pluck('payment_reference')->push($bill->payment_reference)->filter()->all();
    }

    /**
     * A paid notification for an older attempt, or for a failed one, on a bill that is not paid. Booked as the payment
     * when the bill still owes it and no paid tender already covers the rest (a split's failed part compares against
     * what the sale owes, #530 A4; a pending rest tender stays and flags the excess later). Flagged for a manual refund
     * otherwise. The event is audited either way.
     *
     * @param  array<string, mixed>  $extra  more meta for the booking's audit row
     */
    private function settleLatePayment(Transaction $bill, ?CashierShift $shift, string $gateway, string $providerId, int $attempt, ?string $reference, mixed $amount, array $extra = []): void
    {
        $priorStatus = $bill->payment_status;
        $meta = ['gateway' => $gateway, 'order_id' => $providerId, 'amount' => $amount, 'order_attempt' => $attempt, 'bill_attempt' => $bill->payment_attempt, 'prior_status' => $priorStatus];

        if ($this->lateRefusal($bill, $amount, $this->replacedSplitPart($bill, $providerId) !== null) === null) {
            $this->record($bill, $shift, $gateway, $providerId, 'paid', false, $reference, $amount, late: true);

            // An earlier flag of this same payment (a tender was pending then) is reversed by the booking, and stays in the
            // audit trail. Another payment's flag keeps the bill marked: that money still has to be refunded.
            $key = filled($reference) ? $reference : $providerId;
            if ($bill->late_superseded_payment_at && $this->lateAuditKeys($bill)->every(fn (string $logged) => $logged === $key)) {
                $bill->update(['late_superseded_payment_at' => null]);
            }

            app(AuditLogService::class)->log(
                event: 'payment.late_after_failed',
                module: 'transactions',
                auditable: $bill,
                description: "Pembayaran terlambat invoice {$bill->invoice} diterima dan dicatat sebagai pembayaran (status sebelumnya: {$priorStatus}).",
                meta: [...$meta, ...$extra, 'reference' => $reference, 'booked' => true],
            );

            return;
        }

        $this->markLatePayment($bill, 'payment.late_after_failed', "Pembayaran terlambat invoice {$bill->invoice} tidak dicatat; perlu refund manual.", [...$meta, 'booked' => false], $reference);
    }

    /**
     * Why a late payment of this amount cannot be booked (still_held, amount_mismatch, restocked), or null when it can.
     * A split's failed gateway part is judged against what the sale still owes, not its remaining total: a paid part for
     * another portion never blocks booking it (#530 BR-7/A4), and a pending rest tender is left to flag any excess later.
     */
    private function lateRefusal(Transaction $bill, mixed $amount, bool $splitPart = false): ?string
    {
        // A credit sale is charged what its receivable still owes (it may be partly paid); a failed pay-now split part
        // against what its tenders still leave unpaid; any other bill (a split-ledger bill included) against owedTotal.
        $receivable = $bill->receivable()->first();
        $owed = $receivable
            ? (int) round($receivable->remaining)
            : ($splitPart ? $bill->unpaidAmount() : $bill->owedTotal());

        return match (true) {
            ! $splitPart && $bill->hasBlockingTenders() => 'still_held',
            // #663: a pay-together transfer waiting for its confirm holds the bill.
            BillPayment::heldBillIds([$bill->id], locking: true) !== [] => 'still_held',
            ! is_numeric($amount) || (int) round((float) $amount) !== $owed => 'amount_mismatch',
            // A sale that expired and was restocked has no goods left to pay for: refund, do not book.
            $bill->wasRestocked() => 'restocked',
            default => null,
        };
    }

    /**
     * The split's failed gateway part a late payment settles, or null for any other payment. Found by order id: the
     * failed tender while it still exists, else what a collected rest replaced (its audit keeps the order id). #530 A4.
     *
     * @return array{method: string, amount: int, tender: TransactionTender|null}|null
     */
    private function replacedSplitPart(Transaction $bill, string $providerId): ?array
    {
        if ($bill->payment_method !== 'split' || $this->baseInvoice($providerId) !== $bill->invoice) {
            return null;
        }

        $failed = $bill->tenders()->where('payment_status', TransactionTender::STATUS_FAILED)->get()
            ->first(fn (TransactionTender $tender) => in_array($tender->method, TransactionTenderService::GATEWAY_METHODS, true));

        if ($failed) {
            return ['method' => $failed->method, 'amount' => (int) $failed->amount, 'tender' => $failed];
        }

        $logs = AuditLog::where('event', 'transaction.split_rest_collected')
            ->where('auditable_type', $bill->getMorphClass())
            ->where('auditable_id', $bill->id)
            ->orderByDesc('id')
            ->get();

        foreach ($logs as $log) {
            foreach ($log->meta['replaced'] ?? [] as $replaced) {
                if (in_array($replaced['method'] ?? null, TransactionTenderService::GATEWAY_METHODS, true)
                    && $this->baseInvoice((string) ($replaced['order_id'] ?? '')) === $bill->invoice) {
                    return ['method' => $replaced['method'], 'amount' => (int) $replaced['amount'], 'tender' => null];
                }
            }
        }

        return null;
    }

    /**
     * BR-4 (#358): a cashier charge that held the bill has failed or expired, so the payments flagged while it was pending
     * are judged again by the late-payment rule, plus "the bill is unpaid": a booked late payment leaves no tender to hold
     * it, so only the status stops a second one. The oldest that fits is booked; each other one keeps its flag and is
     * audited once per trigger. A flag of an earlier charge is left alone: it may have been refunded by hand already.
     * Call with the bill locked.
     *
     * @param  string  $trigger  cashier_charge_failed or expired
     * @param  int  $attempt  the payment attempt of the charge that ended
     */
    public function recheckFlaggedPayments(Transaction $bill, ?CashierShift $shift, string $trigger, int $attempt): void
    {
        $audits = AuditLog::whereIn('event', ['payment.late_superseded', 'payment.late_after_failed', 'payment.late_rechecked'])
            ->where('auditable_type', $bill->getMorphClass())
            ->where('auditable_id', $bill->id)
            ->orderBy('id')
            ->get();
        $booked = $audits->filter(fn (AuditLog $log) => ($log->meta['booked'] ?? false) === true)->map($this->lateKey(...));
        // Only a flag stores the bill's attempt: an audit-only note or a surplus of a booked payment has none.
        $flags = $audits->filter(fn (AuditLog $log) => $log->event !== 'payment.late_rechecked'
            && ($log->meta['bill_attempt'] ?? null) === $attempt && ! $booked->contains($this->lateKey($log)))
            ->unique($this->lateKey(...));

        foreach ($flags as $flag) {
            ['gateway' => $gateway, 'order_id' => $providerId] = $flag->meta;
            $reference = $flag->meta['reference'] ?? null;
            $amount = $flag->meta['amount'] ?? null;
            $reason = in_array($bill->payment_status, Transaction::OPEN_BILL_PAYABLE, true) ? $this->lateRefusal($bill, $amount) : 'still_held';

            if ($reason === null) {
                $this->settleLatePayment($bill, $shift, $gateway, $providerId, $this->attemptOf($providerId), $reference, $amount, ['rechecked' => true, 'trigger' => $trigger]);

                continue;
            }

            $audited = $audits->contains(fn (AuditLog $log) => $log->event === 'payment.late_rechecked'
                && $log->meta['trigger'] === $trigger && $this->lateKey($log) === $this->lateKey($flag));

            if (! $audited) {
                app(AuditLogService::class)->log(
                    event: 'payment.late_rechecked',
                    module: 'transactions',
                    auditable: $bill,
                    description: "Pembayaran bertanda pada invoice {$bill->invoice} diperiksa ulang dan tetap tidak dicatat.",
                    meta: ['gateway' => $gateway, 'order_id' => $providerId, 'amount' => $amount, 'reference' => $reference, 'booked' => false, 'reason' => $reason, 'trigger' => $trigger],
                );
            }
        }
    }

    /**
     * The normal update of a bill by a notification of its current attempt (or a late one booked as its payment).
     * A tender whose order id matches is updated first (a cashier's own gateway charge); a pay-later sale settles its receivable.
     */
    private function record(Transaction $bill, ?CashierShift $shift, string $gateway, string $providerId, string $newStatus, bool $expired, ?string $reference, mixed $amount, bool $late = false): void
    {
        $excess = 0.0;

        // Split payments: tender-level update when the order id targets one (invoice-{method}[-r{attempt}]).
        // A late payment of a bill whose own gateway charge failed (it blocks nothing, see hasBlockingTenders) settles that tender.
        // Every failed tender is settled: one left failed would keep the whole bill failed after the money was booked.
        $tenders = $late
            ? $bill->tenders()->where('payment_status', TransactionTender::STATUS_FAILED)->get()
            : TransactionTender::where('transaction_id', $bill->id)
                ->whereIn('method', [$gateway, TransactionTender::METHOD_QRIS])
                ->get()
                ->filter(fn (TransactionTender $t) => $providerId === $t->order_reference);

        // A collected rest deleted the failed part's tender; the audit remembers it, so its late success is booked as the
        // part's own paid tender (#530 BR-7/A4). A pending rest tender is left untouched and flags the excess later.
        if ($late && $tenders->isEmpty()) {
            $part = $this->replacedSplitPart($bill, $providerId);

            if ($part) {
                $tenders = collect([$bill->tenders()->create([
                    'method' => $part['method'],
                    'amount' => $part['amount'],
                    'payment_status' => TransactionTender::STATUS_PAID,
                    'payment_reference' => $reference,
                    'paid_at' => now(),
                ])]);
            }
        }

        if ($tenders->isNotEmpty()) {
            foreach ($tenders as $tender) {
                // A paid tender is never rewritten: a callback of another charge that derives the same order id must
                // not unbook money already received (#530 BR-2).
                if ($tender->payment_status === TransactionTender::STATUS_PAID) {
                    continue;
                }

                $tender->update([
                    'payment_status' => $newStatus,
                    'payment_reference' => $reference ?: $tender->payment_reference,
                    'paid_at' => $newStatus === 'paid' ? $tender->paid_at ?? now() : $tender->paid_at,
                ]);
            }

            $all = $bill->tenders()->get();
            // A rest that failed after the paid tenders already covered the sale is stale: it must not fail a sale
            // that owes nothing (#530 BR-3). A pending rest is left, so a transfer still waiting keeps the bill open.
            // Paid > 0: a fully returned sale that took no money must not read as paid (#530).
            $paidTotal = (int) $all->where('payment_status', TransactionTender::STATUS_PAID)->sum('amount');
            // owedTotal() is 0 exactly when tenders plus paid split allocations cover the remaining total.
            $paidCovers = $paidTotal > 0 && $bill->owedTotal() < 1;
            $statuses = $all->when($paidCovers, fn ($tenders) => $tenders->where('payment_status', '!=', TransactionTender::STATUS_FAILED));
            $values = ['payment_status' => app(TransactionTenderService::class)->statusWithShortRule(
                $bill,
                $all,
                app(TransactionTenderService::class)->aggregateStatus(
                    $statuses->map(fn (TransactionTender $t) => ['method' => $t->method, 'payment_status' => $t->payment_status])->all()
                ),
            )];

            // The bill keeps the reference of what was actually booked: a later callback carrying the cashier charge's own
            // reference must not read as a redelivery of this payment (isRedelivery compares against it).
            if ($late) {
                $values['payment_reference'] = $reference ?: $bill->payment_reference;
            }
        } else {
            [$status, $excess] = $newStatus === 'paid' ? $this->settleReceivable($bill, $amount, $gateway) : [$newStatus, 0.0];
            $values = [
                'payment_status' => $status,
                'payment_reference' => $reference ?: $bill->payment_reference,
                ...$this->failureReason($newStatus, $expired),
                ...($late ? ['payment_failure_reason' => null] : []),
            ];
        }

        // The owning shift closed first: its recap is a stored snapshot and stays as it was; the payment is only flagged.
        // A bill settled at the till has moved to an open shift: the forced close that booked it still counts. Called
        // before the payment_method rewrite below, which needs the method as it was (#469). The shift that took the
        // settled tender owns the mark when it is closed (#552); the sale's shift is the fallback for an unstamped one.
        $closedShift = app(TransactionTenderService::class)->flagPaidAfterClose(
            $bill, app(TransactionTenderService::class)->closedShiftOf($tenders) ?? $shift, $values['payment_status'], (int) $amount, $bill->payment_method,
            ['source' => 'webhook', 'gateway' => $gateway, 'order_id' => $providerId],
        );

        // Paid while still open_bill (a failed charge had put it back): name the gateway, or the shift's non-cash total
        // leaves the money out.
        if ($values['payment_status'] === 'paid' && $bill->payment_method === Transaction::METHOD_OPEN_BILL) {
            $values['payment_method'] = $gateway;
        }

        $bill->update($values);

        // The gateway took more than the receivable owed: the balance is booked, the rest must be refunded by hand.
        if ($excess > 0) {
            $this->markLatePayment($bill, 'payment.late_superseded', "Pembayaran gateway invoice {$bill->invoice} melebihi sisa piutang; kelebihan perlu refund manual.", ['gateway' => $gateway, 'order_id' => $providerId, 'amount' => $amount, 'excess' => $excess], $reference);
        }

        // A return completed while this payment waited may have lowered the bill. A late booking already matched what is owed.
        if ($values['payment_status'] === 'paid' && ! $late) {
            app(TransactionTenderService::class)->flagOverpayment(
                $bill,
                is_numeric($amount) ? (int) round((float) $amount) : null,
                ['source' => 'gateway', 'order_id' => $providerId],
            );
        }

        if ($closedShift) {
            Log::info(ucfirst($gateway).' Webhook: paid after shift close', ['provider' => $gateway, 'order_id' => $providerId, 'transaction_id' => $bill->id]);
        }

        Log::info(ucfirst($gateway).' Webhook: Transaction updated', [
            'provider' => $gateway,
            'order_id' => $providerId,
            'payment_reference' => $reference,
            'normalized_status' => $newStatus,
            'verification_result' => 'valid',
        ]);

        // A tender matching a failed or expired order id is a cashier's charge: what it held back is judged again.
        if ($newStatus === 'failed' && $tenders->isNotEmpty()) {
            $this->recheckFlaggedPayments($bill, $shift, $expired ? 'expired' : 'cashier_charge_failed', $this->attemptOf($providerId));
        }
    }

    /** What tells one late payment from another: the gateway reference, the order id when there is none. */
    private function lateKey(AuditLog $log): string
    {
        return (string) (filled($log->meta['reference'] ?? null) ? $log->meta['reference'] : ($log->meta['order_id'] ?? ''));
    }

    /**
     * The gateway reference (the order id when there is none) of every late-payment audit of the bill: the one lookup that
     * tells a redelivery from another payment, for flagging and for clearing the refund marker.
     *
     * @param  array<int, string>  $events
     * @return Collection<int, string>
     */
    private function lateAuditKeys(Transaction $bill, array $events = ['payment.late_superseded', 'payment.late_after_failed']): Collection
    {
        return AuditLog::whereIn('event', $events)
            ->where('auditable_type', $bill->getMorphClass())
            ->where('auditable_id', $bill->id)
            ->get()
            ->map($this->lateKey(...));
    }

    /**
     * A payment that must not be booked. The marker (late_superseded_payment_at) is only the "needs refund" flag and is set once;
     * the audit is written for every distinct gateway reference (the order id when there is none), so a second late payment
     * is not lost behind the first and a redelivery of the same callback is not audited twice. Marker and audit commit together:
     * if the audit fails the redelivery must find both unset. Meta `flagged: false` writes the audit without the marker.
     *
     * @param  array<string, mixed>  $meta
     */
    private function markLatePayment(Transaction $bill, string $event, string $description, array $meta, ?string $reference): void
    {
        $meta = [...$meta, 'reference' => $reference];
        $key = filled($reference) ? $reference : (string) ($meta['order_id'] ?? '');

        [$marked, $audited] = DB::transaction(function () use ($bill, $event, $description, $meta, $key) {
            $marked = ($meta['flagged'] ?? true)
                && Transaction::whereKey($bill->id)->whereNull('late_superseded_payment_at')->update(['late_superseded_payment_at' => now()]);

            $seen = $this->lateAuditKeys($bill, [$event])->contains($key);

            if (! $seen) {
                app(AuditLogService::class)->log(event: $event, module: 'transactions', auditable: $bill, description: $description, meta: $meta);
            }

            return [$marked, ! $seen];
        });

        $gateway = (string) $meta['gateway'];
        Log::warning(ucfirst($gateway).' Webhook: late payment not booked', [
            'provider' => $gateway,
            'order_id' => $meta['order_id'] ?? null,
            'payment_attempt' => $bill->payment_attempt,
            'late_paid_marked' => $marked,
            'late_paid_audited' => $audited,
        ]);
    }

    private function attemptOf(string $providerId): int
    {
        return preg_match('/-r(\d+)$/', $providerId, $matches) ? (int) $matches[1] : 0;
    }

    private function baseInvoice(string $providerId): string
    {
        $providerId = preg_replace('/-r\d+$/', '', $providerId);

        foreach (TransactionTenderService::GATEWAY_METHODS as $method) {
            $suffix = '-'.$method;
            if (str_ends_with($providerId, $suffix)) {
                return substr($providerId, 0, -strlen($suffix));
            }
        }

        return $providerId;
    }
}
