<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\Outlet;
use App\Models\User;
use App\Services\FixedCostService;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Fixed costs group (e2e folder 99): an own outlet and user per run, so no other spec changes the figures. */
class FixedCosts
{
    /**
     * @return array<string, \Closure(array<string, string>): mixed>
     */
    public static function registry(): array
    {
        return [
            // One fixed cost from last month on, 100.000 for each of that month's days (WIB).
            'fixed-costs.seed' => function (): array {
                $tag = Str::lower(Str::random(8));
                $outlet = Outlet::create(['code' => 'ZFC-'.Str::upper($tag), 'name' => "Outlet FC {$tag}", 'is_active' => true]);
                $user = User::create([
                    'name' => "FC {$tag}", 'email' => "fc-{$tag}@e2e.test", 'password' => Hash::make(E2eSeeder::PASSWORD),
                    // Every tour done, otherwise a driver.js overlay intercepts clicks.
                    'completed_tours' => TourController::TOURS,
                ]);
                $user->markEmailAsVerified();
                $user->givePermissionTo(['profits-access', 'fixed-costs-manage']);
                $user->outlets()->attach($outlet->id, ['is_default' => true]);

                $month = Carbon::now('Asia/Jakarta')->startOfMonth()->subMonth();
                $before = $month->copy()->subMonth();
                $amount = 100_000 * $month->daysInMonth;
                app(FixedCostService::class)->create([
                    'outlet_id' => $outlet->id, 'name' => 'Sewa', 'monthly_amount' => $amount,
                    'start_month' => $month->format('Y-m'),
                ], $user);

                return [
                    'email' => $user->email,
                    'outlet_id' => $outlet->id,
                    'outlet' => $outlet->name,
                    'current_month' => $month->copy()->addMonth()->format('Y-m'),
                    'amount' => $amount,
                    'month_start' => $month->toDateString(),
                    'tenth' => $month->format('Y-m-10'),
                    'month_end' => $month->copy()->endOfMonth()->toDateString(),
                    'before_start' => $before->toDateString(),
                    'before_end' => $before->copy()->endOfMonth()->toDateString(),
                ];
            },
        ];
    }
}
