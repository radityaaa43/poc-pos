<?php

namespace App\Services;

use App\Models\CreditApprovalRequest;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Read-only credit exception report (#543): the approved credit exceptions of one outlet and month,
 * read from credit_approval_requests. No payload, no money moves.
 */
class CreditExceptionReportService
{
    /**
     * @param  array<int, int>  $warehouseIds
     * @return LengthAwarePaginator<int, array{id: int, date: string|null, customer: string|null, cashier: string|null, approver: string|null, amount: int, remaining_limit: int, over_by: int|null, overdue: bool, reason: string|null}>
     */
    public function forMonth(array $warehouseIds, CarbonInterface $from, CarbonInterface $to, int $perPage): LengthAwarePaginator
    {
        return CreditApprovalRequest::query()
            // Column whitelist on purpose: payload holds the customer NPWP and a note, which this page never shows.
            ->select(['id', 'customer_id', 'cashier_id', 'decided_by', 'warehouse_id', 'amount', 'reason_code', 'remaining_limit', 'decision_reason', 'decided_at'])
            ->with(['customer:id,name', 'cashier:id,name', 'decider:id,name'])
            ->where('status', CreditApprovalRequest::APPROVED)
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereBetween('decided_at', [$from, $to])
            ->orderByDesc('decided_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (CreditApprovalRequest $request): array => [
                'id' => $request->id,
                'date' => $request->decided_at?->toIso8601String(),
                'customer' => $request->customer?->name,
                'cashier' => $request->cashier?->name,
                'approver' => $request->decider?->name,
                'amount' => $request->amount,
                'remaining_limit' => $request->remaining_limit,
                // Over by only applies to an over-limit exception; an overdue one was within the limit.
                'over_by' => $request->reason_code === 'credit_limit_exceeded' ? max(0, $request->amount - $request->remaining_limit) : null,
                'overdue' => $request->reason_code === 'credit_overdue',
                'reason' => $request->decision_reason,
            ]);
    }
}
