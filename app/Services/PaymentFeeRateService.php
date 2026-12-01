<?php

namespace App\Services;

use App\Models\PaymentFeeRate;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PaymentFeeRateService
{
    private const AUDITED = ['outlet_id', 'method', 'rate_percent', 'fixed_amount', 'effective_from'];

    public function __construct(private readonly AuditLogService $auditLogService) {}

    /**
     * Every method with the rate in force today and its history, newest first. No outlet gives empty histories.
     *
     * @return list<array{method: string, current: ?PaymentFeeRate, history: Collection<int, PaymentFeeRate>}>
     */
    public function methodsFor(?int $outletId, string $today): array
    {
        $rates = PaymentFeeRate::query()
            ->where('outlet_id', $outletId)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get(['id', 'method', 'rate_percent', 'fixed_amount', 'effective_from']);

        return array_map(function (string $method) use ($rates, $today) {
            $history = $rates->where('method', $method)->values();

            return ['method' => $method, 'current' => PaymentFeeRate::effectiveOn($history, $today), 'history' => $history];
        }, TransactionTenderService::METHODS);
    }

    /**
     * Adds a rate row and its audit entry together. Rows are never updated, so there is nothing to lock.
     *
     * @param  array{outlet_id: int|string, method: string, rate_percent: float|string, fixed_amount: int|string, effective_from: string}  $data
     */
    public function save(array $data, User $user): PaymentFeeRate
    {
        return DB::transaction(function () use ($data, $user) {
            $previous = PaymentFeeRate::query()
                ->where('outlet_id', $data['outlet_id'])
                ->where('method', $data['method'])
                ->latest('id')
                ->first();

            $rate = PaymentFeeRate::create($data + ['created_by' => $user->id]);

            $this->auditLogService->log(
                event: 'payment_fee_rate.created',
                module: 'payment_fees',
                auditable: $rate,
                description: 'Tarif biaya pembayaran disimpan',
                before: $previous?->only(self::AUDITED),
                after: $rate->only(self::AUDITED),
            );

            return $rate;
        });
    }
}
