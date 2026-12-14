<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The rows of the POS unpaid bill ("Belum Lunas") list: one query, shared by the POS page and the endpoint the browser polls,
 * so the two cannot drift apart.
 */
class OpenBillListService
{
    public function __construct(private OutletAccessService $outletAccessService) {}

    /**
     * `awaiting_online` is the guest paying online (the tender-less pending charge of a dine-in bill); `late_payment` is a
     * payment received too late, to refund by hand.
     */
    public function rowsFor(User $user): Collection
    {
        $warehouses = $this->outletAccessService->warehousesFor($user)->pluck('id');

        $bills = Transaction::openBills()
            ->whereIn('warehouse_id', $warehouses)
            ->with('dineOrder:id,transaction_id,dine_table_id,status', 'dineOrder.table:id,name')
            // 1 or null: lets isAwaitingGuestPayment() answer without a query per row
            ->addSelect(['tenders_exists' => TransactionTender::query()->selectRaw('1')->whereColumn('transaction_tenders.transaction_id', 'transactions.id')->limit(1)])
            // 1 or null: the request died before storing the charge, so there is no QR to show and the row offers Bayar
            ->withAbandonedClaim()
            ->addSelect(['customer_name' => Customer::select('name')->whereColumn('customers.id', 'transactions.customer_id')->limit(1)])
            ->withSum(['salesReturns' => fn ($returns) => $returns->where('status', 'completed')], 'total_return_amount')
            // 1 or null: a bill holding received money asks only the rest (#648)
            ->addSelect(['holds_money' => TransactionTender::query()->selectRaw('1')->whereColumn('transaction_tenders.transaction_id', 'transactions.id')
                ->where('transaction_tenders.payment_status', TransactionTender::STATUS_PAID)->limit(1)])
            ->oldest()
            ->get(['transactions.id', 'invoice', 'grand_total', 'service_charge', 'tax_kind', 'tax_total', 'tax_included', 'tax_included_rate', 'payment_status', 'payment_attempt', 'late_superseded_payment_at', 'transfer_received_amount', 'note', 'order_name', 'transactions.created_at'])
            ->map(fn (Transaction $bill) => [
                'id' => $bill->id,
                'order_id' => $bill->dineOrder?->id,
                'invoice' => $bill->invoice,
                'label' => data_get($bill, 'dineOrder.table.name') ?? $bill->getAttribute('customer_name') ?? $bill->note,
                'table' => $bill->dineOrder?->table?->name,
                'table_id' => $bill->dineOrder?->dine_table_id,
                'order_name' => $bill->order_name,
                'grand_total' => (int) $bill->grand_total,
                // One query set per bill holding money, which are rare.
                'amount' => $bill->getAttribute('holds_money')
                    ? $bill->owedTotal()
                    : max(0, (int) $bill->grand_total - (int) $bill->getAttribute('sales_returns_sum_total_return_amount')),
                // Also after the rest's transfer failed or expired: the money received stays on the bill (#648 BR-5).
                'short' => in_array($bill->payment_status, Transaction::OPEN_BILL_PAYABLE, true) && $bill->transfer_received_amount !== null,
                // REQ-010: what the total already includes, so the cashier sees why it is higher than the items.
                'service_charge' => (int) $bill->service_charge,
                'tax_kind' => $bill->tax_kind,
                'tax_total' => (int) $bill->tax_total,
                'tax_included' => (int) $bill->tax_included,
                'tax_included_rate' => $bill->tax_included_rate === null ? null : (float) $bill->tax_included_rate,
                'order_status' => $bill->dineOrder?->status,
                'pending' => $bill->payment_status === 'pending' && ! $bill->getAttribute('abandoned_claim'),
                // Dine-in only: taking over is DineOrderService::pay, and a pay-later POS sale has no guest charge.
                'awaiting_online' => $bill->dineOrder !== null && $bill->isAwaitingGuestPayment(),
                'late_payment' => $bill->late_superseded_payment_at !== null,
                'created_at' => $bill->created_at->toIso8601String(),
            ]);

        // A partly paid split sale is paid from its receipt in any open shift of the outlet (#530 BR-4). It is not in
        // openBills(): a split with money received holds the close instead (#396), so it is appended here.
        $splits = Transaction::partlyPaidSplit()
            ->whereIn('warehouse_id', $warehouses)
            ->oldest()
            ->get(['transactions.id', 'invoice', 'note', 'grand_total', 'service_charge', 'tax_kind', 'tax_total', 'tax_included', 'tax_included_rate', 'payment_status', 'payment_attempt', 'late_superseded_payment_at', 'discount_approval_status', 'transfer_received_amount', 'transactions.created_at'])
            ->map(fn (Transaction $split) => [
                'id' => $split->id,
                'order_id' => null,
                'invoice' => $split->invoice,
                'label' => $split->note,
                'table' => null,
                'table_id' => null,
                'grand_total' => (int) $split->grand_total,
                'amount' => $split->unpaidAmount(),
                // Same tax columns as the open bills, so the pay modal can word "Termasuk PPN …" for a split too.
                'service_charge' => (int) $split->service_charge,
                'tax_kind' => $split->tax_kind,
                'tax_total' => (int) $split->tax_total,
                'tax_included' => (int) $split->tax_included,
                'tax_included_rate' => $split->tax_included_rate === null ? null : (float) $split->tax_included_rate,
                'order_status' => null,
                'pending' => $split->payment_status === 'pending' && ! $split->tenders()->abandonedClaim()->exists(),
                'awaiting_online' => false,
                'late_payment' => $split->late_superseded_payment_at !== null,
                'created_at' => $split->created_at->toIso8601String(),
                'kind' => 'split',
                // A denied discount's rest is asked for with Bayar selisih (#509), not the generic Bayar sisa.
                'denied' => $split->discount_approval_status === 'denied',
                // A transfer received short (#646) also asks for the difference.
                'short' => in_array($split->payment_status, Transaction::OPEN_BILL_PAYABLE, true) && $split->transfer_received_amount !== null,
            ]);

        return $bills->concat($splits);
    }
}
