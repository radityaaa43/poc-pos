<?php

namespace Tests\Unit;

use App\Models\Outlet;
use App\Models\Setting;
use App\Support\CashRounding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** REQ-010: the rounding rule lives on the server in CashRounding; the page mirrors it in Utils/cashRounding.js. */
class CashRoundingTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{int, int, int}> */
    public static function adjustments(): array
    {
        return [
            'half up at 100' => [150, 100, 50],
            'rounds down at 100' => [149, 100, -49],
            'half up at 500' => [250, 500, 250],
            'a 249 rounds up to one unit' => [249, 500, 251],
            '47.250 at 500 rounds up 250' => [47250, 500, 250],
            '47.240 at 500 rounds down 240' => [47240, 500, -240],
            'unit 0 is off' => [47250, 0, 0],
            'unknown unit is off' => [47250, 250, 0],
            'negative unit is off' => [47250, -100, 0],
            'zero amount' => [0, 500, 0],
            'negative amount' => [-150, 100, 0],
        ];
    }

    #[DataProvider('adjustments')]
    public function test_adjustment_table(int $amount, int $unit, int $expected): void
    {
        $this->assertSame($expected, CashRounding::adjustment($amount, $unit));
    }

    public function test_positive_amount_never_rounds_to_zero(): void
    {
        // The due is at least one unit: a Rp 49 sale at unit 100 asks 100, never 0.
        $this->assertSame(51, CashRounding::adjustment(49, 100));
        $this->assertSame(499, CashRounding::adjustment(1, 500));
    }

    public function test_unit_for_reads_the_outlet_setting(): void
    {
        $outlet = Outlet::create(['code' => 'RND', 'name' => 'Rounding', 'is_sales_enabled' => true]);
        Setting::setForOutlet('cash_rounding_unit', '500', $outlet);

        $this->assertSame(500, CashRounding::unitFor($outlet));
    }

    public function test_unit_zero_or_invalid_is_off(): void
    {
        $outlet = Outlet::create(['code' => 'RND', 'name' => 'Rounding', 'is_sales_enabled' => true]);

        $this->assertSame(0, CashRounding::unitFor($outlet), 'no stored value means off');
        $this->assertSame(0, CashRounding::unitFor(null), 'no outlet means off');

        Setting::setForOutlet('cash_rounding_unit', '250', $outlet);
        $this->assertSame(0, CashRounding::unitFor($outlet), 'anything but 100 or 500 is off');
    }
}
