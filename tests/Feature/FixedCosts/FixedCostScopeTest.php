<?php

namespace Tests\Feature\FixedCosts;

use App\Models\FixedCost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** REQ-013 AC-10, AC-11: the list and the add form stay inside the user's outlets. */
class FixedCostScopeTest extends TestCase
{
    use ManagesFixedCosts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->arrangeManager();
    }

    public function test_cannot_add_to_an_outlet_outside_access(): void
    {
        $outside = $this->makeOutlet('OUT-B');

        // One text for an outlet of somebody else and for none at all.
        foreach ([$outside->id, 999_999] as $outletId) {
            $this->actingAs($this->user)
                ->post(route('fixed-costs.store'), $this->form(['outlet_id' => $outletId]))
                ->assertSessionHasErrors(['outlet_id' => __('messages.fixed_costs.outlet')]);
        }

        $this->assertSame(0, FixedCost::count());
    }

    public function test_another_outlets_row_is_404_for_every_action(): void
    {
        $outside = $this->makeOutlet('OUT-B');
        $cost = $this->rent(['outlet_id' => $outside->id]);

        foreach (['change-amount', 'end', 'cancel'] as $action) {
            $this->actingAs($this->user)->post(route("fixed-costs.{$action}", $cost), self::VALID_ACTIONS)->assertNotFound();
        }

        $this->assertSame([1, FixedCost::STATUS_ACTIVE, null], [FixedCost::count(), $cost->fresh()->status, $cost->fresh()->end_month]);
    }

    public function test_another_outlets_rows_are_not_listed_even_when_filtered_for(): void
    {
        $outside = $this->makeOutlet('OUT-B');
        $this->rent(['outlet_id' => $outside->id]);

        $this->assertListed([]);
        $this->assertListed([], ['outlet_id' => $outside->id]);
    }

    public function test_inactive_outlet_rows_are_not_listed(): void
    {
        $this->rent();

        $this->outlet->update(['is_active' => false]);
        $this->assertListed([]);

        $this->outlet->update(['is_active' => true]);
        $this->assertListed(['Sewa']);
    }

    public function test_the_list_filters_by_outlet(): void
    {
        $second = $this->makeOutlet('OUT-B');
        $this->user->outlets()->attach($second->id);
        $this->rent();
        $this->rent(['outlet_id' => $second->id, 'name' => 'Internet']);

        $this->assertListed(['Internet', 'Sewa']);
        $this->assertListed(['Internet'], ['outlet_id' => $second->id]);
    }

    public function test_a_cost_past_its_end_month_is_listed_and_filtered_as_ended(): void
    {
        $this->rent(['name' => 'Running', 'end_month' => '2027-03-01']);
        $this->rent(['name' => 'Ran out', 'start_month' => '2027-01-01', 'end_month' => '2027-02-01']);
        $this->rent(['name' => 'Stopped', 'status' => FixedCost::STATUS_ENDED]);
        $this->rent(['name' => 'Mistake', 'status' => FixedCost::STATUS_CANCELLED, 'end_month' => '2027-02-01']);

        $this->assertListed(['Running'], ['status' => 'active']);
        $this->assertListed(['Stopped', 'Ran out'], ['status' => 'ended']);
        $this->assertListed(['Mistake'], ['status' => 'cancelled']);
        $this->actingAs($this->user)->get(route('fixed-costs.index', ['status' => 'ended']))
            ->assertInertia(fn (Assert $page) => $page->where('costs.data.1.status', FixedCost::STATUS_ENDED));
    }

    private function rent(array $attributes = []): FixedCost
    {
        return FixedCost::factory()->create($attributes + ['outlet_id' => $this->outlet->id, 'start_month' => '2027-03-01']);
    }

    /** @param  array<int, string>  $names  in list order: newest start month first, then newest row */
    private function assertListed(array $names, array $query = []): void
    {
        $this->actingAs($this->user)->get(route('fixed-costs.index', $query))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('costs.data', fn ($rows) => collect($rows)->pluck('name')->all() === $names));
    }
}
