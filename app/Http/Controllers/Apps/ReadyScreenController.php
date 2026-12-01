<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreReadyScreenRequest;
use App\Models\Outlet;
use App\Models\ReadyScreen;
use App\Services\QueueNumberSettingsService;
use App\Services\ReadyScreenService;
use App\Services\ReadyScreenUptimeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Managing an outlet's order-ready screens (REQ-012 AC-03). */
class ReadyScreenController extends Controller
{
    public function __construct(private readonly ReadyScreenService $screens) {}

    public function index(Request $request, Outlet $outlet, QueueNumberSettingsService $queueSettings, ReadyScreenUptimeService $uptime): Response
    {
        $this->ensureAccess($request, $outlet);

        return Inertia::render('Dashboard/Settings/Outlets/ReadyScreens', [
            'outlet' => $outlet->only(['id', 'name']),
            'screens' => $outlet->screens()->orderBy('id')->get()->map(fn (ReadyScreen $screen) => [
                'id' => $screen->id,
                'name' => $screen->name,
                'language' => $screen->language,
                'status' => $screen->revoked_at === null ? 'active' : 'revoked',
                'last_seen_at' => $screen->last_seen_at?->toIso8601String(),
            ]),
            'feature_enabled' => $queueSettings->get($outlet)['queue_enabled'],
            'uptime' => $uptime->forOutlet($outlet),
        ]);
    }

    public function store(StoreReadyScreenRequest $request, Outlet $outlet): RedirectResponse
    {
        $this->ensureAccess($request, $outlet);

        $data = $request->validated();
        [, $token] = $this->screens->create($outlet, $data['name'], $data['language'], $request->user());

        return $this->showOnce($token, __('messages.ready_screen.created'));
    }

    public function regenerate(Request $request, Outlet $outlet, ReadyScreen $screen): RedirectResponse
    {
        $this->ensureAccess($request, $outlet);

        return $this->showOnce($this->screens->regenerate($screen, $request->user()), __('messages.ready_screen.regenerated'));
    }

    public function destroy(Request $request, Outlet $outlet, ReadyScreen $screen): RedirectResponse
    {
        $this->ensureAccess($request, $outlet);

        $this->screens->revoke($screen, $request->user());

        return back()->with('success', __('messages.ready_screen.revoked'));
    }

    /** The link is flashed for one page load: this is the only time it can be read. */
    private function showOnce(string $token, string $message): RedirectResponse
    {
        // The public page behind this path arrives with PR B of #667.
        return back()->with('success', $message)->with('readyScreenLink', route('ready-screen.show', $token));
    }

    // The same outlet scope as OutletController::ensureAccess.
    private function ensureAccess(Request $request, Outlet $outlet): void
    {
        $user = $request->user();

        abort_unless($user->isSuperAdmin() || $user->outlets()->whereKey($outlet->id)->exists(), 404);
    }
}
