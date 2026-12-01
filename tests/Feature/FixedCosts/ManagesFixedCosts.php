<?php

namespace Tests\Feature\FixedCosts;

use App\Models\Outlet;
use App\Models\User;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;

/** An outlet and a user who may manage its fixed costs, on 15 March 2027 (WIB). */
trait ManagesFixedCosts
{
    /** Input each row action accepts for a cost that starts this month. */
    private const VALID_ACTIONS = ['monthly_amount' => 1, 'effective_month' => '2027-04', 'end_month' => '2027-04', 'reason' => 'salah'];

    private Outlet $outlet;

    private User $user;

    private function arrangeManager(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2027-03-15 03:00:00', 'UTC'));
        Permission::firstOrCreate(['name' => 'fixed-costs-manage', 'guard_name' => 'web']);
        $this->outlet = $this->makeOutlet('OUT-A');
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('fixed-costs-manage');
        $this->user->outlets()->attach($this->outlet->id, ['is_default' => true]);
    }

    private function makeOutlet(string $code): Outlet
    {
        return Outlet::create(['code' => $code, 'name' => "Outlet {$code}", 'is_active' => true]);
    }

    /** What the add form sends; March 2027 is this month. */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'outlet_id' => $this->outlet->id, 'name' => 'Sewa', 'monthly_amount' => 3_100_000,
            'start_month' => '2027-03', 'end_month' => null,
        ];
    }
}
