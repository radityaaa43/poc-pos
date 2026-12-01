<?php

namespace App\Http\Controllers;

use App\Services\QueueNumberSettingsService;
use App\Services\ReadyBoardService;
use App\Services\ReadyScreenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page and the poll behind a screen link (REQ-012 AC-26, AC-27, AC-30). No login: the token is the credential and
 * reads its own outlet only.
 */
class ReadyScreenPublicController extends Controller
{
    /** Failed lookups allowed a minute, per link and per address. */
    private const TOKEN_LIMIT = 10;

    private const IP_LIMIT = 60;

    public function __construct(
        private readonly ReadyScreenService $screens,
        private readonly ReadyBoardService $board,
        private readonly QueueNumberSettingsService $queueSettings,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $screen = $this->screens->resolve($token);
        $wait = $screen ? null : $this->countFailure($request, $token);
        $settings = $screen ? $this->queueSettings->get($screen->outlet) : null;

        $response = Inertia::render('Public/ReadyScreen', [
            'state' => $screen ? $this->screens->stateOf($screen, $settings) : 'inactive',
            'chime' => $settings['queue_chime'] ?? false,
            'language' => $screen?->language,
            'outlet' => $screen?->outlet?->name,
            'screenName' => $screen?->name,
            // A path, so the poll stays on the page's own scheme and host behind a proxy.
            'stateUrl' => route('ready-screen.state', $token, false),
        ])->toResponse($request);

        if ($wait !== null) {
            $response->headers->set('Retry-After', (string) $wait);
        }

        return $response->setStatusCode($screen ? 200 : ($wait === null ? 404 : 429));
    }

    public function state(Request $request, string $token): JsonResponse
    {
        $screen = $this->screens->resolve($token);

        if (! $screen) {
            $wait = $this->countFailure($request, $token);

            return $wait === null
                ? response()->json(['state' => 'inactive'], 404)
                : response()->json(['message' => __('messages.ready_screen.too_many')], 429, ['Retry-After' => $wait]);
        }

        $this->screens->touch($screen);

        $settings = $this->queueSettings->get($screen->outlet);
        $state = $this->screens->stateOf($screen, $settings);

        // These keys and no others: queue numbers only, never a name, an invoice or an amount.
        return response()->json([
            'state' => $state,
            'outlet' => $screen->outlet?->name,
            'clock' => now()->format('H:i'),
        ] + ($state === 'active' ? $this->board->forOutlet($screen->outlet, $settings) : ReadyBoardService::EMPTY)
            + ['chime' => $settings['queue_chime']]);
    }

    /**
     * Counts a failed lookup and returns the seconds to wait once a limit is passed, else null. A valid link never
     * gets here, so a working screen costs no cache write.
     */
    private function countFailure(Request $request, string $token): ?int
    {
        $limits = [
            'ready-screen-fail:'.sha1($token) => self::TOKEN_LIMIT,
            'ready-screen-fail-ip:'.$request->ip() => self::IP_LIMIT,
        ];
        $wait = null;

        foreach ($limits as $key => $limit) {
            if (RateLimiter::hit($key, 60) > $limit) {
                $wait = max($wait ?? 0, RateLimiter::availableIn($key));
            }
        }

        return $wait;
    }
}
