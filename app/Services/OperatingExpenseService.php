<?php

namespace App\Services;

use App\Models\OperatingExpense;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Records, voids and totals daily operating expenses (REQ-013). No stock, shift or cash row is ever touched. */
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
     * Records a validated form. The same user sending the same client_key for the same outlet gets the first record
     * back and writes nothing (AC-03); anyone else's key is refused.
     *
     * @param  array{outlet_id: int|string, category: string, expense_date: string, amount: int|string, note?: ?string, client_key: string}  $data
     */
    public function record(array $data, User $user): OperatingExpense
    {
        $first = fn (): ?OperatingExpense => OperatingExpense::where('client_key', $data['client_key'])
            ->where('outlet_id', (int) $data['outlet_id'])
            ->where('created_by', $user->id)
            ->first();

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
        } catch (UniqueConstraintViolationException) {
            // Two posts of one form at the same moment: the unique client_key picks the winner.
            return $first() ?? throw ValidationException::withMessages(['client_key' => __('messages.expense.key_invalid')]);
        }
    }

    /** Voids a recorded expense with a reason; the reversal lands in today's period (decision 5). */
    public function voidExpense(OperatingExpense $expense, User $user, string $reason): void
    {
        DB::transaction(function () use ($expense, $user, $reason) {
            // The lock is the transaction's first read, so a second void sees the first one's commit.
            $locked = OperatingExpense::whereKey($expense->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== OperatingExpense::STATUS_RECORDED) {
                throw ValidationException::withMessages([
                    'expense' => __('messages.expense.already_voided', ['name' => $locked->voider->name ?? '-']),
                ]);
            }

            $voidedOn = $this->today();
            $locked->forceFill([
                'status' => OperatingExpense::STATUS_VOIDED,
                'voided_by' => $user->id,
                'voided_at' => now(),
                'voided_on' => $voidedOn,
                'void_reason' => $reason,
            ])->save();

            $this->auditLogService->log(
                event: 'operating_expense.voided',
                module: 'expenses',
                auditable: $locked,
                description: __('messages.expense.audit_voided', ['id' => $locked->id]),
                meta: [
                    'outlet_id' => $locked->outlet_id,
                    'category' => $locked->category,
                    'expense_date' => $locked->expense_date->toDateString(),
                    'amount' => $locked->amount,
                    'reason' => $reason,
                    'voided_on' => $voidedOn,
                ],
                actor: $user,
            );
        }, 3);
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
