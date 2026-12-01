<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\Outlet;
use App\Models\PaymentFeeRate;

/** Arrange scenarios for the payment-fee rates (`paymentfees.*`, REQ-013). */
class PaymentFees
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        return [
            // An outlet of this feature's own with no rate yet, so no other step's figures carry a fee.
            'paymentfees.outlet' => function (): array {
                $outlet = Outlet::firstOrCreate(
                    ['code' => 'E2E-FEE'],
                    ['name' => 'Outlet E2E Biaya', 'is_active' => true, 'is_sales_enabled' => false],
                );
                PaymentFeeRate::where('outlet_id', $outlet->id)->delete();
                $today = now('Asia/Jakarta');

                return [
                    'id' => $outlet->id,
                    'today' => $today->toDateString(),
                    'tomorrow' => $today->addDay()->toDateString(),
                ];
            },
        ];
    }
}
