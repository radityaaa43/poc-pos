<?php

namespace Tests\Unit;

use App\Models\PaymentFeeRate;
use App\Support\PaymentFee;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** REQ-013: the fee of one payment lives in PaymentFee; the rate screen mirrors it in Utils/paymentFee.js. */
class PaymentFeeTest extends TestCase
{
    /**
     * The same vectors are in resources/js/Utils/paymentFee.test.js.
     *
     * @return array<string, array{int, string, int, int}>
     */
    public static function vectors(): array
    {
        return [
            '0,7 % of Rp 100.000' => [100000, '0.70', 0, 700],
            'half rounds up' => [50, '1.00', 0, 1],
            'below half rounds down' => [49, '1.00', 0, 0],
            '0,7 % of 150 is 1,05' => [150, '0.70', 0, 1],
            '0,29 % is not lost to the float' => [10000, '0.29', 0, 29],
            'percent plus fixed' => [10000, '2.90', 2000, 2290],
            'fixed only' => [75000, '0.00', 4000, 4000],
            'one hundred percent' => [12345, '100.00', 0, 12345],
        ];
    }

    #[DataProvider('vectors')]
    public function test_fee_of_one_payment(int $amount, string $percent, int $fixed, int $fee): void
    {
        $this->assertSame($fee, PaymentFee::of($amount, $percent, $fixed));
    }

    public function test_per_payment_rounding(): void
    {
        $this->assertSame(0, 3 * PaymentFee::of(50, '0.70', 0));
        $this->assertSame(1, PaymentFee::of(150, '0.70', 0));
    }

    public function test_the_newest_rate_on_a_day_wins_and_a_tie_goes_to_the_last_saved(): void
    {
        $rate = fn (int $id, string $from) => (new PaymentFeeRate(['effective_from' => $from]))->forceFill(['id' => $id]);
        $rates = collect([$rate(1, '2026-12-01'), $rate(2, '2026-12-10'), $rate(3, '2026-12-01')]);

        $this->assertNull(PaymentFeeRate::effectiveOn($rates, '2026-11-30'));
        $this->assertSame(3, PaymentFeeRate::effectiveOn($rates, '2026-12-09')?->id);
        $this->assertSame(2, PaymentFeeRate::effectiveOn($rates, '2026-12-10')?->id);
    }
}
