<?php

namespace Tests\Feature\Settings;

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\ReadyScreen;
use App\Models\User;
use App\Services\QueueNumberSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// REQ-012 AC-03, management half (#678): an outlet's order-ready screens and their one-time links.
class ReadyScreenManageTest extends TestCase
{
    use RefreshDatabase;

    public function test_adding_a_screen_flashes_its_link_once(): void
    {
        $outlet = $this->outlet();
        $editor = $this->userWith(['outlets-update'], $outlet);

        $response = $this->add($editor, $outlet, 'TV depan')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', __('messages.ready_screen.created'))
            ->assertSessionHas('readyScreenLink');

        $token = $this->tokenIn($response);
        $screen = ReadyScreen::sole();
        $this->assertSame([$outlet->id, 'TV depan', 'id', $editor->id], [$screen->outlet_id, $screen->name, $screen->language, $screen->created_by]);

        // The next page load shows it, the one after does not.
        $this->get($this->index($outlet))->assertInertia(fn (Assert $page) => $page->where('flash.readyScreenLink', url("layar/{$token}")));
        $this->get($this->index($outlet))->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/Settings/Outlets/ReadyScreens')
            ->where('flash.readyScreenLink', null)
            ->where('feature_enabled', true)
            ->where('screens.0.name', 'TV depan')
            ->where('screens.0.status', 'active')
            ->where('screens.0.last_seen_at', null)
            ->missing('screens.0.token_hash'));
    }

    public function test_only_the_hash_is_stored(): void
    {
        $outlet = $this->outlet();

        $token = $this->tokenIn($this->add($this->userWith(['outlets-update'], $outlet), $outlet, 'TV depan'));

        $row = (array) ReadyScreen::query()->toBase()->first();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertSame(hash('sha256', $token), $row['token_hash']);
        $this->assertNotContains($token, $row);
    }

    public function test_the_audit_rows_name_who_and_which_screen_and_hold_no_token(): void
    {
        $outlet = $this->outlet();
        $editor = $this->userWith(['outlets-update'], $outlet);
        $first = $this->tokenIn($this->add($editor, $outlet, 'TV depan'));
        $screen = ReadyScreen::sole();
        $second = $this->tokenIn($this->regenerate($editor, $outlet, $screen));
        $this->revoke($editor, $outlet, $screen);

        $audits = AuditLog::where('auditable_type', $screen->getMorphClass())->orderBy('id')->get();
        $this->assertSame(
            ['ready_screen.created', 'ready_screen.regenerated', 'ready_screen.revoked'],
            $audits->pluck('event')->all(),
        );

        foreach ($audits as $audit) {
            $this->assertSame($editor->id, (int) $audit->user_id);
            $this->assertNotNull($audit->created_at);
            $this->assertSame('TV depan', $audit->meta['screen']);
            $this->assertSame($outlet->id, $audit->meta['outlet_id']);
            $text = json_encode($audit->getAttributes());
            foreach ([$first, $second, hash('sha256', $first), hash('sha256', $second)] as $secret) {
                $this->assertStringNotContainsString($secret, $text);
            }
        }
    }

    public function test_without_outlets_update_all_four_routes_are_403(): void
    {
        $outlet = $this->outlet();
        $screen = $this->screen($outlet);
        $viewer = $this->userWith(['outlets-access'], $outlet);

        $this->actingAs($viewer)->get($this->index($outlet))->assertForbidden();
        $this->add($viewer, $outlet, 'TV')->assertForbidden();
        $this->regenerate($viewer, $outlet, $screen)->assertForbidden();
        $this->revoke($viewer, $outlet, $screen)->assertForbidden();

        $this->assertSame(1, ReadyScreen::count());
        $this->assertSame($screen->token_hash, $screen->fresh()->token_hash);
        $this->assertNull($screen->fresh()->revoked_at);
        $this->assertSame(0, AuditLog::where('auditable_type', $screen->getMorphClass())->count());
    }

    public function test_another_outlets_screens_are_404(): void
    {
        $mine = $this->outlet('MAL');
        $other = $this->outlet('TKB');
        $screen = $this->screen($other);
        $editor = $this->userWith(['outlets-update'], $mine);

        $this->actingAs($editor)->get($this->index($other))->assertNotFound();
        $this->add($editor, $other, 'TV')->assertNotFound();
        $this->regenerate($editor, $other, $screen)->assertNotFound();
        $this->revoke($editor, $other, $screen)->assertNotFound();
        // Another outlet's screen under my own outlet's path.
        $this->regenerate($editor, $mine, $screen)->assertNotFound();
        $this->revoke($editor, $mine, $screen)->assertNotFound();

        $this->assertNull($screen->fresh()->revoked_at);
        $this->assertSame($screen->token_hash, $screen->fresh()->token_hash);
    }

    public function test_a_screen_cannot_be_added_while_the_feature_is_off(): void
    {
        $outlet = $this->outlet(enabled: false);

        $this->add($this->userWith(['outlets-update'], $outlet), $outlet, 'TV')
            ->assertSessionHasErrors(['name' => __('messages.ready_screen.disabled')]);

        $this->assertSame(0, ReadyScreen::count());
    }

    public function test_the_eleventh_active_screen_is_refused(): void
    {
        $outlet = $this->outlet();
        $editor = $this->userWith(['outlets-update'], $outlet);
        foreach (range(1, 10) as $number) {
            $this->screen($outlet, "Layar {$number}");
        }

        $this->add($editor, $outlet, 'Layar 11')->assertSessionHasErrors(['name' => __('messages.ready_screen.limit')]);

        $this->assertSame(10, ReadyScreen::count());
    }

    public function test_revoked_screens_do_not_count_in_the_cap(): void
    {
        $outlet = $this->outlet();
        foreach (range(1, 10) as $number) {
            $this->screen($outlet, "Layar {$number}");
        }
        ReadyScreen::query()->limit(1)->first()->update(['revoked_at' => now()]);

        $this->add($this->userWith(['outlets-update'], $outlet), $outlet, 'Layar 11')->assertSessionHasNoErrors();
    }

    public function test_a_name_is_unique_among_the_outlets_active_screens(): void
    {
        $outlet = $this->outlet('MAL');
        $other = $this->outlet('TKB');
        $editor = $this->userWith(['outlets-update'], $outlet, $other);
        $screen = $this->screen($outlet, 'TV depan');

        $this->add($editor, $outlet, 'tv DEPAN')->assertSessionHasErrors(['name' => __('messages.ready_screen.name_taken')]);
        $this->add($editor, $other, 'TV depan')->assertSessionHasNoErrors();

        $this->revoke($editor, $outlet, $screen);
        $this->add($editor, $outlet, 'TV depan')->assertSessionHasNoErrors();
    }

    public function test_a_name_and_a_known_language_are_required(): void
    {
        $outlet = $this->outlet();

        $this->add($this->userWith(['outlets-update'], $outlet), $outlet, '', 'fr')->assertSessionHasErrors([
            'name' => __('messages.ready_screen.name_required'),
            'language' => __('messages.ready_screen.language'),
        ]);
    }

    public function test_regenerate_replaces_the_hash_on_the_same_screen(): void
    {
        $outlet = $this->outlet();
        $screen = $this->screen($outlet);

        $token = $this->tokenIn($this->regenerate($this->userWith(['outlets-update'], $outlet), $outlet, $screen));

        $this->assertSame(1, ReadyScreen::count());
        $this->assertSame(hash('sha256', $token), $screen->fresh()->token_hash);
        $this->assertNotSame($screen->token_hash, $screen->fresh()->token_hash);
    }

    public function test_revoke_twice_audits_once_and_a_revoked_screen_gets_no_new_link(): void
    {
        $outlet = $this->outlet();
        $editor = $this->userWith(['outlets-update'], $outlet);
        $screen = $this->screen($outlet);

        $this->revoke($editor, $outlet, $screen)->assertSessionHas('success', __('messages.ready_screen.revoked'));
        $revokedAt = $screen->fresh()->revoked_at;
        $this->travel(1)->minutes();
        $this->revoke($editor, $outlet, $screen)->assertSessionHasNoErrors();

        $this->assertNotNull($revokedAt);
        $this->assertEquals($revokedAt, $screen->fresh()->revoked_at);
        $this->assertSame(1, AuditLog::where('event', 'ready_screen.revoked')->count());

        $this->regenerate($editor, $outlet, $screen)
            ->assertSessionHasErrors(['screen' => __('messages.ready_screen.already_revoked')])
            ->assertSessionMissing('readyScreenLink');
    }

    public function test_a_write_without_a_recent_password_confirmation_changes_nothing(): void
    {
        $outlet = $this->outlet();
        $screen = $this->screen($outlet);
        $editor = $this->userWith(['outlets-update'], $outlet);

        $this->actingAs($editor)->delete(route('settings.outlets.ready-screens.revoke', [$outlet, $screen]))
            ->assertRedirect();

        $this->assertNull($screen->fresh()->revoked_at);
    }

    public function test_deleting_an_outlet_deletes_its_screens(): void
    {
        $outlet = $this->outlet();
        $this->screen($outlet);

        $outlet->delete();

        $this->assertSame(0, ReadyScreen::count());
    }

    private function outlet(string $code = 'MAL', bool $enabled = true): Outlet
    {
        $outlet = Outlet::create(['code' => $code, 'name' => 'Outlet '.$code, 'is_sales_enabled' => true]);
        app(QueueNumberSettingsService::class)->update($outlet, ['queue_enabled' => $enabled]);

        return $outlet;
    }

    private function userWith(array $permissions, Outlet ...$outlets): User
    {
        foreach ($permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user = tap(User::factory()->create())->givePermissionTo($permissions);
        $user->markEmailAsVerified();
        $user->outlets()->attach(collect($outlets)->pluck('id'));

        return $user;
    }

    private function screen(Outlet $outlet, string $name = 'TV lama'): ReadyScreen
    {
        return $outlet->screens()->create(['name' => $name, 'language' => 'id', 'token_hash' => hash('sha256', $outlet->id.$name)]);
    }

    private function index(Outlet $outlet): string
    {
        return route('settings.outlets.ready-screens.index', $outlet);
    }

    private function add(User $user, Outlet $outlet, string $name, string $language = 'id'): TestResponse
    {
        return $this->withSession($this->recentlyConfirmedSession())->actingAs($user)
            ->post(route('settings.outlets.ready-screens.store', $outlet), ['name' => $name, 'language' => $language]);
    }

    private function regenerate(User $user, Outlet $outlet, ReadyScreen $screen): TestResponse
    {
        return $this->withSession($this->recentlyConfirmedSession())->actingAs($user)
            ->post(route('settings.outlets.ready-screens.regenerate', [$outlet, $screen]));
    }

    private function revoke(User $user, Outlet $outlet, ReadyScreen $screen): TestResponse
    {
        return $this->withSession($this->recentlyConfirmedSession())->actingAs($user)
            ->delete(route('settings.outlets.ready-screens.revoke', [$outlet, $screen]));
    }

    private function tokenIn(TestResponse $response): string
    {
        return basename((string) $response->baseResponse->getSession()->get('readyScreenLink'));
    }
}
