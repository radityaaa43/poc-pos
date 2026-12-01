<?php

namespace Tests\Feature\Expenses;

use App\Http\Middleware\EnsureApiStepUp;
use App\Models\OperatingExpense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OutletExpenseGuardTest extends TestCase
{
    use MakesExpenses, RefreshDatabase;

    private const REFUSAL = 'Outlet yang sudah digunakan tidak dapat dihapus. Nonaktifkan outlet sebagai gantinya.';

    public function test_outlet_with_expenses_cannot_be_deleted(): void
    {
        // No warehouse on any of them, so the expense alone is the history.
        [$recorded, $voided, $unused] = [$this->makeOutlet('OUT-A'), $this->makeOutlet('OUT-B'), $this->makeOutlet('OUT-C')];
        $this->expense($recorded, 100, '2026-12-10');
        $this->expense($voided, 100, '2026-12-10', $this->voidedOn('2026-12-11'));
        $admin = $this->userWith(['outlets-delete'], [$recorded, $voided, $unused]);

        foreach ([$recorded, $voided] as $outlet) {
            $this->withSession($this->recentlyConfirmedSession())->actingAs($admin)
                ->delete(route('settings.outlets.destroy', $outlet))
                ->assertSessionHas('error', self::REFUSAL);
            $this->assertModelExists($outlet);
        }
        $this->assertSame(2, OperatingExpense::count());

        // The same request deletes an outlet without expenses.
        $this->withSession($this->recentlyConfirmedSession())->actingAs($admin)
            ->delete(route('settings.outlets.destroy', $unused))
            ->assertSessionHas('success', 'Outlet berhasil dihapus.');
        $this->assertModelMissing($unused);

        Sanctum::actingAs($admin, ['*']);
        $this->withoutMiddleware(EnsureApiStepUp::class)
            ->deleteJson(route('api.settings.outlets.destroy', $voided))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['outlet' => self::REFUSAL]);
        $this->assertModelExists($voided);
    }
}
