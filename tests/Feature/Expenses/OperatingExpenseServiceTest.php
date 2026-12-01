<?php

namespace Tests\Feature\Expenses;

use App\Models\OperatingExpense;
use App\Services\OperatingExpenseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperatingExpenseServiceTest extends TestCase
{
    use MakesExpenses, RefreshDatabase;

    public function test_today_follows_the_app_timezone(): void
    {
        $service = app(OperatingExpenseService::class);
        // 00:30 on 1 December in Jakarta is still 30 November in UTC.
        Carbon::setTestNow('2026-11-30 17:30:00');

        config(['app.timezone' => 'Asia/Jakarta']);
        $this->assertSame(['2026-12-01', '2026-11-01'], [$service->today(), $service->minDate()]);

        config(['app.timezone' => 'UTC']);
        $this->assertSame(['2026-11-30', '2026-10-01'], [$service->today(), $service->minDate()]);

        // A 31st must not skip over the shorter month before it.
        Carbon::setTestNow('2027-03-31 03:00:00');
        $this->assertSame('2027-02-01', $service->minDate());
    }

    public function test_amount_upper_bound(): void
    {
        $service = app(OperatingExpenseService::class);
        $outlet = $this->makeOutlet('OUT-A');
        $user = $this->userWith([]);

        foreach (range(1, 3) as $ignored) {
            $service->record([
                'outlet_id' => $outlet->id,
                'category' => 'other',
                'expense_date' => '2026-12-15',
                'amount' => OperatingExpense::MAX_AMOUNT,
                'client_key' => (string) Str::uuid(),
            ], $user);
        }

        // Three of them pass a signed 32-bit total.
        $this->assertSame(3_000_000_000, $service->netTotal([$outlet->id], null, null));
    }

    public function test_net_total_reverses_in_the_void_month(): void
    {
        $service = app(OperatingExpenseService::class);
        $outlet = $this->makeOutlet('OUT-A');
        $this->expense($outlet, 500, '2026-11-20', $this->voidedOn('2026-12-02'));
        $this->expense($outlet, 100, '2026-12-03');
        $this->expense($this->makeOutlet('OUT-B'), 999, '2026-12-03');

        $net = fn (?string $from, ?string $to): int => $service->netTotal([$outlet->id], $from, $to);

        $this->assertSame(500, $net('2026-11-01', '2026-11-30'));
        $this->assertSame(-400, $net('2026-12-01', '2026-12-31'));
        $this->assertSame(500, $net(null, '2026-11-30'));
        $this->assertSame(-400, $net('2026-12-01', null));
        $this->assertSame(100, $net(null, null));
        $this->assertSame(0, $service->netTotal([], null, null));
    }
}
