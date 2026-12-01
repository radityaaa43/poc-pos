<?php

namespace Tests\Feature\Expenses;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ExpenseListTest extends TestCase
{
    use MakesExpenses, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.timezone' => 'Asia/Jakarta']);
        Carbon::setTestNow('2026-12-15 03:00:00');
    }

    /** @return array<int, int> the listed record ids, in page order */
    private function ids(array $page): array
    {
        return array_column($page['expenses']['data'], 'id');
    }

    public function test_total_filters_and_outlet_picker(): void
    {
        [$a, $b] = [$this->makeOutlet('OUT-A'), $this->makeOutlet('OUT-B')];
        $this->makeOutlet('OUT-C');
        $user = $this->userWith(['expenses-record'], [$a, $b]);

        $first = $this->expense($a, 100, '2026-12-01', ['created_by' => $user->id]);
        $fuel = $this->expense($a, 2000, '2026-12-10', ['category' => 'fuel']);
        $cancelled = $this->expense($a, 40, '2026-12-05', $this->voidedOn('2026-12-06'));
        $older = $this->expense($a, 500, '2026-11-20', [...$this->voidedOn('2026-12-02'), 'voided_by' => $user->id]);
        $november = $this->expense($a, 7, '2026-11-30');
        $elsewhere = $this->expense($b, 999, '2026-12-10');

        $page = $this->listPage($user);
        // 100 + 2000 + 40 dated in December, minus the 40 and the 500 cancelled in December.
        $this->assertSame(1600, $page['total']);
        $this->assertSame([$fuel->id, $cancelled->id, $first->id, $older->id], $this->ids($page));
        $this->assertEquals(
            [['id' => $a->id, 'name' => 'Outlet OUT-A'], ['id' => $b->id, 'name' => 'Outlet OUT-B']],
            $page['outlets'],
        );
        $this->assertSame(
            [$a->id, '2026-12', '2026-12-15', '2026-11-01'],
            [$page['outletId'], $page['month'], $page['today'], $page['minDate']],
        );
        [, , $firstRow, $olderRow] = $page['expenses']['data'];
        $this->assertSame($user->name, $firstRow['creator']['name']);
        $this->assertSame($user->name, $olderRow['voider']['name']);
        $this->assertSame(['2026-11-20', '2026-12-02'], [$olderRow['expense_date'], $olderRow['voided_on']]);

        // The filters narrow the rows and never Total bulan.
        $byCategory = $this->listPage($user, ['category' => 'fuel']);
        $this->assertSame([$fuel->id], $this->ids($byCategory));
        $this->assertSame(1600, $byCategory['total']);
        $byStatus = $this->listPage($user, ['status' => 'voided']);
        $this->assertSame([$cancelled->id, $older->id], $this->ids($byStatus));
        $this->assertSame(1600, $byStatus['total']);

        $previous = $this->listPage($user, ['month' => '2026-11']);
        $this->assertSame([$november->id, $older->id], $this->ids($previous));
        $this->assertSame(507, $previous['total']);

        $second = $this->listPage($user, ['outlet_id' => $b->id]);
        $this->assertSame([$elsewhere->id], $this->ids($second));
        $this->assertSame(999, $second['total']);

        // A hand-typed address falls back instead of failing.
        $junk = $this->listPage($user, ['category' => 'rent', 'status' => 'x', 'month' => ['1']]);
        $this->assertSame(['category' => null, 'status' => null], $junk['filters']);
        $this->assertSame('2026-12', $junk['month']);
        $this->assertCount(4, $junk['expenses']['data']);
    }

    public function test_month_boundary(): void
    {
        $outlet = $this->makeOutlet('OUT-A');
        $user = $this->userWith(['expenses-record'], [$outlet]);

        $this->expense($outlet, 1, '2026-10-31');
        $first = $this->expense($outlet, 10, '2026-11-01');
        $last = $this->expense($outlet, 20, '2026-11-30');
        $cancelled = $this->expense($outlet, 5, '2026-10-15', $this->voidedOn('2026-11-30'));
        $next = $this->expense($outlet, 200, '2026-12-01');

        $november = $this->listPage($user, ['month' => '2026-11']);
        $this->assertSame([$last->id, $first->id, $cancelled->id], $this->ids($november));
        $this->assertSame(25, $november['total']);

        $december = $this->listPage($user, ['month' => '2026-12']);
        $this->assertSame([$next->id], $this->ids($december));
        $this->assertSame(200, $december['total']);
    }
}
