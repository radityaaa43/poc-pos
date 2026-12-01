<?php

namespace App\Services;

use App\Models\FixedCost;
use App\Models\Outlet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of an outlet's fixed costs (REQ-013); every change is audited.
 */
class FixedCostService
{
    public function __construct(private readonly AuditLogService $auditLogService) {}

    /** The first day of the running month, in the business time zone (WIB). */
    public static function currentMonth(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Jakarta')->startOfMonth();
    }

    /**
     * Adds a cost from its start month. The caller has validated the input and the outlet.
     *
     * @param  array{outlet_id: int, name: string, monthly_amount: int, start_month: string, end_month?: ?string}  $data  months as Y-m
     */
    public function create(array $data, User $actor): FixedCost
    {
        // Read before the transaction: it only names the outlet in the audit entry.
        $outlet = Outlet::findOrFail($data['outlet_id']);

        return DB::transaction(function () use ($data, $actor, $outlet) {
            $cost = FixedCost::create([
                'outlet_id' => $outlet->id,
                'name' => $data['name'],
                'monthly_amount' => $data['monthly_amount'],
                'start_month' => $data['start_month'].'-01',
                'end_month' => isset($data['end_month']) ? $data['end_month'].'-01' : null,
                'status' => FixedCost::STATUS_ACTIVE,
                'created_by' => $actor->id,
            ]);

            $this->audit('created', $cost, null, $this->values($cost), ['outlet_id' => $outlet->id, 'outlet' => $outlet->name], $actor);

            return $cost;
        });
    }

    /**
     * Ubah nominal mulai bulan X (AC-13): the new amount runs from X on a new row. After the start month the old
     * row ends the month before; from the start month itself it is cancelled as replaced. No gap either way.
     *
     * @param  string  $month  X as Y-m
     */
    public function changeAmount(FixedCost $cost, int $amount, string $month, User $actor): void
    {
        $this->onLockedRow($cost, function (FixedCost $row, array $meta) use ($amount, $month, $actor) {
            $current = self::currentMonth()->toDateString();
            $from = $month.'-01';
            $start = $row->start_month->toDateString();
            $end = $row->end_month?->toDateString();
            $replace = $from === $start;

            $this->refuseUnless($row->isOpen($current), 'closed');
            $this->refuseUnless($amount !== $row->monthly_amount, 'same_amount');
            $this->refuseUnless($end === null || $from <= $end, 'after_end');
            $this->refuseUnless($replace ? $row->startsSinceLastMonth($current) : $from > $start && $from >= $current, 'change_month');

            $before = $this->values($row);

            if ($replace) {
                $this->markCancelled($row, __('messages.fixed_costs.replaced'), $actor);
            } else {
                $row->forceFill([
                    'end_month' => CarbonImmutable::parse($from)->subMonth()->toDateString(),
                    'status' => FixedCost::STATUS_ENDED,
                ])->save();
            }

            $next = FixedCost::create([
                'outlet_id' => $row->outlet_id,
                'name' => $row->name,
                'monthly_amount' => $amount,
                'start_month' => $from,
                'end_month' => $end,
                'status' => FixedCost::STATUS_ACTIVE,
                'created_by' => $actor->id,
            ]);

            $this->audit('amount_changed', $row, $before, $this->values($next), $meta + [
                'mode' => $replace ? 'replace' : 'forward', 'old_id' => $row->id, 'new_id' => $next->id,
            ], $actor);
        });
    }

    /**
     * Akhiri (AC-14): the cost's last month, this month or later, and never later than the end it already has.
     *
     * @param  string  $month  as Y-m
     */
    public function end(FixedCost $cost, string $month, User $actor): void
    {
        $this->onLockedRow($cost, function (FixedCost $row, array $meta) use ($month, $actor) {
            $current = self::currentMonth()->toDateString();
            $until = $month.'-01';
            $end = $row->end_month?->toDateString();

            $this->refuseUnless($row->isOpen($current), 'closed');
            $this->refuseUnless($until >= max($current, $row->start_month->toDateString()), 'end_past');
            $this->refuseUnless($end === null || $until < $end, 'end_later');

            $before = $this->values($row);
            $row->forceFill(['end_month' => $until, 'status' => FixedCost::STATUS_ENDED])->save();

            $this->audit('ended', $row, $before, $this->values($row), $meta, $actor);
        });
    }

    /** Batalkan (AC-15): the cost was a mistake and never counts. An older one is ended instead. */
    public function cancel(FixedCost $cost, string $reason, User $actor): void
    {
        $this->onLockedRow($cost, function (FixedCost $row, array $meta) use ($reason, $actor) {
            $this->refuseUnless($row->status === FixedCost::STATUS_ACTIVE, 'closed');
            $this->refuseUnless($row->canCancel(self::currentMonth()->toDateString()), 'cancel_old');

            $before = $this->values($row);
            $this->markCancelled($row, $reason, $actor);

            $this->audit('cancelled', $row, $before, $this->values($row), $meta + ['reason' => $reason], $actor);
        });
    }

    /**
     * Reads the row again under a lock before any check, so two users cannot both act on it.
     *
     * @param  Closure(FixedCost, array{outlet_id: int, outlet: string}): void  $change
     */
    private function onLockedRow(FixedCost $cost, Closure $change): void
    {
        // Read before the transaction: it only names the outlet in the audit entry.
        $outlet = Outlet::findOrFail($cost->outlet_id);
        $meta = ['outlet_id' => $outlet->id, 'outlet' => $outlet->name];

        DB::transaction(fn () => $change(FixedCost::whereKey($cost->id)->lockForUpdate()->firstOrFail(), $meta));
    }

    private function refuseUnless(bool $allowed, string $reason): void
    {
        if (! $allowed) {
            throw ValidationException::withMessages(['fixed_cost' => __("messages.fixed_costs.{$reason}")]);
        }
    }

    private function markCancelled(FixedCost $row, string $reason, User $actor): void
    {
        $row->forceFill([
            'status' => FixedCost::STATUS_CANCELLED, 'cancel_reason' => $reason,
            'cancelled_by' => $actor->id, 'cancelled_at' => now(),
        ])->save();
    }

    /** @return array<string, mixed> what an audit entry keeps of a row (AC-17) */
    private function values(FixedCost $row): array
    {
        return Arr::only($row->attributesToArray(), ['monthly_amount', 'start_month', 'end_month', 'status']);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $meta
     */
    private function audit(string $event, FixedCost $row, ?array $before, array $after, array $meta, User $actor): void
    {
        $this->auditLogService->log(
            event: "fixed_cost.{$event}",
            module: 'fixed_costs',
            auditable: $row,
            description: __("audit.fixed_costs.{$event}"),
            before: $before,
            after: $after,
            meta: $meta,
            actor: $actor,
        );
    }
}
