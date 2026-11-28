<?php

namespace Tests\Feature\PricingCrm;

use App\Models\Outlet;
use App\Models\Receivable;
use App\Models\ReceivablePayment;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ReceivableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// REQ-007 "Piutang macet": the overdue total at each month end, measured as it stood then.
class OverdueTrendTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-15 10:00:00');
        $outlet = Outlet::create(['code' => 'OUT', 'name' => 'Outlet']);
        $this->warehouse = Warehouse::create(['code' => 'WH', 'name' => 'Gudang', 'type' => 'branch', 'is_active' => true, 'sort_order' => 0, 'outlet_id' => $outlet->id]);
        $this->cashier = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function credit(int $total, string $dueDate, ?string $createdAt = null): Receivable
    {
        $transaction = Transaction::create([
            'cashier_id' => $this->cashier->id, 'warehouse_id' => $this->warehouse->id, 'invoice' => 'TRX-'.uniqid(), 'cash' => 0, 'change' => 0,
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

    private function month(string $month): array
    {
        return collect(app(ReceivableService::class)->overdueTrend(collect([$this->warehouse->id])))
            ->firstWhere('month', $month);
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
        $trend = app(ReceivableService::class)->overdueTrend(collect([$this->warehouse->id]));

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

        $this->assertSame('2026-06', app(ReceivableService::class)->overdueTrend(collect([$this->warehouse->id]))[11]['month']);
    }
}
