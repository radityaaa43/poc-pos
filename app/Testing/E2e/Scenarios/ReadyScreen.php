<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\AuditLog;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\ReadyScreen as Screen;
use App\Models\ReadyScreenMinute;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\QueueNumberSettingsService;
use App\Services\ReadyScreenService;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Arrange scenarios for the order-ready screens (`screen.*`, REQ-012), on --arg=code=<outlet code> (default the E2E outlet).
 */
class ReadyScreen
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        $outlet = fn (array $options): Outlet => Outlet::where('code', $options['code'] ?? E2eSeeder::OUTLET_CODE)->firstOrFail();

        return [
            // No screens on the outlet: the suite shares one database.
            'screen.reset' => function (array $options) use ($outlet): array {
                return ['deleted' => Screen::where('outlet_id', $outlet($options)->id)->delete()];
            },

            // --arg=enabled=1|0: the outlet's order-ready display.
            'screen.setting' => function (array $options) use ($outlet): array {
                $target = $outlet($options);
                app(QueueNumberSettingsService::class)->update($target, ['queue_enabled' => ($options['enabled'] ?? '1') === '1']);

                return ['outlet_id' => $target->id];
            },

            // A selling outlet of a step's own: --arg=code (never the E2E outlet), --arg=is_active, --arg=is_sales_enabled.
            'screen.outlet' => function (array $options): array {
                $target = Outlet::updateOrCreate(['code' => $options['code']], [
                    'name' => 'Outlet '.$options['code'],
                    'is_active' => ($options['is_active'] ?? '1') === '1',
                    'is_sales_enabled' => ($options['is_sales_enabled'] ?? '1') === '1',
                ]);

                return ['outlet_id' => $target->id];
            },

            // A shift at the outlet from --arg=from_ago to --arg=to_ago minutes ago (no to_ago: still open), by a
            // cashier and on a warehouse of its own, so no other step sees it. Undone by screen.minutes-reset.
            'screen.shift' => function (array $options) use ($outlet): array {
                $target = $outlet($options);
                $warehouse = Warehouse::firstOrCreate(
                    ['code' => 'UPT-'.$target->code],
                    ['outlet_id' => $target->id, 'name' => 'Gudang '.$target->code, 'is_active' => false],
                );
                $cashier = User::create([
                    'name' => 'Kasir Layar', 'email' => 'uptime-shift-'.Str::lower(Str::random(8)).'@e2e.test',
                    'password' => Hash::make(E2eSeeder::PASSWORD),
                ]);
                $shift = app(CashierShiftService::class)->openShift($cashier, $cashier, 0, null, $warehouse->id);
                $closed = isset($options['to_ago']) ? now()->startOfMinute()->subMinutes((int) $options['to_ago']) : null;
                $shift->update([
                    'opened_at' => now()->startOfMinute()->subMinutes((int) $options['from_ago']),
                    'closed_at' => $closed,
                    'status' => $closed ? CashierShift::STATUS_CLOSED : CashierShift::STATUS_OPEN,
                ]);

                return ['shift_id' => $shift->id];
            },

            // The outlet's connected-screen minutes from --arg=from_ago down to --arg=to_ago minutes ago, inclusive.
            'screen.minutes' => function (array $options) use ($outlet): array {
                $id = $outlet($options)->id;
                $rows = array_map(
                    fn (int $ago) => ['outlet_id' => $id, 'minute' => now()->startOfMinute()->subMinutes($ago)],
                    range((int) $options['from_ago'], (int) $options['to_ago']),
                );

                return ['inserted' => ReadyScreenMinute::query()->insertOrIgnore($rows)];
            },

            // Every outlet's minutes (the report starts at the first one recorded anywhere), and screen.shift's
            // cashiers, shifts (they cascade) and warehouses.
            'screen.minutes-reset' => function (): array {
                User::where('email', 'like', 'uptime-shift-%@e2e.test')->delete();
                Warehouse::where('code', 'like', 'UPT-%')->delete();

                return ['deleted' => ReadyScreenMinute::query()->delete()];
            },

            // --arg=count screens named "Layar 1".. on an outlet whose display is on, in --arg=language=id|en;
            // --arg=revoked=1 revokes them; --arg=created_ago=<minutes> backdates them.
            'screen.create' => function (array $options) use ($outlet): array {
                $target = $outlet($options);
                $actor = User::where('email', 'superadmin@e2e.test')->firstOrFail();
                $service = app(ReadyScreenService::class);
                $names = [];
                $tokens = [];

                foreach (range(1, (int) ($options['count'] ?? 1)) as $number) {
                    [$screen, $token] = $service->create($target, "Layar {$number}", $options['language'] ?? 'id', $actor);

                    if (($options['revoked'] ?? '0') === '1') {
                        $service->revoke($screen, $actor);
                    }

                    if (isset($options['created_ago'])) {
                        Screen::whereKey($screen->id)->update(['created_at' => now()->subMinutes((int) $options['created_ago'])]);
                    }

                    $names[] = $screen->name;
                    $tokens[] = $token;
                }

                return ['outlet_id' => $target->id, 'names' => $names, 'tokens' => $tokens];
            },

            // The outlet's screens and their audit events; --arg=token says whether any audit or screen column holds it.
            'screen.state' => function (array $options) use ($outlet): array {
                $screens = Screen::where('outlet_id', $outlet($options)->id)->orderBy('id')->get();
                $audits = AuditLog::where('auditable_type', (new Screen)->getMorphClass())
                    ->whereIn('auditable_id', $screens->modelKeys())->orderBy('id')->get();
                $stored = json_encode([$screens->map->getAttributes(), $audits->map->getAttributes()]);

                return [
                    'screens' => $screens->map(fn (Screen $screen) => [
                        'name' => $screen->name,
                        'status' => $screen->revoked_at === null ? 'active' : 'revoked',
                    ])->all(),
                    'audits' => $audits->pluck('description')->all(),
                    'token_stored' => isset($options['token']) && str_contains($stored, $options['token']),
                ];
            },
        ];
    }
}
