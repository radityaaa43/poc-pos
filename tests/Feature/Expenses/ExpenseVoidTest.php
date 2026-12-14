<?php

namespace Tests\Feature\Expenses;

use App\Models\AuditLog;
use App\Models\OperatingExpense;
use App\Models\Outlet;
use App\Models\User;
use App\Services\OperatingExpenseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** REQ-013 AC-04, AC-05, AC-09: a recorded expense is voided once, with a reason, in the void's own period. */
class ExpenseVoidTest extends TestCase
{
    use MakesExpenses, RefreshDatabase;

    private Outlet $outlet;

    private User $voider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.timezone' => 'Asia/Jakarta']);
        // 31 December 17:30 UTC is already 1 January in Jakarta.
        Carbon::setTestNow('2026-12-31 17:30:00');

        $this->outlet = $this->makeOutlet('OUT-A');
        $this->voider = $this->userWith(['expenses-void'], [$this->outlet]);
    }

    private function postVoid(User $user, OperatingExpense $expense, string $reason = 'Salah input'): TestResponse
    {
        return $this->actingAs($user)->from(route('expenses.index'))->post(route('expenses.void', $expense), ['reason' => $reason]);
    }

    public function test_void_sets_the_fields_and_leaves_the_record_otherwise_unchanged(): void
    {
        $expense = $this->expense($this->outlet, 150000, '2027-01-01', ['note' => 'Gas 3 kg']);

        $this->postVoid($this->voider, $expense)->assertRedirect(route('expenses.index'))
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Biaya harian dibatalkan.');

        $expense->refresh();
        $this->assertSame(OperatingExpense::STATUS_VOIDED, $expense->status);
        $this->assertSame($this->voider->id, (int) $expense->getAttribute('voided_by'));
        $this->assertSame('2027-01-01', $expense->voided_on?->toDateString());
        $this->assertNotNull($expense->getAttribute('voided_at'));
        $this->assertSame('Salah input', $expense->getAttribute('void_reason'));
        $this->assertSame([150000, 'Gas 3 kg', '2027-01-01'], [$expense->amount, $expense->getAttribute('note'), $expense->expense_date->toDateString()]);
    }

    public function test_void_reverses_in_the_void_month(): void
    {
        $expense = $this->expense($this->outlet, 150000, '2026-12-10');
        $service = app(OperatingExpenseService::class);

        $this->postVoid($this->voider, $expense)->assertSessionHasNoErrors();

        // December keeps it; January, the month of the void, takes it back.
        $this->assertSame(150000, $service->netTotal([$this->outlet->id], '2026-12-01', '2026-12-31'));
        $this->assertSame(-150000, $service->netTotal([$this->outlet->id], '2027-01-01', '2027-01-31'));
        $this->assertSame(0, $service->netTotal([$this->outlet->id], null, null));

        // The old month still lists it, as voided.
        $december = $this->listPage($this->voider, ['month' => '2026-12']);
        $this->assertSame(['voided'], array_column($december['expenses']['data'], 'status'));
    }

    public function test_reason_is_required(): void
    {
        $expense = $this->expense($this->outlet, 100, '2027-01-01');

        foreach (['', '   ', str_repeat('x', 501)] as $reason) {
            $this->postVoid($this->voider, $expense, $reason)
                ->assertSessionHasErrors(['reason' => 'Alasan wajib diisi, maksimal 500 karakter.']);
        }

        $this->assertSame(OperatingExpense::STATUS_RECORDED, $expense->fresh()?->status);
        $this->postVoid($this->voider, $expense, str_repeat('x', 500))->assertSessionHasNoErrors();
    }

    public function test_second_void_is_refused(): void
    {
        $expense = $this->expense($this->outlet, 100, '2027-01-01');
        $second = $this->userWith(['expenses-void'], [$this->outlet]);
        $stale = OperatingExpense::findOrFail($expense->id);
        $service = app(OperatingExpenseService::class);

        $service->voidExpense($expense, $this->voider, 'Salah input');

        try {
            // The stale copy still says recorded: the locked row decides.
            $service->voidExpense($stale, $second, 'Dobel');
            $this->fail('A second void went through.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($this->voider->name, $e->errors()['expense'][0]);
        }

        $this->postVoid($second, $expense)->assertSessionHasErrors('expense');
        $this->assertSame('Salah input', $expense->fresh()?->getAttribute('void_reason'));
        $this->assertSame(1, AuditLog::where('event', 'operating_expense.voided')->count());
        $this->assertSame(0, $service->netTotal([$this->outlet->id], '2027-01-01', '2027-01-31'));
    }

    /** TC-4: the row lock comes first, so no plain read can fix an older snapshot before it. */
    public function test_void_locks_the_row_before_any_other_query(): void
    {
        $expense = $this->expense($this->outlet, 100, '2027-01-01');
        DB::enableQueryLog();

        app(OperatingExpenseService::class)->voidExpense($expense, $this->voider, 'Salah input');

        $first = DB::getQueryLog()[0]['query'];
        DB::disableQueryLog();
        $this->assertMatchesRegularExpression('/^select \* from [`"]operating_expenses[`"]/', $first);
        if (DB::getDriverName() === 'mysql') { // SQLite renders no lock clause
            $this->assertStringContainsString('for update', $first);
        }
    }

    public function test_void_audit(): void
    {
        $expense = $this->expense($this->outlet, 150000, '2026-12-10', ['category' => 'fuel', 'note' => 'rahasia warung']);

        $this->postVoid($this->voider, $expense)->assertSessionHasNoErrors();

        $audit = AuditLog::where('event', 'operating_expense.voided')->sole();
        $this->assertSame($this->voider->id, $audit->user_id);
        $this->assertSame('expenses', $audit->module);
        $this->assertEquals([
            'outlet_id' => $this->outlet->id,
            'category' => 'fuel',
            'expense_date' => '2026-12-10',
            'amount' => 150000,
            'reason' => 'Salah input',
            'voided_on' => '2027-01-01',
        ], $audit->meta);
        $this->assertStringNotContainsString('rahasia warung', (string) json_encode($audit->getAttributes()));
    }

    public function test_void_needs_the_permission(): void
    {
        $recorder = $this->userWith(['expenses-record'], [$this->outlet]);
        $expense = $this->expense($this->outlet, 100, '2027-01-01');

        $this->postVoid($recorder, $expense)->assertForbidden();

        $this->assertSame(OperatingExpense::STATUS_RECORDED, $expense->fresh()?->status);
    }

    public function test_cannot_void_other_outlet(): void
    {
        $other = $this->expense($this->makeOutlet('OUT-B'), 100, '2027-01-01');
        // A deactivated outlet is no longer accessible, like on every other outlet page.
        $closed = $this->makeOutlet('OUT-C', false);
        $this->voider->outlets()->attach($closed->id, ['is_default' => false]);
        $old = $this->expense($closed, 100, '2027-01-01');

        foreach ([$other, $old] as $expense) {
            $this->postVoid($this->voider, $expense)->assertForbidden();
            $this->assertSame(OperatingExpense::STATUS_RECORDED, $expense->fresh()?->status);
        }
    }
}
