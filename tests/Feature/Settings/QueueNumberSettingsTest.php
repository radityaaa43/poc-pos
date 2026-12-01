<?php

namespace Tests\Feature\Settings;

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\QueueNumberSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// REQ-012 AC-01, AC-02, AC-31 (defaults): the queue number settings (Layar Pesanan Siap) of an outlet.
class QueueNumberSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULTS = [
        'queue_enabled' => false, 'queue_prefix' => '', 'queue_digits' => 3,
        'queue_reset_time' => '00:00', 'queue_ready_minutes' => 15, 'queue_chime' => true,
    ];

    private const CHOSEN = [
        'queue_enabled' => true, 'queue_prefix' => 'A', 'queue_digits' => 4,
        'queue_reset_time' => '04:30', 'queue_ready_minutes' => 20, 'queue_chime' => false,
    ];

    public function test_an_outlet_that_never_saved_is_off_with_the_defaults(): void
    {
        $this->assertSame(self::DEFAULTS, $this->settings($this->outlet()));
        $this->assertSame(0, $this->storedRows());
    }

    public function test_the_web_form_saves_the_settings_with_one_audit_row_of_old_and_new(): void
    {
        $outlet = $this->outlet();
        $editor = $this->userWith(['outlets-update'], $outlet);

        $this->saveOnWeb($editor, $outlet, ['queue_prefix' => 'a'] + self::CHOSEN)->assertSessionHasNoErrors();

        $this->assertSame(self::CHOSEN, $this->settings($outlet));
        $audit = $this->audits()->sole();
        $this->assertSame($editor->id, (int) $audit->user_id);
        $this->assertSame('Outlet queue number settings changed', $audit->description);
        $this->assertEquals(self::DEFAULTS, $audit->before);
        $this->assertEquals(self::CHOSEN, $audit->after);
        $this->assertNotNull($audit->created_at);
    }

    public function test_saving_the_same_values_writes_nothing(): void
    {
        $outlet = $this->outlet();
        $editor = $this->userWith(['outlets-update'], $outlet);

        $this->saveOnWeb($editor, $outlet, self::DEFAULTS)->assertSessionHasNoErrors();

        $this->assertSame(0, $this->storedRows());
        $this->assertSame(0, $this->audits()->count());
    }

    public function test_only_the_changed_keys_are_written_and_audited(): void
    {
        $outlet = $this->outlet();
        $editor = $this->userWith(['outlets-update'], $outlet);

        $this->saveOnWeb($editor, $outlet, ['queue_ready_minutes' => '30'] + self::DEFAULTS)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->storedRows());
        $this->assertEquals(['queue_ready_minutes' => 15], $this->audits()->sole()->before);
        $this->assertEquals(['queue_ready_minutes' => 30], $this->audits()->sole()->after);
    }

    public function test_the_api_saves_and_audits_the_settings(): void
    {
        $outlet = $this->outlet();
        $this->confirmedApiUser($this->userWith(['outlets-update'], $outlet));

        $this->putJson(route('api.settings.outlets.update', $outlet), $this->payload($outlet, self::CHOSEN))->assertOk();

        $this->assertSame(self::CHOSEN, $this->settings($outlet));
        $this->assertSame(1, $this->audits()->count());
    }

    public function test_a_null_prefix_clears_it_and_an_absent_key_changes_nothing(): void
    {
        $outlet = $this->outlet();
        $editor = $this->userWith(['outlets-update'], $outlet);
        $this->saveOnWeb($editor, $outlet, self::CHOSEN)->assertSessionHasNoErrors();

        // No queue field at all: an older client leaves everything as it is.
        $this->saveOnWeb($editor, $outlet, [])->assertSessionHasNoErrors();
        $this->assertSame(self::CHOSEN, $this->settings($outlet));
        $this->assertSame(1, $this->audits()->count());

        // The emptied input arrives as null.
        $this->saveOnWeb($editor, $outlet, ['queue_prefix' => ''])->assertSessionHasNoErrors();
        $this->assertEquals(['queue_prefix' => ''] + self::CHOSEN, $this->settings($outlet));
        $this->assertEquals(['queue_prefix' => ''], $this->audits()->latest('id')->first()->after);
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_values_are_refused(string $field, mixed $value, string $message): void
    {
        $outlet = $this->outlet();
        $editor = $this->userWith(['outlets-update'], $outlet);
        $editor->update(['locale' => 'id']);

        $this->saveOnWeb($editor, $outlet, [$field => $value])->assertSessionHasErrors([$field => $message]);

        $this->confirmedApiUser($editor);
        $this->putJson(route('api.settings.outlets.update', $outlet), $this->payload($outlet, [$field => $value]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertSame(0, $this->storedRows());
        $this->assertSame(0, $this->audits()->count());
    }

    /** @return array<string, array<int, mixed>> */
    public static function invalidValues(): array
    {
        $prefix = 'Awalan nomor antrean harus 0 sampai 2 huruf.';
        $digits = 'Jumlah digit harus 2 sampai 4.';
        $time = 'Jam reset harus berformat JJ:MM.';
        $minutes = 'Batas waktu harus 1 sampai 120 menit.';

        return [
            'three letters' => ['queue_prefix', 'ABC', $prefix],
            'a digit in the prefix' => ['queue_prefix', 'A1', $prefix],
            'one digit' => ['queue_digits', 1, $digits],
            'five digits' => ['queue_digits', 5, $digits],
            'hour 25' => ['queue_reset_time', '25:00', $time],
            'no minutes' => ['queue_reset_time', '4', $time],
            'zero minutes' => ['queue_ready_minutes', 0, $minutes],
            '121 minutes' => ['queue_ready_minutes', 121, $minutes],
        ];
    }

    public function test_a_user_without_outlets_update_gets_403_on_web_and_api(): void
    {
        $outlet = $this->outlet();
        $viewer = $this->userWith(['outlets-access'], $outlet);

        $this->saveOnWeb($viewer, $outlet, self::CHOSEN)->assertForbidden();

        Sanctum::actingAs($viewer, ['outlets-access']);
        $this->putJson(route('api.settings.outlets.update', $outlet), $this->payload($outlet, self::CHOSEN))->assertForbidden();

        $this->assertSame(0, $this->storedRows());
        $this->assertSame(0, $this->audits()->count());
    }

    public function test_the_outlet_lists_carry_each_outlets_own_settings(): void
    {
        $set = $this->outlet('AAA');
        $unset = $this->outlet('BBB');
        Setting::setForOutlet('queue_enabled', '1', $set);
        Setting::setForOutlet('queue_prefix', 'A', $set);
        $viewer = $this->userWith(['outlets-access'], $set);
        $viewer->outlets()->attach($unset->id);
        $expected = ['AAA' => ['queue_enabled' => true, 'queue_prefix' => 'A'] + self::DEFAULTS, 'BBB' => self::DEFAULTS];

        $this->withoutVite()->actingAs($viewer)->get(route('settings.outlets.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Settings/Outlets/Index')
                ->where('outlets', fn ($outlets) => collect($outlets)->pluck('queue_settings', 'code')->toArray() == $expected));

        Sanctum::actingAs($viewer, ['outlets-access']);
        $listed = $this->getJson('/api/v1/settings/outlets')->assertOk()->json('data');
        $this->assertEquals($expected, collect($listed)->pluck('queue_settings', 'code')->all());
    }

    public function test_the_number_is_the_prefix_and_the_padded_digits(): void
    {
        $service = app(QueueNumberSettingsService::class);

        $this->assertSame('001', $service->format(1, self::DEFAULTS));
        $this->assertSame('AB0012', $service->format(12, ['queue_prefix' => 'AB', 'queue_digits' => 4] + self::DEFAULTS));
    }

    public function test_a_business_day_starts_at_the_reset_time(): void
    {
        $service = app(QueueNumberSettingsService::class);
        $at = fn (string $time, string $reset) => $service->businessDay(
            ['queue_reset_time' => $reset] + self::DEFAULTS,
            Carbon::parse("2027-01-02 {$time}", config('app.timezone')),
        );

        $this->assertSame('2027-01-02', $at('00:00', '00:00'));
        $this->assertSame('2027-01-01', $at('04:29', '04:30'));
        $this->assertSame('2027-01-02', $at('04:30', '04:30'));
    }

    private function outlet(string $code = 'MAL'): Outlet
    {
        $outlet = Outlet::create(['code' => $code, 'name' => 'Outlet '.$code, 'is_sales_enabled' => true]);
        Warehouse::create([
            'outlet_id' => $outlet->id, 'code' => $code, 'name' => $code,
            'type' => 'branch', 'is_active' => true, 'sort_order' => 0,
        ]);

        return $outlet;
    }

    private function userWith(array $permissions, Outlet $outlet): User
    {
        foreach ($permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user = tap(User::factory()->create())->givePermissionTo($permissions);
        $user->markEmailAsVerified();
        $user->outlets()->attach($outlet->id, ['is_default' => true]);

        return $user;
    }

    private function payload(Outlet $outlet, array $extra): array
    {
        return ['name' => $outlet->name, 'code' => $outlet->code, 'is_sales_enabled' => true] + $extra;
    }

    private function saveOnWeb(User $user, Outlet $outlet, array $extra): TestResponse
    {
        return $this->withSession($this->recentlyConfirmedSession())->actingAs($user)
            ->put(route('settings.outlets.update', $outlet), $this->payload($outlet, $extra));
    }

    private function confirmedApiUser(User $user): void
    {
        Sanctum::actingAs($user, ['*']);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
    }

    private function settings(Outlet $outlet): array
    {
        return app(QueueNumberSettingsService::class)->get($outlet);
    }

    private function storedRows(): int
    {
        return Setting::whereIn('key', array_keys(self::DEFAULTS))->count();
    }

    private function audits()
    {
        return AuditLog::where('event', 'outlet.queue_settings_updated');
    }
}
