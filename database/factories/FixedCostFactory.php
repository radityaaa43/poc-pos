<?php

namespace Database\Factories;

use App\Models\FixedCost;
use App\Models\Outlet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FixedCost>
 */
class FixedCostFactory extends Factory
{
    public function definition(): array
    {
        return [
            'outlet_id' => fn () => Outlet::create(['code' => 'FC-'.fake()->unique()->numberBetween(1000, 999999), 'name' => 'Outlet', 'is_active' => true])->id,
            'name' => 'Sewa',
            'monthly_amount' => 3_100_000,
            'start_month' => '2027-01-01',
            'end_month' => null,
            'status' => FixedCost::STATUS_ACTIVE,
        ];
    }
}
