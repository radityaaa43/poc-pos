<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\Warehouse;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** REQ-010 success metrics (#691): cash difference before and after rounding, and outlets using bill rules. Read only. */
class CashRoundingMetricService
{
    private const DAYS = 30;

    public function __construct(private readonly BillSettingsService $billSettings) {}

    /**
     * `off`: rounding is off now. `unknown`: it is on, but no audit records the switch-on. `on`: the 30 days before the
     * newest switch-on (0 → 100 or 500) against that day and the 29 after it, in the app timezone.
     *
     * @return array{state: string, started_on?: string, after_days?: int, before?: array<string, int|null>, after?: array<string, int|null>}
     */
    public function summary(Builder $visibleShifts, Outlet $outlet, CarbonInterface $today): array
    {
        if ($this->billSettings->get($outlet)['cash_rounding_unit'] === 0) {
            return ['state' => 'off'];
        }

        // Filtered in PHP: an outlet has few bill-setting audits, and JSON paths compare differently per database.
        $switchedOn = AuditLog::query()
            ->where('auditable_type', $outlet->getMorphClass())
            ->where('auditable_id', $outlet->id)
            ->where('event', 'outlet.bill_settings_updated')
            ->orderByDesc('id')
            ->get(['id', 'before', 'after', 'created_at'])
            ->first(fn (AuditLog $audit) => ($audit->before['cash_rounding_unit'] ?? null) === 0
                && in_array($audit->after['cash_rounding_unit'] ?? null, [100, 500], true));

        if (! $switchedOn) {
            return ['state' => 'unknown'];
        }

        $start = $switchedOn->created_at->copy()->setTimezone($today->getTimezone())->startOfDay();
        $tomorrow = $today->copy()->startOfDay()->addDay();
        $end = $start->copy()->addDays(self::DAYS)->min($tomorrow);
        $warehouseIds = Warehouse::where('outlet_id', $outlet->id)->pluck('id')->all();

        return [
            'state' => 'on',
            'started_on' => $start->format('Y-m-d'),
            'after_days' => min(self::DAYS, (int) round($start->diffInDays($tomorrow))),
            'before' => $this->period($visibleShifts, $warehouseIds, $start->copy()->subDays(self::DAYS), $start),
            'after' => $this->period($visibleShifts, $warehouseIds, $start, $end),
        ];
    }

    /**
     * How many of these outlets have a service charge or PB1 on now.
     *
     * @return array{using: int, total: int}
     */
    public function billRuleOutlets(Collection $outlets): array
    {
        // shortcut: one query per outlet, switch to one grouped Setting query if outlets reach hundreds.
        $using = $outlets->filter(function (Outlet $outlet): bool {
            $settings = $this->billSettings->get($outlet);

            return $settings['service_charge_rate'] > 0 || $settings['tax_kind'] === 'pb1';
        });

        return ['using' => $using->count(), 'total' => $outlets->count()];
    }

    /**
     * The shifts closed in [from, to) that counted their cash; the two figures are null when none did.
     *
     * @param  array<int, int>  $warehouseIds
     * @return array{shifts: int, average_difference: int|null, with_difference: int|null}
     */
    private function period(Builder $visibleShifts, array $warehouseIds, CarbonInterface $from, CarbonInterface $to): array
    {
        $row = (clone $visibleShifts)
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('status', [CashierShift::STATUS_CLOSED, CashierShift::STATUS_FORCE_CLOSED])
            ->whereNotNull('actual_cash')
            ->where('closed_at', '>=', $from)
            ->where('closed_at', '<', $to)
            ->toBase()
            ->selectRaw('count(*) as shifts, avg(abs(cash_difference)) as average_difference, sum(case when cash_difference <> 0 then 1 else 0 end) as with_difference')
            ->first();

        $shifts = (int) $row->shifts;

        return [
            'shifts' => $shifts,
            'average_difference' => $shifts > 0 ? (int) round((float) $row->average_difference) : null,
            'with_difference' => $shifts > 0 ? (int) $row->with_difference : null,
        ];
    }
}
