<?php

namespace App\Support;

use App\Models\Outlet;
use App\Services\BillSettingsService;

/**
 * The till's cash rounding rule (Pembulatan, REQ-010 decision 7): the cash handed over is the nearest 100 or 500,
 * half up, and the difference is recorded apart from the sale. The only place the rule lives on the server; the
 * page mirrors it in `resources/js/Utils/cashRounding.js`.
 */
final class CashRounding
{
    /** The outlet's configured unit: 0 (off), 100 or 500. */
    public static function unitFor(?Outlet $outlet): int
    {
        return app(BillSettingsService::class)->get($outlet)['cash_rounding_unit'];
    }

    /**
     * The signed difference between the amount owed and the cash due: +250 for 47,250 at a 500 unit, -240 for
     * 47,240. Zero for a non-cash amount or an outlet without rounding, and a positive amount never rounds to 0.
     */
    public static function adjustment(int $amount, int $unit): int
    {
        if ($unit <= 0 || $amount <= 0) {
            return 0;
        }

        $due = max(intdiv($amount + intdiv($unit, 2), $unit) * $unit, $unit);

        return $due - $amount;
    }
}
