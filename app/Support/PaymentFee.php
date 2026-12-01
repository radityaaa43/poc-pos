<?php

namespace App\Support;

/**
 * What one payment costs the shop (REQ-013): a percent of the amount, rounded half up to whole rupiah, plus a fixed
 * part. Always per payment, never on a total. The rate screen mirrors it in `resources/js/Utils/paymentFee.js`.
 */
final class PaymentFee
{
    public static function of(int $amount, float|string $ratePercent, int $fixedAmount): int
    {
        // Hundredths of a percent keep the money math in integers (0.29 * 100 is 28.999… as a float).
        $basisPoints = (int) round((float) $ratePercent * 100);

        return intdiv($amount * $basisPoints + 5000, 10000) + $fixedAmount;
    }
}
