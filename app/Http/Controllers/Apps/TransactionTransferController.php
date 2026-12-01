<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\AuditLogService;
use App\Services\OutletAccessService;
use App\Services\TransactionTenderService;
use Illuminate\Http\Request;

/**
 * What a user does with a waiting bank transfer.
 * Its own controller because TransactionController is at its file length limit.
 */
class TransactionTransferController extends Controller
{
    public function __construct(
        protected readonly TransactionTenderService $tenderService,
        protected readonly OutletAccessService $outletAccessService,
        protected readonly AuditLogService $auditLogService,
    ) {}

    /** Confirm it with what the bank shows (#507). A pay-now sale takes a short receipt as a part payment (#646). */
    public function confirm(Request $request, Transaction $transaction)
    {
        $this->ensureAccess($request, $transaction);

        if ($transaction->payment_status === 'paid') {
            return redirect()
                ->back()
                ->with('error', 'Transaksi sudah dibayar.');
        }

        if (! $this->tenderService->hasTransfer($transaction)) {
            return redirect()
                ->back()
                ->with('error', 'Hanya transaksi transfer bank yang dapat dikonfirmasi pembayarannya.');
        }

        if (! $this->tenderService->bankAccountIdFor($transaction)) {
            return redirect()
                ->back()
                ->with('error', 'Transaksi transfer bank belum memiliki rekening tujuan.');
        }

        if (! $this->tenderService->canConfirmTransfer($transaction)) {
            return redirect()
                ->back()
                ->with('error', 'Status transaksi tidak dapat dikonfirmasi saat ini.');
        }

        $beforeStatus = $transaction->payment_status;
        $methodBefore = $transaction->payment_method;
        $asked = $this->tenderService->transferDue($transaction);
        $newStatus = $this->tenderService->confirmTransfer($transaction, $request->input('received_amount'), $request->user());
        $meta = $this->tenderService->confirmationMeta($transaction, $methodBefore, $asked, $request->input('received_amount'));

        $this->auditLogService->log(
            event: 'transaction.payment_confirmed',
            module: 'transactions',
            auditable: $transaction,
            description: "Pembayaran untuk invoice {$transaction->invoice} dikonfirmasi.",
            before: [
                'invoice' => $transaction->invoice,
                'payment_method' => $methodBefore,
                'payment_status' => $beforeStatus,
                'bank_account_id' => $transaction->bank_account_id,
            ],
            after: [
                'invoice' => $transaction->invoice,
                'payment_method' => $transaction->payment_method,
                'payment_status' => $newStatus,
                'bank_account_id' => $transaction->bank_account_id,
            ],
            meta: [
                'invoice' => $transaction->invoice,
                'bank_account_id' => $transaction->bank_account_id,
                ...$meta,
            ],
        );

        $rupiah = fn (int $amount) => number_format($amount, 0, ',', '.');

        return redirect()
            ->back()
            ->with('success', $meta['short']
                ? __('messages.transactions.partial_received', [
                    'invoice' => $transaction->invoice,
                    'received' => $rupiah($meta['received']),
                    'asked' => $rupiah($asked),
                    'rest' => $rupiah($transaction->unpaidAmount()),
                ])
                : "Pembayaran untuk invoice {$transaction->invoice} berhasil dikonfirmasi.");
    }

    /** Reject it with a reason (#599 BR-5). */
    public function reject(Request $request, Transaction $transaction)
    {
        $this->ensureAccess($request, $transaction);

        $this->tenderService->rejectTransfer($transaction, $request->user(), $request->input('reason'));

        return redirect()
            ->back()
            ->with('success', __('messages.transactions.transfer_rejected', ['invoice' => $transaction->invoice]));
    }

    private function ensureAccess(Request $request, Transaction $transaction): void
    {
        $warehouse = $transaction->warehouse_id ? $transaction->warehouse : null;
        abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 404);
    }
}
