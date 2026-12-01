<?php

namespace Tests\Feature\FixedCosts;

use App\Models\AuditLog;
use App\Models\FixedCost;
use App\Services\ProfitCost\FixedCostLines;
use App\Services\ProfitCost\ProfitCostScope;
use Illuminate\Testing\TestResponse;

/** One row's three actions, sent as the list page sends them, on 15 March 2027 (WIB). */
trait ActsOnFixedCosts
{
    use ManagesFixedCosts;

    /** A cost of the arranged outlet; running since January unless told otherwise. */
    private function rent(array $attributes = []): FixedCost
    {
        return FixedCost::factory()->create($attributes + ['outlet_id' => $this->outlet->id, 'start_month' => '2027-01-01']);
    }

    private function send(string $action, FixedCost $cost, array $data): TestResponse
    {
        return $this->actingAs($this->user)->from(route('fixed-costs.index'))->post(route("fixed-costs.{$action}", $cost), $data);
    }

    /** The report's Biaya tetap line of the arranged outlet. */
    private function line(string $from, string $until): int
    {
        return (new FixedCostLines)->amount(new ProfitCostScope([$this->outlet->id], $from, $until, true, collect()));
    }

    /** The one row there was is as it was, no row was added and nothing was audited. */
    private function assertRefused(TestResponse $response, FixedCost $cost, string $reason): void
    {
        $response->assertSessionHasErrors(['fixed_cost' => __("messages.fixed_costs.{$reason}")]);
        $this->assertEquals($cost->attributesToArray(), array_intersect_key($cost->fresh()->attributesToArray(), $cost->attributesToArray()));
        $this->assertSame(1, FixedCost::count());
        $this->assertSame(0, AuditLog::count());
    }
}
