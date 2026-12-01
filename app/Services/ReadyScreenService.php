<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\ReadyScreen;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of order-ready screens (REQ-012 AC-03). A link token is returned once and never stored or audited.
 */
class ReadyScreenService
{
    public const MAX_ACTIVE = 10;

    public function __construct(
        private readonly QueueNumberSettingsService $queueSettings,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @return array{0: ReadyScreen, 1: string} the new screen and its link token
     *
     * @throws ValidationException when the feature is off, the outlet has ten active screens or the name is taken
     */
    public function create(Outlet $outlet, string $name, string $language, User $actor): array
    {
        // Read before the transaction: a settings change racing a new screen is harmless.
        if (! $this->queueSettings->get($outlet)['queue_enabled']) {
            $this->refuse('name', 'disabled');
        }

        return DB::transaction(function () use ($outlet, $name, $language, $actor): array {
            // Serializes two creators, so two admins at nine screens cannot both reach eleven.
            Outlet::whereKey($outlet->id)->lockForUpdate()->firstOrFail();

            $active = ReadyScreen::where('outlet_id', $outlet->id)->whereNull('revoked_at')->pluck('name');

            if ($active->count() >= self::MAX_ACTIVE) {
                $this->refuse('name', 'limit');
            }

            if ($active->contains(fn (string $other) => mb_strtolower($other) === mb_strtolower($name))) {
                $this->refuse('name', 'name_taken');
            }

            $token = $this->newToken();
            $screen = $outlet->screens()->create([
                'name' => $name,
                'language' => $language,
                'token_hash' => hash('sha256', $token),
                'created_by' => $actor->id,
            ]);

            $this->audit('ready_screen.created', 'Order-ready screen created', $screen, $actor);

            return [$screen, $token];
        });
    }

    /**
     * A new link for the same screen; the old one stops working.
     *
     * @throws ValidationException when the screen is revoked
     */
    public function regenerate(ReadyScreen $screen, User $actor): string
    {
        return DB::transaction(function () use ($screen, $actor): string {
            $locked = ReadyScreen::whereKey($screen->id)->lockForUpdate()->firstOrFail();

            if ($locked->revoked_at !== null) {
                $this->refuse('screen', 'already_revoked');
            }

            $token = $this->newToken();
            $locked->update(['token_hash' => hash('sha256', $token)]);
            $this->audit('ready_screen.regenerated', 'Order-ready screen link regenerated', $locked, $actor);

            return $token;
        });
    }

    /** Final. A second revoke changes nothing and writes no second audit row. */
    public function revoke(ReadyScreen $screen, User $actor): void
    {
        DB::transaction(function () use ($screen, $actor): void {
            $locked = ReadyScreen::whereKey($screen->id)->lockForUpdate()->firstOrFail();

            if ($locked->revoked_at !== null) {
                return;
            }

            $locked->update(['revoked_at' => now()]);
            $this->audit('ready_screen.revoked', 'Order-ready screen revoked', $locked, $actor);
        });
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __("messages.ready_screen.{$message}")]);
    }

    private function audit(string $event, string $description, ReadyScreen $screen, User $actor): void
    {
        $this->auditLogService->log(
            event: $event,
            module: 'outlets',
            auditable: $screen,
            description: $description,
            meta: [
                'outlet_id' => $screen->outlet_id,
                'outlet' => $screen->outlet?->name,
                'screen_id' => $screen->id,
                'screen' => $screen->name,
                'language' => $screen->language,
            ],
            actor: $actor,
        );
    }
}
