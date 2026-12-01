<?php

namespace App\Services;

use App\Models\BillPayment;
use App\Models\BillPaymentAllocation;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\BillSplitPartItem;
use App\Models\BillSplitTransaction;
use App\Models\Outlet;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pays one part of an open split from the ledger (#427 decision 10): one method, the first payment wins (BR-4),
 * and the money is counted in the shift that took it. Transfer parts arrive with #429.
 */
class BillPaymentService
{
    private const NOT_THIS_TICKET = 'Pembayaran transfer dan online untuk bagian split hadir di #429.';

    public function __construct(
        private readonly TransactionTenderService $tenderService,
        private readonly AuditLogService $auditLogService,
        private readonly CashierShiftService $cashierShiftService,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $tenderInput  exactly one tender (decision 20)
     *
     * @throws ValidationException when the part is not unpaid, the shift is not open, the method is not cash, or the amount does not match
     */
    public function payPart(BillSplitPart $part, array $tenderInput, User $cashier): BillPayment
    {
        return DB::transaction(function () use ($part, $tenderInput, $cashier) {
            // A2's one lock order: shift -> the split's bills by id -> the split and its parts (as cancel does).
            // Read the shift as an ACTIVE shift under the lock, so a close cannot race this payment into a closed recap.
            $shift = $this->cashierShiftService->requireActiveShiftForUser($cashier->id, lockForUpdate: true);

            // A locking read, not a plain pluck: a plain read here would fix the REPEATABLE READ read view before the
            // bills lock, so allocate()'s owedTotal() would miss a payment committed while this waited on that lock.
            $billIds = BillSplitTransaction::where('bill_split_id', $part->bill_split_id)->sharedLock()->pluck('transaction_id')->all();
            $bills = Transaction::whereIn('id', $billIds)->orderBy('id')->lockForUpdate()->get();

            $split = BillSplit::whereKey($part->bill_split_id)->lockForUpdate()->firstOrFail();
            $parts = $split->parts()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $part = $parts->get($part->id);

            // BR-4: the first payment wins. The lock above makes the second cashier see paid here.
            if (! $part || $part->status !== BillSplitPart::STATUS_UNPAID) {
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

            $tender = $this->tender($tenderInput, $part->amount, $shift->warehouse?->outlet);

            $payment = BillPayment::create([
                'outlet_id' => $split->outlet_id ?? $shift->warehouse?->outlet_id,
                'cashier_shift_id' => $shift->id,
                'cashier_id' => $cashier->id,
                'amount' => $part->amount,
                'method' => $tender['method'],
                'status' => BillPayment::STATUS_PAID,
                'cash_received' => $tender['cash_received'],
                'change' => $tender['change'],
                'rounding' => $tender['rounding'],
                'paid_at' => now(),
            ]);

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
                ],
                actor: $cashier,
            );

            return $payment;
        });
    }

    /**
     * An item part's allocation is the part's own rows grouped by sale (#428 §7), not the waterfall: each sale
     * is charged what its items in this part are worth, so a part spanning two sales pays both in proportion.
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     */
    private function allocateByItems(BillPayment $payment, EloquentCollection $bills, BillSplitPart $part): void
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

        // Both checks run before any write: a stale split (a return, or a part paid another way) is refused whole.
        if ((int) $allocations->sum() !== (int) $part->amount) {
            throw ValidationException::withMessages(['part' => __('messages.dine_split.stale')]);
        }

        $owedById = [];
        foreach ($bills as $bill) {
            $owed = $bill->owedTotal();
            if ((int) ($allocations[$bill->id] ?? 0) > $owed) {
                throw ValidationException::withMessages(['part' => __('messages.dine_split.stale')]);
            }
            $owedById[$bill->id] = $owed;
        }

        foreach ($bills as $bill) {
            $take = (int) ($allocations[$bill->id] ?? 0);
            if ($take < 1) {
                continue;
            }

            BillPaymentAllocation::create([
                'bill_payment_id' => $payment->id,
                'transaction_id' => $bill->id,
                'amount' => $take,
            ]);

            if ($take === $owedById[$bill->id]) {
                // The paid hook fires on this update: kitchen already took the order at accept, so it does not run twice.
                $bill->update([
                    'payment_status' => 'paid',
                    'payment_method' => Transaction::METHOD_BILL_SPLIT,
                    'paid_at' => now(),
                ]);
            }
        }
    }

    /**
     * Fill each bill's owed amount in id order until the part's amount is used, the same order as the locks.
     *
     * @param  EloquentCollection<int, Transaction>  $bills
     */
    private function allocate(BillPayment $payment, EloquentCollection $bills): void
    {
        $remaining = $payment->amount;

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

            $remaining -= $take;

            if ($take === $owed) {
                // The paid hook fires on this update: kitchen already took the order at accept, so it does not run twice.
                $bill->update([
                    'payment_status' => 'paid',
                    'payment_method' => Transaction::METHOD_BILL_SPLIT,
                    'paid_at' => now(),
                ]);
            }

            if ($remaining === 0) {
                break;
            }
        }

        // The part's amount always fits the bills' owed total; a gap means a concurrent change we must not swallow.
        if ($remaining > 0) {
            throw ValidationException::withMessages(['part' => 'Jumlah bagian melebihi sisa tagihan.']);
        }
    }

    /**
     * Exactly one cash tender (decision 20). Transfer and gateway methods are #429's (A3), and a part never goes on credit.
     *
     * @param  array<int, array<string, mixed>>  $input
     * @return array{method: string, cash_received: ?int, change: ?int, rounding: int}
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

        // The codebase has no paid-at-once non-cash method: transfer and gateway parts wait, so they arrive with #429.
        if ($method !== TransactionTender::METHOD_CASH) {
            throw ValidationException::withMessages(['tenders' => self::NOT_THIS_TICKET]);
        }

        $normalized = $this->tenderService->normalize($input, $amount, allowEmpty: false, outlet: $outlet);

        return [
            'method' => $normalized[0]['method'],
            'cash_received' => $normalized[0]['cash_received'],
            'change' => $normalized[0]['change'],
            'rounding' => (int) $normalized[0]['rounding'],
        ];
    }
}
