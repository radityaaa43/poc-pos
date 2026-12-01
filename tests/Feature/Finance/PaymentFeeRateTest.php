<?php

namespace Tests\Feature\Finance;

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\PaymentFeeRate;
use App\Models\User;
use App\Support\PaymentFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** REQ-013: the payment-fee rates of an outlet, per payment method. */
class PaymentFeeRateTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private Outlet $other;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // 00:30 on 1 December in Jakarta, still 30 November in UTC.
        $this->travelTo(Carbon::parse('2026-11-30 17:30:00', 'UTC'));
        $this->outlet = Outlet::create(['code' => 'MAL', 'name' => 'Malabar', 'is_active' => true]);
        $this->other = Outlet::create(['code' => 'TKB', 'name' => 'Tebet', 'is_active' => true]);
        $this->user = $this->userWith(['payment-fees-manage']);
    }

    public function test_saving_a_rate_adds_a_row_and_leaves_the_old_one(): void
    {
        $this->save(['rate_percent' => '0.7', 'effective_from' => '2026-12-01'])->assertSessionHasNoErrors();
        $first = PaymentFeeRate::sole();

        $this->save(['rate_percent' => '1.25', 'fixed_amount' => 500, 'effective_from' => '2026-12-02'])
            ->assertSessionHas('success');

        $this->assertDatabaseCount('payment_fee_rates', 2);
        $this->assertSame($first->getAttributes(), $first->fresh()?->getAttributes());
        $this->assertDatabaseHas('payment_fee_rates', [
            'outlet_id' => $this->outlet->id, 'method' => 'qris', 'fixed_amount' => 500, 'created_by' => $this->user->id,
        ]);
    }

    public function test_page_shows_the_rate_in_force_today_and_the_history(): void
    {
        $this->save(['rate_percent' => '0.7', 'effective_from' => '2026-12-01']);
        $this->save(['rate_percent' => '1.5', 'effective_from' => '2026-12-10']);

        $this->actingAs($this->user)->get(route('payment-fees.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/PaymentFees/Index')
                ->where('today', '2026-12-01')
                ->where('outletId', $this->outlet->id)
                ->has('outlets', 1)
                ->has('methods', 5)
                ->where('methods.4.method', 'qris')
                ->where('methods.4.current.rate_percent', '0.70')
                ->where('methods.4.history.0.effective_from', '2026-12-10')
                ->where('methods.4.history.1.effective_from', '2026-12-01')
                ->where('methods.0.current', null)
                ->has('methods.0.history', 0));
    }

    /** @return array<string, array{array<string, mixed>, string, string, string}> */
    public static function refusals(): array
    {
        $percent = ['Persen harus 0 sampai 100, paling banyak dua angka desimal.', 'The percent must be 0 to 100, with at most two decimals.'];
        $fixed = ['Biaya tetap harus rupiah bulat dari 0 sampai 1.000.000.', 'The fixed fee must be whole rupiah from 0 to 1,000,000.'];

        return [
            'percent above 100' => [['rate_percent' => '100.01'], 'rate_percent', ...$percent],
            'negative percent' => [['rate_percent' => '-1'], 'rate_percent', ...$percent],
            'three decimals' => [['rate_percent' => '0.705'], 'rate_percent', ...$percent],
            'fixed too high' => [['fixed_amount' => 1000001], 'fixed_amount', ...$fixed],
            'negative fixed' => [['fixed_amount' => -1], 'fixed_amount', ...$fixed],
            'fixed with cents' => [['fixed_amount' => '10.5'], 'fixed_amount', ...$fixed],
            'past date in Jakarta' => [
                ['effective_from' => '2026-11-30'], 'effective_from',
                'Tanggal berlaku paling awal hari ini.', 'The effective date cannot be before today.',
            ],
            'unknown method' => [['method' => 'voucher'], 'method', 'Metode pembayaran tidak dikenal.', 'Unknown payment method.'],
            'unknown outlet' => [['outlet_id' => 999999], 'outlet_id', 'Outlet tidak bisa diakses.', 'You cannot access this outlet.'],
        ];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('refusals')]
    public function test_refusals(array $input, string $field, string $indonesian, string $english): void
    {
        // Set it: the test client sends Accept-Language en, which wins when the user has no locale.
        $this->user->update(['locale' => 'id']);
        $this->save($input)->assertSessionHasErrors([$field => $indonesian]);

        $this->user->update(['locale' => 'en']);
        $this->save($input)->assertSessionHasErrors([$field => $english]);

        $this->assertDatabaseCount('payment_fee_rates', 0);
    }

    public function test_cannot_save_for_inaccessible_outlet(): void
    {
        $this->actingAs($this->user)->postJson(route('payment-fees.store'), $this->input(['outlet_id' => $this->other->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('outlet_id');

        $this->assertDatabaseCount('payment_fee_rates', 0);
    }

    public function test_other_outlet_is_invisible(): void
    {
        PaymentFeeRate::create($this->input(['outlet_id' => $this->other->id]));

        $this->actingAs($this->user)->get(route('payment-fees.index'))
            ->assertInertia(fn (Assert $page) => $page->has('outlets', 1)->has('methods.4.history', 0));
        $this->actingAs($this->user)->getJson(route('payment-fees.index', ['outlet_id' => $this->other->id]))
            ->assertStatus(422);
    }

    public function test_without_permission_is_403(): void
    {
        $user = $this->userWith(['payment-settings-access']);

        $this->actingAs($user)->get(route('payment-fees.index'))->assertForbidden();
        $this->actingAs($user)->post(route('payment-fees.store'), $this->input())->assertForbidden();
        $this->assertDatabaseCount('payment_fee_rates', 0);
    }

    public function test_save_is_audited(): void
    {
        $this->save(['rate_percent' => '0.7']);
        $this->save(['rate_percent' => '1', 'effective_from' => '2026-12-05']);

        $logs = AuditLog::where('module', 'payment_fees')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame('payment_fee_rate.created', $logs[0]->event);
        $this->assertSame($this->user->id, $logs[0]->user_id);
        $this->assertEmpty($logs[0]->before);
        $this->assertSame('0.70', $logs[1]->before['rate_percent']);
        $this->assertSame('2026-12-01', $logs[1]->before['effective_from']);
        $this->assertSame('1.00', $logs[1]->after['rate_percent']);
        $this->assertSame('2026-12-05', $logs[1]->after['effective_from']);
        $this->assertSame($this->outlet->id, $logs[1]->after['outlet_id']);
        $this->assertSame('qris', $logs[1]->after['method']);
        $this->assertSame(0, $logs[1]->after['fixed_amount']);
    }

    public function test_double_submit_changes_no_fee(): void
    {
        $this->save(['rate_percent' => '0.7', 'fixed_amount' => 100]);
        $this->save(['rate_percent' => '0.7', 'fixed_amount' => 100]);

        $rate = PaymentFeeRate::effectiveOn(PaymentFeeRate::all(), '2026-12-01');
        $this->assertNotNull($rate);
        $this->assertSame(800, PaymentFee::of(100000, $rate->rate_percent, $rate->fixed_amount));
    }

    /** @param array<string, mixed> $overrides */
    private function save(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->user)->post(route('payment-fees.store'), $this->input($overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + [
            'outlet_id' => $this->outlet->id,
            'method' => 'qris',
            'rate_percent' => '0.7',
            'fixed_amount' => 0,
            'effective_from' => '2026-12-01',
        ];
    }

    /** @param list<string> $permissions */
    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $user->outlets()->attach($this->outlet->id);

        return $user;
    }
}
