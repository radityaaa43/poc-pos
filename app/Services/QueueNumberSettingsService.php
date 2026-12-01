<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The only reader and writer of an outlet's queue number settings (Layar Pesanan Siap, REQ-012).
 */
class QueueNumberSettingsService
{
    // No row means the default: off, so an outlet that never saved behaves as before (AC-31).
    public const DEFAULTS = [
        'queue_enabled' => false,
        'queue_prefix' => '',
        'queue_digits' => 3,
        'queue_reset_time' => '00:00',
        'queue_ready_minutes' => 15,
        'queue_chime' => true,
    ];

    public function __construct(private readonly AuditLogService $auditLogService) {}

    /**
     * @return array{queue_enabled: bool, queue_prefix: string, queue_digits: int, queue_reset_time: string, queue_ready_minutes: int, queue_chime: bool}
     */
    public function get(?Outlet $outlet): array
    {
        // Outlet rows only: deleting an outlet turns its rows into global ones, which must not reach other outlets.
        $stored = $outlet
            ? Setting::where('outlet_id', $outlet->id)->whereIn('key', array_keys(self::DEFAULTS))->pluck('value', 'key')->all()
            : [];

        return $this->parse($stored + self::DEFAULTS);
    }

    /**
     * An absent or null field is unchanged, except the prefix: null is the only way to say "no prefix" (an empty input
     * arrives as null). Only changed keys are written, with one audit row for all of them.
     */
    public function update(Outlet $outlet, array $data): void
    {
        $submitted = Arr::only($data, array_keys(self::DEFAULTS));

        if (array_key_exists('queue_prefix', $submitted)) {
            $submitted['queue_prefix'] ??= '';
        }

        $submitted = array_filter($submitted, fn ($value) => $value !== null);

        DB::transaction(function () use ($outlet, $submitted): void {
            $old = $this->get($outlet);
            $changed = array_filter(
                $this->parse($submitted + $old),
                fn ($value, string $key) => $value !== $old[$key],
                ARRAY_FILTER_USE_BOTH,
            );

            if ($changed === []) {
                return;
            }

            foreach ($changed as $key => $value) {
                Setting::setForOutlet($key, is_bool($value) ? (string) (int) $value : (string) $value, $outlet);
            }

            $this->auditLogService->log(
                event: 'outlet.queue_settings_updated',
                module: 'outlets',
                auditable: $outlet,
                description: 'Outlet queue number settings changed',
                before: array_intersect_key($old, $changed),
                after: $changed,
            );
        });
    }

    /** The printed text of a number: the prefix, then the number padded to the outlet's digits ("A012"). */
    public function format(int $number, array $settings): string
    {
        return $settings['queue_prefix'].str_pad((string) $number, $settings['queue_digits'], '0', STR_PAD_LEFT);
    }

    /** The business day a moment belongs to: a new day starts at the reset time, in the app's time zone. */
    public function businessDay(array $settings, ?CarbonInterface $now = null): string
    {
        [$hours, $minutes] = array_map(intval(...), explode(':', $settings['queue_reset_time']));

        return ($now ?? now())->toImmutable()
            ->setTimezone(config('app.timezone'))
            ->subMinutes($hours * 60 + $minutes)
            ->toDateString();
    }

    private function parse(array $values): array
    {
        return [
            'queue_enabled' => filter_var($values['queue_enabled'], FILTER_VALIDATE_BOOL),
            'queue_prefix' => strtoupper((string) $values['queue_prefix']),
            'queue_digits' => (int) $values['queue_digits'],
            'queue_reset_time' => (string) $values['queue_reset_time'],
            'queue_ready_minutes' => (int) $values['queue_ready_minutes'],
            'queue_chime' => filter_var($values['queue_chime'], FILTER_VALIDATE_BOOL),
        ];
    }
}
