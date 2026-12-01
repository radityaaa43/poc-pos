<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\Setting;
use App\Services\QueueNumberSettingsService;
use Database\Seeders\E2eSeeder;

/**
 * Arrange scenarios for the queue number (`queue.*`, REQ-012), on --arg=code=<outlet code> (default the E2E outlet).
 */
class QueueNumber
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        $outlet = fn (array $options): Outlet => Outlet::where('code', $options['code'] ?? E2eSeeder::OUTLET_CODE)->firstOrFail();
        $keys = array_keys(QueueNumberSettingsService::DEFAULTS);

        return [
            // Back to "never saved": no rows. The suite shares one database, and other steps expect the queue off.
            'queue.reset' => function (array $options) use ($outlet, $keys): array {
                return ['deleted' => Setting::where('outlet_id', $outlet($options)->id)->whereIn('key', $keys)->delete()];
            },

            'queue.settings-state' => function (array $options) use ($outlet, $keys): array {
                $target = $outlet($options);
                $audits = AuditLog::where('event', 'outlet.queue_settings_updated')->where('auditable_id', $target->id);

                return [
                    'outlet_id' => $target->id,
                    'values' => app(QueueNumberSettingsService::class)->get($target),
                    'rows' => Setting::where('outlet_id', $target->id)->whereIn('key', $keys)->count(),
                    'audits' => $audits->count(),
                ];
            },
        ];
    }
}
