<?php

namespace App\Services;

use App\Models\FixedCost;
use App\Models\Outlet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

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

            $this->auditLogService->log(
                event: 'fixed_cost.created',
                module: 'fixed_costs',
                auditable: $cost,
                description: __('audit.fixed_costs.created'),
                after: Arr::only($cost->attributesToArray(), ['monthly_amount', 'start_month', 'end_month', 'status']),
                meta: ['outlet_id' => $outlet->id, 'outlet' => $outlet->name],
                actor: $actor,
            );

            return $cost;
        });
    }
}
