<?php

namespace Tests\Feature\FixedCosts;

use App\Models\AuditLog;
use App\Models\FixedCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** REQ-013 AC-10, AC-11: adding a fixed cost. */
class StoreFixedCostTest extends TestCase
{
    use ManagesFixedCosts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arrangeManager();
    }

    public function test_a_cost_is_stored_active_audited_and_listed(): void
    {
        $this->actingAs($this->user)
            ->post(route('fixed-costs.store'), $this->form(['end_month' => '2027-12']))
            ->assertRedirect(route('fixed-costs.index'))
            ->assertSessionHas('success', __('messages.fixed_costs.created'));

        $cost = FixedCost::sole();
        $this->assertSame(FixedCost::STATUS_ACTIVE, $cost->status);
        $this->assertSame($this->user->id, (int) $cost->created_by);
        $this->assertSame('2027-03-01', $cost->start_month->toDateString());
        $this->assertSame('2027-12-01', $cost->end_month->toDateString());
        $this->assertSame('2027-03-01', AuditLog::where('event', 'fixed_cost.created')->sole()->after['start_month']);

        $this->actingAs($this->user)->get(route('fixed-costs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/FixedCosts/Index')
                ->where('minStartMonth', '2027-02')
                ->has('outlets', 1)
                ->has('costs.data', 1)
                ->where('costs.data.0.name', 'Sewa')
                ->where('costs.data.0.outlet', 'Outlet OUT-A')
                ->where('costs.data.0.monthly_amount', 3_100_000)
                ->where('costs.data.0.start_month', '2027-03')
                ->where('costs.data.0.end_month', '2027-12')
                ->where('costs.data.0.status', FixedCost::STATUS_ACTIVE));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function acceptedInput(): array
    {
        return [
            'starts last month' => [['start_month' => '2027-02']],
            'ends in its start month' => [['end_month' => '2027-03']],
            'smallest amount' => [['monthly_amount' => 1]],
            'largest amount' => [['monthly_amount' => 1_000_000_000]],
            'longest name' => [['name' => str_repeat('a', 100)]],
        ];
    }

    #[DataProvider('acceptedInput')]
    public function test_input_on_the_limit_is_accepted(array $input): void
    {
        $this->actingAs($this->user)
            ->post(route('fixed-costs.store'), $this->form($input))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, FixedCost::count());
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalidInput(): array
    {
        return [
            'start two months ago' => ['start_month', '2027-01', 'start_month'],
            'start missing' => ['start_month', '', 'start_month'],
            'start not a month' => ['start_month', '2027-03-15', 'start_month'],
            'end before start' => ['end_month', '2027-02', 'end_month'],
            'end not a month' => ['end_month', 'later', 'end_month'],
            'amount zero' => ['monthly_amount', 0, 'amount'],
            'amount negative' => ['monthly_amount', -1, 'amount'],
            'amount over the limit' => ['monthly_amount', 1_000_000_001, 'amount'],
            'amount with decimals' => ['monthly_amount', '1000.5', 'amount'],
            'name empty' => ['name', '   ', 'name_required'],
            'name too long' => ['name', str_repeat('a', 101), 'name_max'],
        ];
    }

    #[DataProvider('invalidInput')]
    public function test_invalid_input_is_refused(string $field, mixed $value, string $message): void
    {
        $this->actingAs($this->user)
            ->post(route('fixed-costs.store'), $this->form([$field => $value]))
            ->assertSessionHasErrors([$field => __("messages.fixed_costs.{$message}")]);

        $this->assertSame(0, FixedCost::count());
    }
}
