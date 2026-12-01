<?php

namespace App\Services\ProfitCost;

use App\Models\PaymentFeeRate;
use App\Models\TransactionTender;
use App\Support\PaymentFee;
use Illuminate\Support\Facades\DB;

/**
 * Biaya transaksi pembayaran (REQ-013): the fee on every payment received, at the rate in force at that outlet on the
 * day it arrived. Read when the report is asked for, so a new rate never rewrites a past fee.
 */
final class PaymentFeeCostLine implements ProfitCostDetail, ProfitCostLine
{
    /** The methods a shop can set a rate for, in the order the screen lists them. */
    private const METHODS = [
        TransactionTender::METHOD_CASH,
        TransactionTender::METHOD_BANK_TRANSFER,
        TransactionTender::METHOD_QRIS,
        TransactionTender::METHOD_MIDTRANS,
        TransactionTender::METHOD_XENDIT,
    ];

    private ?ProfitCostScope $computedFor = null;

    /** @var array{fee: int, detail: array<string, mixed>} */
    private array $computed;

    public function __construct(private readonly PaymentReceipts $receipts) {}

    public function key(): string
    {
        return 'payment_fee';
    }

    /** Hidden under any filter: a fee narrowed to some sales would read as the outlet's whole period. */
    public function amount(ProfitCostScope $scope): ?int
    {
        return $scope->wholeOutlet ? $this->computed($scope)['fee'] : null;
    }

    public function detail(ProfitCostScope $scope): array
    {
        return $this->computed($scope)['detail'];
    }

    /** The figure and its breakdown come from the same reads. */
    private function computed(ProfitCostScope $scope): array
    {
        if ($this->computedFor !== $scope) {
            // One snapshot: a sale that becomes a split between two reads must count once.
            $this->computed = DB::transaction(fn () => $this->compute($scope));
            $this->computedFor = $scope;
        }

        return $this->computed;
    }

    /** @return array{fee: int, detail: array<string, mixed>} */
    private function compute(ProfitCostScope $scope): array
    {
        $rates = PaymentFeeRate::query()->whereIn('outlet_id', $scope->outletIds)->get()
            ->groupBy(fn (PaymentFeeRate $rate) => "{$rate->outlet_id}:{$rate->method}");
        $methods = [];
        $other = ['payments' => 0, 'received' => 0];

        foreach ($this->receipts->between($scope->outletIds, $scope->start, $scope->end) as $receipt) {
            $method = $receipt['method'];
            $received = $receipt['amount'] * $receipt['count'];

            // A gateway's own name for the method (Midtrans `gopay`) has no rate to set.
            if (! in_array($method, self::METHODS, true)) {
                $other['payments'] += $receipt['count'];
                $other['received'] += $received;

                continue;
            }

            $row = $methods[$method] ?? ['method' => $method, 'payments' => 0, 'received' => 0, 'fee' => null];
            $row['payments'] += $receipt['count'];
            $row['received'] += $received;

            $rate = PaymentFeeRate::effectiveOn($rates->get("{$receipt['outlet_id']}:{$method}", collect()), $receipt['day']);
            // `fee` stays null while no payment of the method had a rate: the screen says so instead of "0".
            if ($rate) {
                $row['fee'] = (int) $row['fee']
                    + $receipt['count'] * PaymentFee::of($receipt['amount'], $rate->rate_percent, $rate->fixed_amount);
            }

            $methods[$method] = $row;
        }

        return [
            'fee' => (int) array_sum(array_map(fn (array $row) => (int) $row['fee'], $methods)),
            'detail' => [
                'configured' => $rates->isNotEmpty(),
                'methods' => collect(self::METHODS)->map(fn (string $method) => $methods[$method] ?? null)->filter()->values()->all(),
                'other' => $other,
            ],
        ];
    }
}
