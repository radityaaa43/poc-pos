<?php

namespace Tests\Feature\ReadyScreen;

use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\ReadyScreen;
use App\Models\ReadyScreenMinute;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\QueueNumberSettingsService;
use App\Services\ReadyScreenUptimeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// REQ-012 success metric "Layar terhubung" (#721): which minutes had a connected screen, and their share of the
// minutes with an open cashier shift.
class ReadyScreenUptimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01 12:00:00');
    }

    public function test_two_screens_in_one_minute_record_one_minute(): void
    {
        $outlet = $this->outlet();
        [, $first] = $this->screen($outlet, 'TV depan');
        [, $second] = $this->screen($outlet, 'TV samping');

        $this->travelTo('2026-12-01 12:00:05');
        $this->poll($first);
        $this->travelTo('2026-12-01 12:00:40');
        $this->poll($second);

        $this->assertSame(['2026-12-01 12:00:00'], $this->recorded($outlet));
        // Nothing about the screen or its viewer.
        $this->assertEqualsCanonicalizing(['id', 'outlet_id', 'minute'], Schema::getColumnListing('ready_screen_minutes'));
    }

    public function test_every_minute_of_a_connected_screen_is_recorded(): void
    {
        $outlet = $this->outlet();
        [, $token] = $this->screen($outlet);

        // Every 5 seconds from the middle of a minute: a "60 seconds since the last write" rule would drift.
        for ($time = Carbon::parse('2026-12-01 12:00:31'); $time->lt('2026-12-01 12:03:00'); $time->addSeconds(5)) {
            $this->travelTo($time->copy());
            $this->poll($token)->assertOk();
        }

        $this->assertSame(
            ['2026-12-01 12:00:00', '2026-12-01 12:01:00', '2026-12-01 12:02:00'],
            $this->recorded($outlet),
        );
    }

    public function test_a_revoked_link_records_nothing(): void
    {
        $outlet = $this->outlet();
        [$screen, $token] = $this->screen($outlet);
        $screen->update(['revoked_at' => now()]);

        $this->poll($token)->assertNotFound();
        $this->poll(hash('sha256', 'unknown'))->assertNotFound();

        $this->assertSame(0, ReadyScreenMinute::count());
    }

    public function test_the_share_of_open_minutes_with_a_screen(): void
    {
        $outlet = $this->outlet();
        $this->screen($outlet, createdAt: '08:00');
        $this->shift($outlet, '10:00', '10:59');
        $this->connected($outlet, '10:00', '10:29');

        $this->assertSame(['percent' => 50], $this->uptime($outlet));
        $this->actingAs($this->manager($outlet))
            ->get(route('settings.outlets.ready-screens.index', $outlet))
            ->assertInertia(fn (Assert $page) => $page->where('uptime.percent', 50));
    }

    public function test_overlapping_shifts_count_each_minute_once(): void
    {
        $outlet = $this->outlet();
        $this->screen($outlet, createdAt: '08:00');
        $this->shift($outlet, '10:00', '10:59');
        $this->shift($outlet, '10:30', '10:59');
        $this->connected($outlet, '10:00', '10:29');

        $this->assertSame(['percent' => 50], $this->uptime($outlet));
    }

    public function test_minutes_outside_a_shift_change_nothing(): void
    {
        $outlet = $this->outlet();
        $this->screen($outlet, createdAt: '08:00');
        $this->connected($outlet, '09:00', '09:09');
        $this->shift($outlet, '10:00', '10:59');
        $this->connected($outlet, '10:00', '10:29');
        $this->connected($outlet, '11:30', '11:39');

        $this->assertSame(['percent' => 50], $this->uptime($outlet));
    }

    public function test_an_open_shift_counts_up_to_now(): void
    {
        $outlet = $this->outlet();
        $this->screen($outlet, createdAt: '08:00');
        $this->shift($outlet, '11:00', null);
        $this->connected($outlet, '11:00', '11:29');

        // 11:00 to 12:00, the current minute included.
        $this->assertSame(['percent' => 49], $this->uptime($outlet));
    }

    public function test_a_force_closed_shift_counts_to_its_closing_time(): void
    {
        $outlet = $this->outlet();
        $this->screen($outlet, createdAt: '08:00');
        $this->shift($outlet, '10:00', '10:19', CashierShift::STATUS_FORCE_CLOSED);
        $this->connected($outlet, '10:00', '10:09');

        $this->assertSame(['percent' => 50], $this->uptime($outlet));
    }

    public function test_the_window_starts_at_the_first_screen(): void
    {
        $outlet = $this->outlet();
        [$screen] = $this->screen($outlet, createdAt: '08:00');
        // A revoked screen still counts as the outlet's first one.
        $screen->update(['revoked_at' => now()]);
        $this->shift($outlet, '07:00', '07:59');
        $this->connected($outlet, '07:00', '07:59');
        $this->shift($outlet, '10:00', '10:59');
        $this->connected($outlet, '10:00', '10:29');

        $this->assertSame(['percent' => 50], $this->uptime($outlet));
    }

    public function test_the_window_starts_at_the_first_recorded_minute(): void
    {
        $outlet = $this->outlet();
        $this->screen($outlet, createdAt: '08:00');
        $this->shift($outlet, '10:00', '10:59');
        $this->connected($outlet, '10:30', '10:44');

        $this->assertSame(['percent' => 50], $this->uptime($outlet));
    }

    public function test_the_window_is_the_last_seven_days(): void
    {
        $outlet = $this->outlet();
        [$screen] = $this->screen($outlet);
        ReadyScreen::whereKey($screen->id)->update(['created_at' => now()->subDays(10)]);
        ReadyScreenMinute::create(['outlet_id' => $outlet->id, 'minute' => now()->subDays(9)]);
        // Eight days ago, never connected: counted, the figure would be 50.
        $old = $this->shift($outlet, '10:00', '10:59');
        $old->update(['opened_at' => $old->opened_at->subDays(8), 'closed_at' => $old->closed_at->subDays(8)]);
        $this->shift($outlet, '10:00', '10:59');
        $this->connected($outlet, '10:00', '10:59');

        $this->assertSame(['percent' => 100], $this->uptime($outlet));
    }

    public function test_no_open_minute_reads_a_dash(): void
    {
        $outlet = $this->outlet();
        $this->screen($outlet, createdAt: '08:00');

        // Nothing recorded anywhere yet, then recorded minutes but no shift.
        $this->assertSame(['percent' => null], $this->uptime($outlet));
        $this->connected($outlet, '10:00', '10:29');
        $this->assertSame(['percent' => null], $this->uptime($outlet));
    }

    public function test_an_outlet_without_screens_shows_nothing(): void
    {
        $outlet = $this->outlet();
        $this->shift($outlet, '10:00', '10:59');

        $this->assertNull($this->uptime($outlet));
        $this->actingAs($this->manager($outlet))
            ->get(route('settings.outlets.ready-screens.index', $outlet))
            ->assertInertia(fn (Assert $page) => $page->where('uptime', null));
    }

    public function test_another_outlet_never_counts(): void
    {
        $outlet = $this->outlet();
        $other = $this->outlet('CBD');
        $this->screen($outlet, createdAt: '08:00');
        $this->shift($outlet, '10:00', '10:59');
        $this->connected($outlet, '10:00', '10:29');
        $this->connected($other, '10:30', '10:59');
        $this->shift($other, '11:00', '11:59');
        // A shift from before outlets had warehouses belongs to none.
        $this->shift($outlet, '11:00', '11:59')->update(['warehouse_id' => null]);

        $this->assertSame(['percent' => 50], $this->uptime($outlet));
    }

    public function test_old_minutes_are_pruned(): void
    {
        $outlet = $this->outlet();
        // The oldest row stays: it says since when minutes have been recorded.
        ReadyScreenMinute::create(['outlet_id' => $outlet->id, 'minute' => now()->subDays(10)]);
        ReadyScreenMinute::create(['outlet_id' => $outlet->id, 'minute' => now()->subDays(8)->subMinute()]);
        ReadyScreenMinute::create(['outlet_id' => $outlet->id, 'minute' => now()->subDays(7)]);

        $this->artisan('model:prune', ['--model' => [ReadyScreenMinute::class]])->assertSuccessful();

        $this->assertSame(['2026-11-21 12:00:00', '2026-11-24 12:00:00'], $this->recorded($outlet));
    }

    public function test_a_screen_dark_since_before_the_prune_reads_zero(): void
    {
        $outlet = $this->outlet();
        [$screen] = $this->screen($outlet);
        ReadyScreen::whereKey($screen->id)->update(['created_at' => now()->subDays(11)]);
        ReadyScreenMinute::create(['outlet_id' => $outlet->id, 'minute' => now()->subDays(10)]);
        $this->shift($outlet, '10:00', '10:59');

        $this->artisan('model:prune', ['--model' => [ReadyScreenMinute::class]])->assertSuccessful();

        $this->assertSame(['percent' => 0], $this->uptime($outlet));
    }

    public function test_migration_runs_down_then_up(): void
    {
        $migration = require database_path('migrations/2027_01_03_900001_create_ready_screen_minutes_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('ready_screen_minutes'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('ready_screen_minutes'));
    }

    private function outlet(string $code = 'MAL'): Outlet
    {
        $outlet = Outlet::create(['code' => $code, 'name' => 'Outlet '.$code, 'is_active' => true, 'is_sales_enabled' => true]);
        app(QueueNumberSettingsService::class)->update($outlet, ['queue_enabled' => true]);

        return $outlet;
    }

    /** @return array{ReadyScreen, string} the screen and its link token */
    private function screen(Outlet $outlet, string $name = 'TV depan', ?string $createdAt = null): array
    {
        $token = hash('sha256', $outlet->code.$name);
        $screen = $outlet->screens()->create(['name' => $name, 'language' => 'id', 'token_hash' => hash('sha256', $token)]);

        if ($createdAt !== null) {
            ReadyScreen::whereKey($screen->id)->update(['created_at' => Carbon::parse($createdAt)]);
        }

        return [$screen, $token];
    }

    /** A shift of today on the outlet's warehouse, from one clock time to another (null: still open). */
    private function shift(Outlet $outlet, string $from, ?string $to, string $status = CashierShift::STATUS_CLOSED): CashierShift
    {
        $warehouse = Warehouse::firstOrCreate(['code' => 'WH-'.$outlet->code], ['outlet_id' => $outlet->id, 'name' => 'Gudang '.Str::random(4)]);
        $cashier = User::factory()->create();

        return CashierShift::create([
            'user_id' => $cashier->id,
            'opened_by' => $cashier->id,
            'warehouse_id' => $warehouse->id,
            'opened_at' => Carbon::parse($from),
            'closed_at' => $to === null ? null : Carbon::parse($to),
            'opening_cash' => 0,
            'expected_cash' => 0,
            'status' => $to === null ? CashierShift::STATUS_OPEN : $status,
        ]);
    }

    /** Records every minute of today from one clock time to another, both included. */
    private function connected(Outlet $outlet, string $from, string $to): void
    {
        for ($minute = Carbon::parse($from); $minute->lte(Carbon::parse($to)); $minute->addMinute()) {
            ReadyScreenMinute::create(['outlet_id' => $outlet->id, 'minute' => $minute->copy()]);
        }
    }

    /** @return list<string> */
    private function recorded(Outlet $outlet): array
    {
        return ReadyScreenMinute::where('outlet_id', $outlet->id)->orderBy('minute')->get()
            ->map(fn (ReadyScreenMinute $row) => $row->minute->toDateTimeString())->all();
    }

    /** @return array{percent: ?int}|null */
    private function uptime(Outlet $outlet): ?array
    {
        return app(ReadyScreenUptimeService::class)->forOutlet($outlet);
    }

    private function manager(Outlet $outlet): User
    {
        Permission::firstOrCreate(['name' => 'outlets-update', 'guard_name' => 'web']);
        $user = tap(User::factory()->create())->givePermissionTo('outlets-update');
        $user->markEmailAsVerified();
        $user->outlets()->attach($outlet->id);

        return $user;
    }

    private function poll(string $token): TestResponse
    {
        return $this->getJson(route('ready-screen.state', $token));
    }
}
