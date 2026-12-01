<?php

namespace Tests\Feature\Expenses;

use App\Models\AuditLog;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\OperatingExpense;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ShiftCashMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OperatingExpenseService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ExpenseRecordTest extends TestCase
{
    use MakesExpenses, RefreshDatabase;

    private Outlet $outlet;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // 15 December 2026 in Jakarta: a record may be dated 1 November to 15 December.
        config(['app.timezone' => 'Asia/Jakarta']);
        Carbon::setTestNow('2026-12-15 03:00:00');

        $this->outlet = $this->makeOutlet('OUT-A');
        $this->user = $this->userWith(['expenses-record'], [$this->outlet]);
    }

    private function input(array $overrides = []): array
    {
        return [
            'outlet_id' => $this->outlet->id,
            'expense_date' => '2026-12-15',
            'category' => 'utilities',
            'amount' => 150000,
            'note' => null,
            'client_key' => (string) Str::uuid(),
            ...$overrides,
        ];
    }

    /** @return array<string, array{string, mixed, string}> field, bad value, message key */
    public static function invalidInput(): array
    {
        return [
            'future date' => ['expense_date', '2026-12-16', 'date_invalid'],
            'before the 1st of last month' => ['expense_date', '2026-10-31', 'date_invalid'],
            'amount zero' => ['amount', 0, 'amount_invalid'],
            'negative amount' => ['amount', -1, 'amount_invalid'],
            'amount above the limit' => ['amount', 1_000_000_001, 'amount_invalid'],
            'decimal amount' => ['amount', 1.5, 'amount_invalid'],
            'unknown category' => ['category', 'rent', 'category_invalid'],
            'note of 256 characters' => ['note', str_repeat('a', 256), 'note_invalid'],
            'outlet of someone else' => ['outlet_id', 'other', 'outlet_invalid'],
            'inactive outlet' => ['outlet_id', 'inactive', 'outlet_invalid'],
            'missing outlet' => ['outlet_id', 999999, 'outlet_invalid'],
            'missing client key' => ['client_key', null, 'key_invalid'],
            'client key that is no uuid' => ['client_key', 'abc', 'key_invalid'],
        ];
    }

    #[DataProvider('invalidInput')]
    public function test_rejects_invalid_input(string $field, mixed $value, string $message): void
    {
        if ($value === 'other') {
            $value = $this->makeOutlet('OUT-B')->id;
        } elseif ($value === 'inactive') {
            // The user is attached to it, so only its being closed refuses it.
            $value = $this->makeOutlet('OUT-C', active: false)->id;
            $this->user->outlets()->attach($value);
        }

        $this->postExpense($this->user, $this->input([$field => $value]))
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHasErrors([$field => __("messages.expense.$message", [], 'id')]);

        $this->assertSame(0, OperatingExpense::count());
    }

    public function test_accepts_the_window_edges_and_the_limits(): void
    {
        $edges = [
            ['expense_date' => '2026-11-01', 'amount' => 1, 'note' => null],
            ['expense_date' => '2026-12-15', 'amount' => 1_000_000_000, 'note' => str_repeat('a', 255)],
        ];

        foreach ($edges as $edge) {
            $this->postExpense($this->user, $this->input($edge))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('success', __('messages.expense.recorded', [], 'id'));

            $this->assertDatabaseHas('operating_expenses', [
                ...$edge, 'outlet_id' => $this->outlet->id, 'status' => 'recorded', 'created_by' => $this->user->id,
            ]);
        }
    }

    public function test_same_client_key_stores_one(): void
    {
        $input = $this->input();

        // A double tap: the second post answers like the first and writes nothing.
        foreach ([$input, [...$input, 'amount' => 999]] as $post) {
            $this->postExpense($this->user, $post)->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $this->assertSame([150000], OperatingExpense::pluck('amount')->all());
        $this->assertSame(1, AuditLog::where('event', 'operating_expense.recorded')->count());

        // Two at once: the other request's row lands after the first look and before the insert.
        $input = $this->input();
        $winner = null;
        DB::connection()->beforeStartingTransaction(function () use (&$winner, $input): void {
            $winner ??= $this->expense($this->outlet, 1000, '2026-12-15', ['client_key' => $input['client_key'], 'created_by' => $this->user->id]);
        });

        $this->assertTrue(app(OperatingExpenseService::class)->record($input, $this->user)->is($winner));
        $this->assertSame(1, OperatingExpense::where('client_key', $input['client_key'])->count());
    }

    public function test_a_key_of_another_user_or_outlet_is_refused(): void
    {
        $other = $this->makeOutlet('OUT-B');
        $this->user->outlets()->attach($other->id, ['is_default' => false]);
        $colleague = $this->userWith(['expenses-record'], [$this->outlet]);
        $input = $this->input();
        $this->postExpense($this->user, $input)->assertSessionHas('success');

        // Neither gets the first record back as if theirs had been saved.
        $this->postExpense($colleague, $input)->assertSessionHasErrors('client_key');
        $this->postExpense($this->user, [...$input, 'outlet_id' => $other->id])->assertSessionHasErrors('client_key');

        $this->assertSame(1, OperatingExpense::count());
    }

    public function test_record_touches_no_stock_shift_or_cash(): void
    {
        $warehouse = Warehouse::create([
            'code' => 'WH-A', 'name' => 'Gudang A', 'type' => 'branch', 'is_active' => true, 'sort_order' => 1,
            'outlet_id' => $this->outlet->id,
        ]);
        $product = Product::create([
            'title' => 'Gas', 'sku' => 'GAS', 'barcode' => 'GAS', 'buy_price' => 100, 'sell_price' => 0,
            'stock' => 5, 'image' => 'x.jpg', 'description' => 'x', 'tax_rate' => 0,
            'category_id' => Category::create(['name' => 'Bahan', 'description' => 'x', 'image' => 'x.jpg'])->id,
        ]);
        $product->warehouses()->attach($warehouse->id, ['stock' => 5]);
        $shift = CashierShift::create([
            'user_id' => $this->user->id, 'warehouse_id' => $warehouse->id, 'opened_by' => $this->user->id,
            'opened_at' => now(), 'status' => 'open',
        ]);
        ShiftCashMovement::create(['cashier_shift_id' => $shift->id, 'type' => 'in', 'amount' => 5000, 'user_id' => $this->user->id]);

        $snapshot = fn (): array => collect(['products', 'product_warehouse', 'stock_mutations', 'cashier_shifts', 'shift_cash_movements'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
        $before = $snapshot();

        $this->postExpense($this->user, $this->input(['category' => 'fuel']))->assertSessionHasNoErrors();

        $this->assertSame(1, OperatingExpense::count());
        $this->assertSame($before, $snapshot());
    }

    public function test_permission_gates(): void
    {
        $voider = $this->userWith(['expenses-void'], [$this->outlet]);
        $nobody = $this->userWith([], [$this->outlet]);

        $this->actingAs($this->user)->get(route('expenses.index'))->assertOk();
        $this->postExpense($this->user, $this->input())->assertSessionHas('success');

        // Void only: reads the list, records nothing.
        $this->actingAs($voider)->get(route('expenses.index'))->assertOk();
        $this->postExpense($voider, $this->input())->assertForbidden();

        $this->actingAs($nobody)->get(route('expenses.index'))->assertForbidden();
        $this->postExpense($nobody, $this->input())->assertForbidden();

        $this->assertSame(1, OperatingExpense::count());

        // The seeded roles: the manager gets both, the cashier neither.
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $manager = Role::findByName('manager');
        $this->assertTrue($manager->hasPermissionTo('expenses-record'));
        $this->assertTrue($manager->hasPermissionTo('expenses-void'));
        $this->assertFalse(Role::findByName('cashier')->hasAnyPermission(['expenses-record', 'expenses-void']));
    }

    public function test_other_outlet_is_refused_and_invisible(): void
    {
        $other = $this->makeOutlet('OUT-B');
        $this->expense($other, 999, '2026-12-10');

        $this->postExpense($this->user, $this->input(['outlet_id' => $other->id]))->assertSessionHasErrors('outlet_id');
        $this->assertSame(1, OperatingExpense::count());

        // Asking for it in the address falls back to the user's own outlet.
        $page = $this->listPage($this->user, ['outlet_id' => $other->id]);
        $this->assertSame($this->outlet->id, $page['outletId']);
        $this->assertSame([$this->outlet->id], array_column($page['outlets'], 'id'));
        $this->assertSame([], $page['expenses']['data']);
        $this->assertSame(0, $page['total']);
    }

    public function test_audit_has_no_free_note(): void
    {
        $this->postExpense($this->user, $this->input(['note' => 'private-note-7f3a']))->assertSessionHasNoErrors();

        $expense = OperatingExpense::sole();
        $this->assertSame('private-note-7f3a', $expense->note);

        $log = AuditLog::where('event', 'operating_expense.recorded')->sole();
        $this->assertSame($this->user->id, (int) $log->user_id);
        $this->assertSame('expenses', $log->module);
        $this->assertSame($expense->getMorphClass(), $log->auditable_type);
        $this->assertSame($expense->id, (int) $log->auditable_id);
        // assertEquals: MySQL's JSON column reorders the keys.
        $this->assertEquals(
            ['outlet_id' => $this->outlet->id, 'category' => 'utilities', 'expense_date' => '2026-12-15', 'amount' => 150000],
            $log->meta,
        );
        $this->assertStringNotContainsString('private-note-7f3a', json_encode($log->getAttributes()));
    }

    public function test_record_cannot_be_edited_or_deleted(): void
    {
        $expense = $this->expense($this->outlet, 100, '2026-12-10');

        foreach (['put', 'patch', 'delete'] as $method) {
            // The list address answers GET and POST only (405); a single record has no address at all (404).
            $this->actingAs($this->user)->{$method}('/dashboard/expenses', ['amount' => 1])->assertStatus(405);
            $this->actingAs($this->user)->{$method}("/dashboard/expenses/{$expense->id}", ['amount' => 1])->assertNotFound();
        }

        $this->assertSame(100, $expense->fresh()?->amount);
    }
}
