<?php

namespace Tests\Feature\Receivables;

use App\Models\Outlet;
use App\Models\Receivable;
use App\Models\ReceivablePayment;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OutletAccessService;
use App\Services\ReceivableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// REQ-007 "Piutang macet": the overdue total at each month end, measured as it stood then.
class OverdueTrendTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    private Outlet $outlet;

    private User $cashier;

    private User $agent;

    private string $originalTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-15 10:00:00');
        $this->originalTimezone = config('app.timezone');

        $this->outlet = Outlet::create(['code' => 'OUT', 'name' => 'Outlet']);
        $this->warehouse = Warehouse::create(['code' => 'WH', 'name' => 'Gudang', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0, 'outlet_id' => $this->outlet->id]);
        $this->cashier = User::factory()->create();

        $permission = Permission::firstOrCreate(['name' => 'receivables-access', 'guard_name' => 'web']);
        $this->agent = User::factory()->create();
        $this->agent->markEmailAsVerified();
        $this->agent->outlets()->attach($this->outlet->id, ['is_default' => true]);
        $this->agent->givePermissionTo($permission);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        config(['app.timezone' => $this->originalTimezone]);
        date_default_timezone_set($this->originalTimezone);
        parent::tearDown();
    }

    private function credit(int $total, string $dueDate, ?string $createdAt = null, ?Warehouse $warehouse = null): Receivable
    {
        $warehouse ??= $this->warehouse;
        $transaction = Transaction::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $warehouse->id, 'invoice' => 'TRX-'.uniqid(), 'cash' => 0, 'change' => 0,
            'discount' => 0, 'shipping_cost' => 0, 'grand_total' => $total,
            'payment_method' => 'pay_later', 'payment_status' => 'pending', 'is_pay_later' => true,
        ]);
        $receivable = Receivable::create([
            'transaction_id' => $transaction->id, 'invoice' => $transaction->invoice,
            'due_date' => $dueDate, 'total' => $total, 'paid' => 0, 'status' => 'unpaid',
        ]);
        $receivable->timestamps = false;
        $receivable->forceFill(['created_at' => $createdAt ?? $dueDate])->save();

        return $receivable;
    }

    private function pay(Receivable $receivable, string $paidAt, int $amount): void
    {
        ReceivablePayment::create([
            'receivable_id' => $receivable->id, 'paid_at' => $paidAt, 'amount' => $amount, 'method' => 'transfer',
        ]);
        $receivable->timestamps = false;
        $receivable->forceFill(['paid' => $receivable->paid + $amount])->save();
    }

    private function month(string $month): array
    {
        return collect(app(ReceivableService::class)->overdueTrend(collect([$this->warehouse->id])))
            ->firstWhere('month', $month);
    }

    private function trend($warehouseIds = null): array
    {
        return app(ReceivableService::class)->overdueTrend(
            $warehouseIds === null ? collect([$this->warehouse->id]) : collect($warehouseIds)
        );
    }

    public function test_due_today_is_not_overdue_but_due_yesterday_is(): void
    {
        $this->credit(1000, '2026-06-15'); // due today
        $this->credit(2000, '2026-06-14'); // due yesterday

        $june = $this->month('2026-06');

        $this->assertSame(2000, $june['overdue']);
        $this->assertSame(1, $june['count']);
    }

    public function test_a_payment_after_the_month_end_does_not_reduce_the_past_month(): void
    {
        $receivable = $this->credit(1000, '2026-05-01');
        ReceivablePayment::create(['receivable_id' => $receivable->id, 'paid_at' => '2026-06-10', 'amount' => 1000, 'method' => 'transfer']);
        $receivable->timestamps = false;
        $receivable->forceFill(['paid' => 1000])->save(); // the payment above, as the app records it

        $may = $this->month('2026-05');
        $june = $this->month('2026-06');

        $this->assertSame(1000, $may['overdue']); // still owed at May end
        $this->assertSame(0, $june['overdue']);   // paid before the June snapshot
    }

    public function test_a_receivable_created_after_the_month_end_is_not_counted_then(): void
    {
        $this->credit(5000, '2026-04-01', createdAt: '2026-06-01');

        $this->assertSame(0, $this->month('2026-04')['overdue']);
        $this->assertSame(5000, $this->month('2026-06')['overdue']);
    }

    public function test_twelve_months_oldest_first_ending_with_today(): void
    {
        $trend = $this->trend();

        $this->assertCount(12, $trend);
        $this->assertSame('2025-07', $trend[0]['month']);
        $this->assertSame('2026-06', $trend[11]['month']);
        $this->assertSame('2025-07-31', $trend[0]['as_of']);
        $this->assertSame('2026-06-15', $trend[11]['as_of']); // today, not the month end
    }

    public function test_the_current_month_equals_the_overdue_aging_buckets(): void
    {
        foreach ([5, 20, 40, 70, 100] as $i => $daysLate) {
            $this->credit(1000 * ($i + 1), now()->subDays($daysLate)->toDateString());
        }
        $this->credit(9000, now()->addDays(3)->toDateString()); // not yet due: no bucket

        $buckets = app(ReceivableService::class)->getAgingSummary(collect([$this->warehouse->id]))
            ->whereIn('bucket', ['0-30', '31-60', '61-90', '90+'])
            ->sum('remaining');

        $this->assertSame((int) $buckets, $this->month('2026-06')['overdue']);
    }

    public function test_another_outlets_receivables_are_not_counted(): void
    {
        $this->credit(1000, now()->subDay()->toDateString());
        $other = Outlet::create(['code' => 'OUT2', 'name' => 'Outlet Dua']);
        $otherWarehouse = Warehouse::create(['code' => 'WH2', 'name' => 'Gudang Dua', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0, 'outlet_id' => $other->id]);
        $sale = Transaction::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $otherWarehouse->id, 'invoice' => 'TRX-OTHER', 'cash' => 0, 'change' => 0,
            'discount' => 0, 'shipping_cost' => 0, 'grand_total' => 7000,
            'payment_method' => 'pay_later', 'payment_status' => 'pending', 'is_pay_later' => true,
        ]);
        Receivable::create([
            'transaction_id' => $sale->id, 'invoice' => $sale->invoice,
            'due_date' => now()->subDay()->toDateString(), 'total' => 7000, 'paid' => 0, 'status' => 'unpaid',
        ]);

        $this->assertSame(1000, $this->month('2026-06')['overdue']);
    }

    public function test_the_query_count_does_not_grow_with_the_receivables(): void
    {
        $service = app(ReceivableService::class);
        $count = function () use ($service): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $service->overdueTrend(collect([$this->warehouse->id]));
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $one = $count();
        for ($i = 0; $i < 50; $i++) {
            $this->credit(1000, now()->subDays($i + 1)->toDateString());
        }
        $this->assertSame($one, $count());
    }

    public function test_the_month_boundary_follows_the_app_timezone(): void
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
        Carbon::setTestNow(Carbon::parse('2026-06-30 23:30:00', 'Asia/Jakarta'));

        $this->assertSame('2026-06', $this->trend()[11]['month']);
    }

    // Plan §8 row 2: a payment dated on the month's own as-of day counts as paid for that month.
    public function test_a_payment_on_the_last_day_counts_as_paid(): void
    {
        $receivable = $this->credit(1000, '2026-05-01');
        $this->pay($receivable, '2026-05-31', 1000); // May's own as-of day

        $this->assertSame(0, $this->month('2026-05')['overdue']);
        $this->assertSame(0, $this->month('2026-06')['overdue']);
    }

    // Plan §8 row 5: a receivable with no due date is never overdue (the page excludes it too).
    public function test_a_receivable_without_a_due_date_is_never_overdue(): void
    {
        $receivable = $this->credit(1000, '2026-05-01');
        $receivable->timestamps = false;
        $receivable->forceFill(['due_date' => null])->save();

        $trend = collect($this->trend());

        $this->assertSame(0, $trend->sum('overdue'));
        $this->assertSame(0, $trend->sum('count'));
    }

    // Plan §8 row 7: a payment dated after today is treated as paid already (never added back), like the page.
    public function test_a_future_dated_payment_is_not_added_back(): void
    {
        $receivable = $this->credit(1000, '2026-05-01');
        $this->pay($receivable, '2026-06-20', 1000); // after today (2026-06-15): not added back

        $this->assertSame(0, $this->month('2026-05')['overdue']);
        $this->assertSame(0, $this->month('2026-06')['overdue']);
    }

    // Plan §8 row 8: a sales return lowers the bill in place; the past month is restated, not frozen.
    public function test_a_later_return_restates_past_months(): void
    {
        $receivable = $this->credit(1000, '2026-05-01');
        $this->assertSame(1000, $this->month('2026-05')['overdue']);

        $receivable->timestamps = false;
        $receivable->forceFill(['total' => 600])->save(); // the return lowers the bill

        $this->assertSame(600, $this->month('2026-05')['overdue']);
    }

    // Plan §8 row 9: each month is whole rupiah, a positive int, whatever the engine returns.
    public function test_amounts_are_whole_rupiah_integers(): void
    {
        $receivable = $this->credit(100000, '2026-05-01');
        $receivable->timestamps = false;
        $receivable->forceFill(['total' => 100000.50])->save();

        $overdue = $this->month('2026-05')['overdue'];

        $this->assertIsInt($overdue);
        $this->assertSame(100001, $overdue); // round(100000.50) in whole rupiah
    }

    // Plan §8 row 10: another outlet's id is refused with a 422, never silently scoped.
    public function test_a_foreign_outlet_id_is_refused(): void
    {
        $foreign = Outlet::create(['code' => 'FOR', 'name' => 'Outlet Lain']);
        Warehouse::create(['code' => 'WH-FOR', 'name' => 'Gudang Lain', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0, 'outlet_id' => $foreign->id]);

        $this->actingAs($this->agent)
            ->getJson('/dashboard/aging?outlet_id='.$foreign->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors('outlet_id');
    }

    // Plan §8 row 11: the props hold only month/as_of/overdue/count and the outlet id/name — no personal data.
    public function test_the_trend_holds_only_the_users_outlets_and_no_personal_data(): void
    {
        $this->credit(1000, '2026-05-01');

        $this->actingAs($this->agent)->get('/dashboard/aging')->assertInertia(fn ($page) => $page
            ->has('overdueTrend', 12)
            ->where('overdueTrend.0', fn ($row) => array_keys($row->toArray()) === ['month', 'as_of', 'overdue', 'count'])
            ->has('overdueTrendOutlets', 1)
            ->where('overdueTrendOutlets.0', fn ($outlet) => array_keys($outlet->toArray()) === ['id', 'name']));
    }

    // Plan §8 row 12: all accessible outlets equal the sum of each outlet's figure.
    public function test_all_outlets_equals_the_sum_of_the_outlets(): void
    {
        $this->credit(1000, '2026-05-01');
        $other = Outlet::create(['code' => 'OUTB', 'name' => 'Outlet B']);
        $otherWarehouse = Warehouse::create(['code' => 'WH-B', 'name' => 'Gudang B', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0, 'outlet_id' => $other->id]);
        $this->credit(2000, '2026-05-01', warehouse: $otherWarehouse);
        $this->agent->outlets()->attach($other->id, ['is_default' => false]);

        $service = app(ReceivableService::class);
        $sum = $service->overdueTrend(collect([$this->warehouse->id]))[11]['overdue']
            + $service->overdueTrend(collect([$otherWarehouse->id]))[11]['overdue'];
        $this->assertSame(3000, $sum);

        $this->actingAs($this->agent)->get('/dashboard/aging')->assertInertia(
            fn ($page) => $page->where('overdueTrend.11.overdue', $sum)
        );
    }

    // Plan §8 row 13: a user with no active warehouses sees twelve zero months, no error.
    public function test_a_user_with_no_warehouses_sees_zeros(): void
    {
        $this->warehouse->update(['is_active' => false]);
        $warehouseIds = app(OutletAccessService::class)->warehousesFor($this->agent)->pluck('id');

        $trend = app(ReceivableService::class)->overdueTrend($warehouseIds);

        $this->assertCount(12, $trend);
        $this->assertSame([0], collect($trend)->pluck('overdue')->unique()->values()->all());
        $this->assertSame([0], collect($trend)->pluck('count')->unique()->values()->all());
    }

    // Plan §8 row 14: no receivables at all gives twelve zero months (the empty state).
    public function test_no_receivables_gives_twelve_zero_months(): void
    {
        $trend = $this->trend();

        $this->assertCount(12, $trend);
        $this->assertSame([0], collect($trend)->pluck('overdue')->unique()->values()->all());
        $this->assertSame([0], collect($trend)->pluck('count')->unique()->values()->all());
    }

    // Plan §8 row 15: twelve months ending this month, crossing a year boundary, real month lengths.
    public function test_the_twelve_months_cross_a_year_boundary(): void
    {
        Carbon::setTestNow('2026-01-15 10:00:00');

        $trend = $this->trend();

        $this->assertSame('2025-02', $trend[0]['month']);
        $this->assertSame('2025-02-28', $trend[0]['as_of']); // February, non-leap
        $this->assertSame('2026-01', $trend[11]['month']);
        $this->assertSame('2026-01-15', $trend[11]['as_of']);
    }

    // Plan §8 row 17: without the receivables-access permission the route answers 403.
    public function test_the_trend_needs_receivables_access(): void
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        $user->outlets()->attach($this->outlet->id, ['is_default' => true]);

        $this->actingAs($user)->get('/dashboard/aging')->assertStatus(403);
    }

    // Plan §8 row 18: with one active outlet an orphan receivable joins, like the aging page.
    public function test_orphan_receivables_follow_the_aging_pages_single_outlet_rule(): void
    {
        Receivable::create([
            'invoice' => 'ORPHAN-1', 'due_date' => '2026-05-01', 'total' => 1234, 'paid' => 0, 'status' => 'unpaid',
        ])->forceFill(['created_at' => '2026-05-01 08:00:00'])->save();

        $this->assertSame(1234, $this->month('2026-05')['overdue']);
    }
}
