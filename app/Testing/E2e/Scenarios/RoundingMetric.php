<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\AuditLog;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Testing\E2e\Scenarios;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** The cash-rounding success metric (#691). All names are `roundingmetric.*`; every call builds fresh outlets. */
class RoundingMetric
{
    /** @return array<string, \Closure(array<string, string>): array<string, mixed>> */
    public static function registry(): array
    {
        return [
            // A manager of a fresh outlet; returns email and started_on. --arg=state=on (default): rounding 500 now,
            // switched on 10 days ago (a later 100 → 500 save is no start), with counted and uncounted shifts on both
            // sides. off: switched on, then off again. unknown: rounding 100 without any audit.
            'roundingmetric.on' => function (array $options): array {
                $state = $options['state'] ?? 'on';
                $outlet = self::outlet();
                $today = now(config('app.timezone'))->startOfDay();
                $start = $today->copy()->subDays(10);

                Setting::setForOutlet('cash_rounding_unit', ['on' => '500', 'off' => '0', 'unknown' => '100'][$state], $outlet);
                if ($state !== 'unknown') {
                    self::audit($outlet, 0, 100, $start->copy()->addHours(9));
                    self::audit($outlet, 100, $state === 'off' ? 0 : 500, $start->copy()->addDays(5));
                }

                if ($state === 'on') {
                    $warehouse = Warehouse::where('outlet_id', $outlet->id)->firstOrFail();
                    // [days ago, difference (null: no counted cash), status]
                    foreach ([
                        [15, -1000, CashierShift::STATUS_CLOSED],
                        [12, 3000, CashierShift::STATUS_CLOSED],
                        [11, null, CashierShift::STATUS_FORCE_CLOSED],
                        [45, 9000, CashierShift::STATUS_CLOSED],
                        [3, 0, CashierShift::STATUS_CLOSED],
                        [1, -500, CashierShift::STATUS_FORCE_CLOSED],
                    ] as [$daysAgo, $difference, $status]) {
                        self::shift($warehouse, $today->copy()->subDays($daysAgo)->addMinute(), $difference, $status);
                    }
                }

                $manager = Scenarios::registry()['platform.user']([]);
                User::findOrFail($manager['id'])->outlets()->sync([$outlet->id => ['is_default' => true]]);

                return ['email' => $manager['email'], 'started_on' => $start->format('Y-m-d')];
            },

            // A user who may see shifts and edit outlets, attached to three fresh outlets: one with a service charge,
            // one with PPN and none, and an inactive one with PB1. Returns email (password 'password').
            'roundingmetric.rules' => function (): array {
                $charged = self::outlet();
                Setting::setForOutlet('service_charge_rate', '5', $charged);
                $plain = self::outlet();
                Setting::setForOutlet('tax_kind', 'ppn', $plain);
                $inactive = self::outlet(active: false);
                Setting::setForOutlet('tax_kind', 'pb1', $inactive);

                $user = User::create([
                    'name' => 'Pemilik '.Str::upper(Str::random(5)),
                    'email' => 'rounding-'.Str::lower(Str::random(8)).'@e2e.test',
                    'password' => Hash::make(E2eSeeder::PASSWORD),
                    'completed_tours' => TourController::TOURS,
                ]);
                $user->markEmailAsVerified();
                $user->syncPermissions(['dashboard-access', 'cashier-shifts-access', 'outlets-update']);
                $user->outlets()->sync([
                    $charged->id => ['is_default' => true],
                    $plain->id => ['is_default' => false],
                    $inactive->id => ['is_default' => false],
                ]);

                return ['email' => $user->email];
            },
        ];
    }

    /** An outlet with one warehouse. Its codes sort after the shared E2E ones, which other steps pick first. */
    private static function outlet(bool $active = true): Outlet
    {
        $suffix = Str::upper(Str::random(5));
        $outlet = Outlet::create(['code' => "RND{$suffix}", 'name' => "Outlet Bulat {$suffix}", 'is_active' => $active, 'is_sales_enabled' => true]);
        Warehouse::create([
            'code' => "WH-RND{$suffix}", 'name' => "Gudang Bulat {$suffix}", 'type' => 'branch',
            'is_active' => true, 'sort_order' => 1, 'outlet_id' => $outlet->id,
        ]);

        return $outlet;
    }

    private static function audit(Outlet $outlet, int $from, int $to, Carbon $at): void
    {
        AuditLog::create([
            'event' => 'outlet.bill_settings_updated', 'module' => 'outlets',
            'auditable_type' => $outlet->getMorphClass(), 'auditable_id' => $outlet->id,
            'description' => 'Outlet bill settings changed',
            'before' => ['cash_rounding_unit' => $from], 'after' => ['cash_rounding_unit' => $to],
            'created_at' => $at,
        ]);
    }

    private static function shift(Warehouse $warehouse, Carbon $closedAt, ?int $difference, string $status): void
    {
        $cashier = User::where('email', 'cashier@e2e.test')->firstOrFail();

        CashierShift::create([
            'user_id' => $cashier->id, 'opened_by' => $cashier->id, 'closed_by' => $cashier->id,
            'warehouse_id' => $warehouse->id, 'status' => $status, 'opening_cash' => 100000,
            'opened_at' => $closedAt->copy()->subMinute(), 'closed_at' => $closedAt,
            'expected_cash' => 100000,
            'actual_cash' => $difference === null ? null : 100000 + $difference,
            'cash_difference' => $difference,
        ]);
    }
}
