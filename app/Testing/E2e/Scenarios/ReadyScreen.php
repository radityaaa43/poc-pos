<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\ReadyScreen as Screen;
use App\Models\User;
use App\Services\QueueNumberSettingsService;
use App\Services\ReadyScreenService;
use Database\Seeders\E2eSeeder;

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

            // --arg=count screens named "Layar 1".. on an outlet whose display is on, in --arg=language=id|en;
            // --arg=revoked=1 revokes them.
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
