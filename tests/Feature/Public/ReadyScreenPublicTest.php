<?php

namespace Tests\Feature\Public;

use App\Http\Middleware\SecureHeaders;
use App\Models\Outlet;
use App\Models\ReadyScreen;
use App\Services\QueueNumberSettingsService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// REQ-012 AC-03, AC-26, AC-27, AC-30 (#667): the page and the poll behind a screen link.
class ReadyScreenPublicTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_active_link_shows_its_outlet_and_the_poll_has_these_keys_only(): void
    {
        $this->travelTo('2026-12-01 03:04:00');
        [, $token] = $this->screen($this->outlet(), 'en');

        $this->get(route('ready-screen.show', $token))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Public/ReadyScreen')
            ->where('state', 'active')
            ->where('language', 'en')
            ->where('outlet', 'Outlet MAL')
            ->where('screenName', 'TV depan')
            ->where('stateUrl', "/layar/{$token}/state"));

        $this->poll($token)->assertOk()->assertExactJson([
            'state' => 'active', 'outlet' => 'Outlet MAL', 'clock' => '03:04', 'preparing' => [], 'ready' => [], 'preparing_more' => 0, 'ready_more' => 0, 'chime' => true,
        ]);
    }

    /** @return array<string, array{Closure(ReadyScreen, string): string}> */
    public static function deadLinks(): array
    {
        return [
            'not a token' => [static fn (ReadyScreen $screen, string $token): string => 'not-a-link'],
            'too short' => [static fn (ReadyScreen $screen, string $token): string => substr($token, 1)],
            'one character wrong' => [static fn (ReadyScreen $screen, string $token): string => ($token[0] === '0' ? '1' : '0').substr($token, 1)],
            'revoked' => [static function (ReadyScreen $screen, string $token): string {
                $screen->update(['revoked_at' => now()]);

                return $token;
            }],
            'replaced by a new link' => [static function (ReadyScreen $screen, string $token): string {
                $screen->update(['token_hash' => hash('sha256', 'new')]);

                return $token;
            }],
            'outlet deleted' => [static function (ReadyScreen $screen, string $token): string {
                $screen->outlet?->delete();

                return $token;
            }],
        ];
    }

    /** @param Closure(ReadyScreen, string): string $kill */
    #[DataProvider('deadLinks')]
    public function test_a_dead_link_gets_404_and_nothing_else(Closure $kill): void
    {
        [$screen, $token] = $this->screen($this->outlet());
        $bad = $kill($screen, $token);

        $this->poll($bad)->assertNotFound()->assertExactJson(['state' => 'inactive']);
        $this->get(route('ready-screen.show', $bad))->assertNotFound()->assertDontSee('Outlet MAL')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/ReadyScreen')
                ->where('state', 'inactive')
                ->where('language', null)
                ->where('outlet', null)
                ->where('screenName', null));
    }

    public function test_repeated_failures_are_throttled_per_link(): void
    {
        $bad = str_repeat('a', 64);

        foreach (range(1, 10) as $attempt) {
            $this->poll($bad)->assertNotFound();
        }

        $this->poll($bad)->assertStatus(429)->assertHeader('Retry-After')->assertJsonMissingPath('state');
        $this->get(route('ready-screen.show', $bad))->assertStatus(429)->assertHeader('Retry-After');
        $this->poll(str_repeat('b', 64))->assertNotFound();

        $this->travel(61)->seconds();
        $this->poll($bad)->assertNotFound();
    }

    public function test_one_address_is_throttled_across_links(): void
    {
        foreach (range(1, 60) as $attempt) {
            $this->poll(hash('sha256', "guess {$attempt}"))->assertNotFound();
        }

        $this->poll(hash('sha256', 'guess 61'))->assertStatus(429);
    }

    public function test_a_valid_link_is_never_counted_or_throttled(): void
    {
        [, $token] = $this->screen($this->outlet());

        foreach (range(1, 61) as $attempt) {
            $this->poll($token)->assertOk();
        }

        $this->assertEquals(0, RateLimiter::attempts('ready-screen-fail:'.sha1($token)));
        $this->assertEquals(0, RateLimiter::attempts('ready-screen-fail-ip:127.0.0.1'));
    }

    public function test_responses_are_not_cacheable_and_not_indexable(): void
    {
        [, $token] = $this->screen($this->outlet());
        $bad = str_repeat('a', 64);

        $responses = [
            $this->get(route('ready-screen.show', $token))->assertOk(),
            $this->poll($token)->assertOk(),
            $this->get(route('ready-screen.show', $bad))->assertNotFound(),
        ];
        foreach (range(2, 10) as $attempt) {
            $responses[] = $this->poll($bad)->assertNotFound();
        }
        $responses[] = $this->poll($bad)->assertStatus(429);

        foreach ($responses as $response) {
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $response->assertHeader('Pragma', 'no-cache')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
    }

    /** @return array<string, array{array<string, bool>, bool}> */
    public static function switchedOff(): array
    {
        return [
            'the display off' => [[], false],
            'the outlet inactive' => [['is_active' => false], true],
            'the outlet not selling' => [['is_sales_enabled' => false], true],
        ];
    }

    /** @param array<string, bool> $flags */
    #[DataProvider('switchedOff')]
    public function test_a_switched_off_screen_says_so_and_comes_back(array $flags, bool $displayOn): void
    {
        $this->travelTo('2026-12-01 03:04:00');
        $outlet = $this->outlet();
        [, $token] = $this->screen($outlet);
        $outlet->update($flags);
        app(QueueNumberSettingsService::class)->update($outlet, ['queue_enabled' => $displayOn]);

        $this->poll($token)->assertOk()->assertExactJson([
            'state' => 'disabled', 'outlet' => 'Outlet MAL', 'clock' => '03:04', 'preparing' => [], 'ready' => [], 'preparing_more' => 0, 'ready_more' => 0, 'chime' => true,
        ]);
        $this->get(route('ready-screen.show', $token))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('state', 'disabled'));

        $outlet->update(['is_active' => true, 'is_sales_enabled' => true]);
        app(QueueNumberSettingsService::class)->update($outlet, ['queue_enabled' => true]);

        $this->poll($token)->assertJsonPath('state', 'active');
    }

    public function test_each_link_reads_its_own_outlet_only(): void
    {
        [, $first] = $this->screen($this->outlet());
        [, $second] = $this->screen($this->outlet('TKB'));

        $this->poll($first)->assertJsonPath('outlet', 'Outlet MAL')->assertDontSee('Outlet TKB');
        $this->poll($second)->assertJsonPath('outlet', 'Outlet TKB')->assertDontSee('Outlet MAL');
    }

    public function test_a_screen_link_opens_nothing_else(): void
    {
        [, $token] = $this->screen($this->outlet());
        $this->withToken($token)->withUnencryptedCookie('token', $token);

        foreach (['/dashboard', '/dashboard/kitchen'] as $path) {
            $this->get("{$path}?token={$token}")->assertRedirect(route('login'));
        }

        $this->getJson("/api/v1/settings/outlets?token={$token}")->assertUnauthorized();
        $this->get("/dine-order/{$token}")->assertNotFound();
    }

    public function test_the_poll_sets_no_cookie_and_writes_no_session(): void
    {
        config(['session.driver' => 'database']);
        [, $token] = $this->screen($this->outlet());

        $response = $this->poll($token)->assertOk();

        $this->assertSame([], $response->headers->getCookies());
        $this->assertDatabaseCount('sessions', 0);
        $this->assertSame(
            ['ready-screen.headers', SecureHeaders::class],
            Route::getRoutes()->getByName('ready-screen.state')?->gatherMiddleware(),
        );

        // The same driver does write for the page, so the count above can fail.
        $this->get(route('ready-screen.show', $token))->assertOk();
        $this->assertDatabaseCount('sessions', 1);
    }

    public function test_last_seen_is_written_at_most_once_a_minute_in_six_queries_at_most(): void
    {
        [$screen, $token] = $this->screen($this->outlet());
        $seen = fn (): ?string => $screen->refresh()->last_seen_at?->toDateTimeString();

        $this->travelTo('2026-12-01 03:00:00');
        DB::enableQueryLog();
        $this->poll($token);
        // The first poll of a minute also records the outlet's minute.
        $this->assertLessThanOrEqual(6, count(DB::getQueryLog()));
        DB::disableQueryLog();
        $this->assertSame('2026-12-01 03:00:00', $seen());

        $this->travelTo('2026-12-01 03:00:59');
        $this->poll($token);
        $this->assertSame('2026-12-01 03:00:00', $seen());

        $this->travelTo('2026-12-01 03:01:01');
        $this->poll($token);
        $this->assertSame('2026-12-01 03:01:01', $seen());
    }

    private function outlet(string $code = 'MAL'): Outlet
    {
        $outlet = Outlet::create(['code' => $code, 'name' => 'Outlet '.$code, 'is_active' => true, 'is_sales_enabled' => true]);
        app(QueueNumberSettingsService::class)->update($outlet, ['queue_enabled' => true]);

        return $outlet;
    }

    /** @return array{ReadyScreen, string} the screen and its link token */
    private function screen(Outlet $outlet, string $language = 'id'): array
    {
        $token = hash('sha256', $outlet->code);

        return [$outlet->screens()->create(['name' => 'TV depan', 'language' => $language, 'token_hash' => hash('sha256', $token)]), $token];
    }

    private function poll(string $token): TestResponse
    {
        return $this->getJson(route('ready-screen.state', $token));
    }
}
