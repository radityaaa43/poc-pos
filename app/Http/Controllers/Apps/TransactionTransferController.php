<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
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
    ) {}

    /** Reject it with a reason (#599 BR-5). */
    public function reject(Request $request, Transaction $transaction)
    {
        $warehouse = $transaction->warehouse_id ? $transaction->warehouse : null;
        abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 404);

        $this->tenderService->rejectTransfer($transaction, $request->user(), $request->input('reason'));

        return redirect()
            ->back()
            ->with('success', __('messages.transactions.transfer_rejected', ['invoice' => $transaction->invoice]));
    }
}
