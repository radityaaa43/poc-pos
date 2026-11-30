<?php

namespace App\Services;

use App\Exceptions\PaymentGatewayException;
use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\BillSplitTransaction;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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
        private readonly TransactionTenderService $tenderService,
        private readonly PaymentGatewayManager $gatewayManager,
        private readonly AuditLogService $auditLogService,
        private readonly CashierShiftService $cashierShiftService,
    ) {}

    /**
     * Claim a gateway charge for a part: open shift -> the part -> the split -> the split's bills by id (the A2/#427
     * order), no network call. Inserts one pending row and returns it with the locked models the charge needs.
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

            $lockedPart = BillSplitPart::whereKey($part->id)->lockForUpdate()->firstOrFail();
            $split = BillSplit::whereKey($lockedPart->bill_split_id)->lockForUpdate()->firstOrFail();
            $billIds = BillSplitTransaction::where('bill_split_id', $split->id)->sharedLock()->pluck('transaction_id')->all();
            $bills = Transaction::whereIn('id', $billIds)->orderBy('id')->lockForUpdate()->get();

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
            $lockedPart->payments()
                ->whereIn('method', TransactionTenderService::GATEWAY_METHODS)
                ->where('status', BillPayment::STATUS_PENDING)
                ->where('created_at', '<=', now()->subMinutes(BillPayment::GATEWAY_STALE_MINUTES))
                ->update(['status' => BillPayment::STATUS_FAILED, 'failure_reason' => BillPayment::FAILURE_EXPIRED]);
            if ($lockedPart->payments()->live()->exists()) {
                throw ValidationException::withMessages(['part' => 'Bagian ini sedang menunggu pembayaran gateway.']);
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
}
