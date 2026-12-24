<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\Customer;
use App\Models\DiscountApprovalLog;
use App\Models\Outlet;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Services\AuditLogService;
use App\Services\BillTotalService;
use App\Services\CreditApprovalService;
use App\Services\LoyaltyService;
use App\Services\OutletAccessService;
use App\Services\ProfitLedgerService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DiscountApprovalController extends Controller
{
    public function __construct(
        protected readonly AuditLogService $auditLogService,
        protected readonly OutletAccessService $outletAccessService
    ) {}

    /** The approval queue: discounts and credit exceptions, each only for the viewer who may decide it (null: hidden). */
    public function pending(CreditApprovalService $creditApprovals)
    {
        $user = request()->user();
        $warehouseIds = $this->outletAccessService->warehousesFor(request()->user())->pluck('id');
        $includeLegacy = Outlet::active()->count() <= 1;

        $pending = Transaction::where('discount_approval_status', 'pending')
            ->where(function ($query) use ($warehouseIds, $includeLegacy) {
                if ($warehouseIds->isEmpty()) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn('warehouse_id', $warehouseIds);
                    if ($includeLegacy) {
                        $query->orWhereNull('warehouse_id');
                    }
                }
            })
            ->with(['cashier:id,name', 'customer:id,name', 'cashierShift:id,opened_at'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'invoice' => $t->invoice,
                'cashier' => $t->cashier?->name,
                'customer' => $t->customer?->name ?? 'Umum',
                'discount' => (int) $t->discount,
                'grand_total' => (int) $t->grand_total,
                'created_at' => $t->created_at?->toISOString(),
            ]);

        return Inertia::render('Dashboard/DiscountApprovals', [
            'pendingTransactions' => $user->can('discounts-approve') ? $pending : null,
            'creditRequests' => $user->can('customers-credit-approve') ? $creditApprovals->pendingFor($user) : null,
        ]);
    }

    public function approve(Transaction $transaction)
    {
        abort_if($transaction->discount_approval_status !== 'pending', 404);
        $this->ensureOutletAccess($transaction);

        $this->logAndUpdate($transaction, 'approved');

        return back()->with('success', 'Diskon disetujui.');
    }

    public function deny(Request $request, Transaction $transaction)
    {
        abort_if($transaction->discount_approval_status !== 'pending', 404);
        $this->ensureOutletAccess($transaction);

        $this->logAndUpdate($transaction, 'denied', $request->notes);

        return back()->with('success', 'Diskon ditolak.');
    }

    protected function ensureOutletAccess(Transaction $transaction): void
    {
        abort_unless(
            $this->outletAccessService->canUseWarehouse(request()->user(), $transaction->warehouse),
            404
        );
    }

    protected function logAndUpdate(Transaction $transaction, string $status, ?string $notes = null): void
    {
        $loyaltyDelta = 0;

        \DB::transaction(function () use (&$transaction, $status, $notes, &$loyaltyDelta) {
            // A denial also touches the customer: lock the shift then the customer first, the team order
            // shift → customer → receivable → sale (#494), so a return on the same sale cannot deadlock against it.
            if ($status === 'denied' && $transaction->customer_id) {
                CashierShift::whereKey($transaction->cashier_shift_id)->lockForUpdate()->value('id');
                Customer::whereKey($transaction->customer_id)->lockForUpdate()->value('id');
            }

            // Receivable before its sale, the lock order of receivable payments, returns and the payment webhook.
            $receivableId = Receivable::where('transaction_id', $transaction->id)->value('id');
            $receivable = $receivableId ? Receivable::whereKey($receivableId)->lockForUpdate()->first() : null;
            // Read again under the lock: a second answer must find the sale already answered.
            $transaction = Transaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            abort_if($transaction->discount_approval_status !== 'pending', 404);

            // ponytail: approval only settles the approval state — payment stays tied to the actual method.
            // grand_total already excludes the manual discount (LoyaltyService), so denying restores the bill.
            // Only a sale still waiting for its money takes the status its method implies (#567): any other state —
            // paid, failed, expired — is a fact about the payment that an approval must not rewrite.
            $paymentStatus = in_array($transaction->payment_status, ['pending_approval', 'pending'], true)
                ? match ($transaction->payment_method) {
                    'cash' => 'paid',
                    'pay_later' => 'unpaid',
                    // A split paid in cash only was paid at checkout (#729): the approval keeps it paid, so the kitchen takes it in.
                    // Locking read, for the same snapshot reason as keepReceivedMoney().
                    'split' => $this->allTendersPaid($transaction) ? 'paid' : 'pending',
                    default => 'pending',
                }
            : $transaction->payment_status;

            $updates = [
                'discount_approval_status' => $status,
                'discount_approved_by' => auth()->id(),
                'discount_approved_at' => now(),
            ];

            $deniedDiscount = (int) $transaction->discount;

            if ($status === 'denied') {
                $updates['discount'] = 0;
                $updates['payment_status'] = 'unpaid';
                if ($deniedDiscount > 0) {
                    $updates += app(BillTotalService::class)->restore($transaction, $deniedDiscount);
                }
                $updates += $this->keepReceivedMoney($transaction);
            } else {
                $updates['payment_status'] = $paymentStatus;
            }

            // A pay-later sale owes the difference too (BR-6); a receivable already paid off is open again.
            if ($receivable && isset($updates['grand_total'])) {
                $receivable->total += $updates['grand_total'] - $transaction->grand_total;
                if ($receivable->status === 'paid' && $receivable->remaining > 0) {
                    $receivable->status = $receivable->due_date && today()->gt($receivable->due_date) ? 'overdue' : 'partial';
                }
                $receivable->save();
            }

            $oldGrandTotal = (int) $transaction->grand_total;
            $transaction->update($updates);

            // A denied discount raises the bill: loyalty follows the recomputed total (#508). Lock the shift then the
            // customer, in #494's order, and add the difference's points and total spent inside the same transaction.
            if ($status === 'denied' && isset($updates['grand_total']) && $transaction->customer_id) {
                $loyaltyDelta = (int) $updates['grand_total'] - $oldGrandTotal;
                if ($loyaltyDelta > 0) {
                    app(LoyaltyService::class)->awardAfterDenial($transaction, $oldGrandTotal, (int) $updates['grand_total']);
                }
            }

            // The customer never got that discount: rebuild the sale's recorded profit from the restored bill (#570 BR-6).
            if ($status === 'denied') {
                app(ProfitLedgerService::class)->rebuildFor($transaction);
            }

            DiscountApprovalLog::where('transaction_id', $transaction->id)
                ->where('status', 'pending')
                ->update([
                    'status' => $status,
                    'responded_by' => auth()->id(),
                    'responded_at' => now(),
                    'notes' => $notes,
                ]);
        });

        $this->auditLogService->log(
            event: 'discount_approval.'.$status,
            module: 'transactions',
            auditable: $transaction,
            description: "Diskon transaksi {$transaction->invoice} di".($status === 'approved' ? 'setujui' : 'tolak'),
            after: ['discount_approval_status' => $status],
        );

        if ($loyaltyDelta > 0) {
            $this->auditLogService->log(
                event: 'loyalty.discount_denied_adjustment',
                module: 'customers',
                auditable: $transaction,
                description: "Poin dan total belanja pelanggan disesuaikan setelah diskon ditolak pada transaksi {$transaction->invoice}.",
                meta: ['customer_id' => $transaction->customer_id, 'difference' => $loyaltyDelta],
            );
        }
    }

    private function allTendersPaid(Transaction $sale): bool
    {
        $tenders = $sale->tenders()->lockForUpdate()->get();

        return $tenders->isNotEmpty() && $tenders->every(fn (TransactionTender $tender) => $tender->payment_status === TransactionTender::STATUS_PAID);
    }

    /**
     * #509 (BR-1, BR-2): money already received stays in the recap under the method it came in after a denial. Record it
     * as a paid tender in the sale's own shift when the sale has none, then count the sale by its tenders (the split rules
     * of #530) instead of by a grand total it no longer matches, so the rest is collected with Bayar selisih. A credit or
     * dine bill keeps its own collection flow.
     *
     * @return array<string, mixed>
     */
    private function keepReceivedMoney(Transaction $sale): array
    {
        if ($sale->is_pay_later || in_array($sale->payment_method, ['pay_later', Transaction::METHOD_OPEN_BILL], true)
            || $sale->receivable()->exists() || $sale->dineOrder()->exists()) {
            return [];
        }

        // Locking read: the denial holds the sale row, but the transaction's snapshot was fixed by the plain read
        // above, so a transfer confirmed meanwhile must be read under the lock or it is mistaken for pending and
        // recorded a second time (verifier finding 2, MySQL REPEATABLE READ).
        $paidTenders = $sale->tenders()->where('payment_status', TransactionTender::STATUS_PAID)->lockForUpdate()->get();
        $received = (int) $paidTenders->sum('amount');

        // A sale from before tenders: a paid sale collected its total; a cash sale waiting for approval holds the cash
        // taken. Cash beyond the bill was change, so it never counts as received.
        if ($paidTenders->isEmpty()) {
            $received = match (true) {
                $sale->payment_method === 'split' => 0,
                $sale->payment_status === 'paid' => (int) $sale->grand_total,
                // REQ-010: the rounding in `cash − change` is not part of what the bill received; the tender keeps it
                // apart, so a rounding down is not counted twice.
                $sale->payment_method === 'cash' && $sale->payment_status === 'pending_approval' => max(0, min((int) $sale->grand_total, (int) $sale->cash - (int) $sale->change - (int) $sale->cash_rounding)),
                default => 0,
            };
        }

        if ($received < 1) {
            return [];
        }

        if ($paidTenders->isEmpty() && $sale->payment_method !== 'split') {
            $sale->tenders()->create([
                'method' => $sale->payment_method,
                'amount' => $received,
                // The cash taken is in the drawer; the split's cash column sums the tenders (#530).
                'cash_received' => $sale->payment_method === 'cash' ? $received : null,
                // REQ-010: the till's rounding is in the drawer with this money; without it the recap's ledger term
                // (and a later collect-rest) would drop it.
                'rounding' => (int) $sale->cash_rounding,
                'cashier_shift_id' => $sale->cashier_shift_id,
                'payment_status' => TransactionTender::STATUS_PAID,
                // No paid_at: checkout's own cash tenders carry none, and lateAmount() would count this money as
                // arriving after a closed shift even though it was taken at the till (#531, verifier finding 1).
            ]);
        }

        return $sale->payment_method === 'split' ? [] : ['payment_method' => 'split'];
    }
}
