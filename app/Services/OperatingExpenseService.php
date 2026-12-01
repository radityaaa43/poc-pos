<?php

namespace App\Services;

use App\Models\OperatingExpense;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Records daily operating expenses and totals them (REQ-013). No stock, shift or cash row is ever touched. */
class OperatingExpenseService
{
    public function __construct(private readonly AuditLogService $auditLogService) {}

    /** The business day in the app's time zone (Asia/Jakarta in production). */
    public function today(): string
    {
        return Carbon::now(config('app.timezone'))->toDateString();
    }

    /** The oldest day a record may be dated: the 1st of last month (decision 6). */
    public function minDate(): string
    {
        return Carbon::parse($this->today())->subMonthNoOverflow()->startOfMonth()->toDateString();
    }

    /**
     * Records a validated form. The same client_key returns the first record and writes nothing (AC-03).
     *
     * @param  array{outlet_id: int|string, category: string, expense_date: string, amount: int|string, note?: ?string, client_key: string}  $data
     */
    public function record(array $data, User $user): OperatingExpense
    {
        $first = fn (): ?OperatingExpense => OperatingExpense::where('client_key', $data['client_key'])->first();

        if ($existing = $first()) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($data, $user) {
                $expense = OperatingExpense::create([
                    'outlet_id' => (int) $data['outlet_id'],
                    'category' => $data['category'],
                    'expense_date' => $data['expense_date'],
                    'amount' => (int) $data['amount'],
                    'note' => $data['note'] ?? null,
                    'status' => OperatingExpense::STATUS_RECORDED,
                    'client_key' => $data['client_key'],
                    'created_by' => $user->id,
                ]);

                // The free note never reaches the audit log (AC-09).
                $this->auditLogService->log(
                    event: 'operating_expense.recorded',
                    module: 'expenses',
                    auditable: $expense,
                    description: __('messages.expense.audit_recorded', ['id' => $expense->id]),
                    meta: [
                        'outlet_id' => $expense->outlet_id,
                        'category' => $expense->category,
                        'expense_date' => $data['expense_date'],
                        'amount' => $expense->amount,
                    ],
                    actor: $user,
                );

                return $expense;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two posts of one form at the same moment: the unique client_key picks the winner.
            return $first() ?? throw $e;
        }
    }

    /**
     * Every record dated in the range, whatever its status, minus the records voided in the range (decision 5): a
     * record voided in a later month stays in its own month and reverses in the void's month. Null bound: no bound.
     *
     * @param  array<int, int>  $outletIds
     */
    public function netTotal(array $outletIds, ?string $from, ?string $to): int
    {
        $between = fn (string $column) => OperatingExpense::query()
            ->whereIn('outlet_id', $outletIds)
            ->when($from, fn ($query) => $query->where($column, '>=', $from))
            ->when($to, fn ($query) => $query->where($column, '<=', $to));

        return (int) $between('expense_date')->sum('amount')
            - (int) $between('voided_on')->where('status', OperatingExpense::STATUS_VOIDED)->sum('amount');
    }
}
