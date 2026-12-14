<?php

namespace Tests\Feature\Reports;

use App\Models\AuditLog;
use App\Models\DineArea;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// #709 / REQ-014 success metrics: sold-out marks per outlet and QR orders rejected as sold out.
class MenuSoldOutReportTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // Noon WIB on 15 June; the app stores wall-clock UTC, like CI.
        Carbon::setTestNow('2026-06-15 05:00:00');
        Permission::firstOrCreate(['name' => 'reports-access', 'guard_name' => 'web']);
        $this->outlet = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true]);
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('reports-access');
        $this->user->outlets()->attach($this->outlet->id, ['is_default' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // BR-2: marked, cleared and marked again the same day is two marks.
    public function test_each_mark_counts(): void
    {
        $this->mark(1, 'Nasi', '2026-06-10 03:00:00');
        $this->mark(1, 'Nasi', '2026-06-10 04:00:00');
        $this->audit('menu.sold_out_cleared', 1, 'Nasi', '2026-06-10 03:30:00', $this->outlet);

        $usage = $this->page()['usage'];

        $this->assertSame(['marks' => 2, 'top' => [['menu' => 'Nasi', 'marks' => 2]]], $usage);
    }

    public function test_other_outlet_marks_not_counted(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $this->mark(1, 'Nasi', '2026-06-10 03:00:00', $other);

        $this->assertSame(['marks' => 0, 'top' => []], $this->page()['usage']);
        $this->assertSame(['state' => 'never'], $this->page()['rejections']);
    }

    // BR-2: five menus, most marks first, ties by name; the newest audit name stands, product or no product.
    public function test_top_five_order_and_deleted_menu(): void
    {
        foreach ([[1, 'Teh', 3], [2, 'es campur', 2], [3, 'Bakso', 2], [4, 'Ayam', 1], [5, 'Sate', 1], [6, 'Soto', 1]] as [$id, $name, $times]) {
            for ($i = 0; $i < $times; $i++) {
                $this->mark($id, $name, '2026-06-10 03:00:00');
            }
        }
        // Menu 3 was renamed; none of these ids exists in `products`.
        $this->mark(3, 'Bakso urat', '2026-06-11 03:00:00');

        $usage = $this->page()['usage'];

        $this->assertSame(11, $usage['marks']);
        $this->assertSame(
            [['Bakso urat', 3], ['Teh', 3], ['es campur', 2], ['Ayam', 1], ['Sate', 1]],
            array_map(fn (array $row) => [$row['menu'], $row['marks']], $usage['top']),
        );
    }

    // TC-4: the month is WIB.
    public function test_month_is_wib(): void
    {
        $this->mark(1, 'Mei akhir', '2026-05-31 16:30:00'); // 31 May 23:30 WIB
        $this->mark(2, 'Juni awal', '2026-05-31 17:10:00'); // 1 June 00:10 WIB

        $this->assertSame('Mei akhir', $this->page('2026-05')['usage']['top'][0]['menu']);
        $this->assertSame(1, $this->page('2026-05')['usage']['marks']);
        $this->assertSame([['menu' => 'Juni awal', 'marks' => 1]], $this->page('2026-06')['usage']['top']);
    }

    public function test_default_month_is_this_month_in_wib(): void
    {
        Carbon::setTestNow('2026-06-30 18:00:00'); // 1 July 01:00 WIB

        $this->assertSame('2026-07', $this->page()['filters']['month']);
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> */
    public static function rejections(): array
    {
        return [
            'Stok habis' => ['rejected', '[Penolakan: Stok habis]', 1],
            'upper case' => ['rejected', '[Penolakan: HABIS]', 1],
            'inside a sentence' => ['rejected', "tanpa sambal\n[Penolakan: menu habis ya]", 1],
            'no reason' => ['rejected', '[Penolakan: ]', 0],
            'no reason, guest wrote habis' => ['rejected', "kalau habis bilang\n[Penolakan: ]", 0],
            'other reason, guest wrote habis' => ['rejected', "kalau habis bilang\n[Penolakan: meja penuh]", 0],
            'guest note imitating the marker' => ['rejected', "[Penolakan: habis]\n[Penolakan: meja penuh]", 0],
            'note only' => ['rejected', 'habis', 0],
            'accepted' => ['accepted', '[Penolakan: habis]', 0],
            'submitted' => ['submitted', '[Penolakan: habis]', 0],
            'cancelled' => ['cancelled', '[Penolakan: habis]', 0],
        ];
    }

    // BR-3, TC-3.
    #[DataProvider('rejections')]
    public function test_reason_rule(string $status, string $notes, int $counted): void
    {
        $this->mark(1, 'Nasi', '2026-06-10 03:00:00');
        $this->order($this->table($this->outlet), $status, $notes, '2026-06-11 03:00:00');

        $this->assertSame($counted, $this->page()['rejections']['after']);
    }

    public function test_never_marked(): void
    {
        $this->order($this->table($this->outlet), 'rejected', '[Penolakan: habis]', '2026-06-11 03:00:00');

        $this->assertSame(['state' => 'never'], $this->page()['rejections']);
    }

    // BR-3, BR-4: the first mark ever starts the periods; both are WIB days.
    public function test_periods_and_after_days(): void
    {
        $table = $this->table($this->outlet);
        $this->mark(1, 'Nasi', '2026-06-04 17:30:00'); // 5 June 00:30 WIB, ten days ago
        $this->mark(1, 'Nasi', '2026-06-12 03:00:00');
        // Before = 6 May .. 4 June WIB.
        $this->order($table, 'rejected', '[Penolakan: habis]', '2026-05-05 16:59:00'); // 5 May 23:59: too old
        $this->order($table, 'rejected', '[Penolakan: habis]', '2026-05-05 17:00:00'); // 6 May 00:00
        $this->order($table, 'rejected', '[Penolakan: habis]', '2026-06-04 16:59:00'); // 4 June 23:59
        // After = 5 June .. today.
        $this->order($table, 'rejected', '[Penolakan: habis]', '2026-06-04 17:00:00'); // 5 June 00:00
        $this->order($table, 'rejected', '[Penolakan: habis]', '2026-06-15 04:00:00');

        $this->assertSame(
            ['state' => 'on', 'started_on' => '2026-06-05', 'after_days' => 11, 'before' => 2, 'after' => 2],
            $this->page()['rejections'],
        );
    }

    public function test_after_period_stops_at_thirty_days(): void
    {
        $table = $this->table($this->outlet);
        $this->mark(1, 'Nasi', '2026-04-01 03:00:00');
        $this->order($table, 'rejected', '[Penolakan: habis]', '2026-04-30 03:00:00'); // day 30
        $this->order($table, 'rejected', '[Penolakan: habis]', '2026-05-01 03:00:00'); // day 31

        $rejections = $this->page()['rejections'];

        $this->assertSame(30, $rejections['after_days']);
        $this->assertSame(1, $rejections['after']);
    }

    public function test_other_outlet_orders_not_counted(): void
    {
        $other = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true]);
        $this->mark(1, 'Nasi', '2026-06-10 03:00:00');
        $this->order($this->table($other), 'rejected', '[Penolakan: habis]', '2026-06-11 03:00:00');

        $this->assertSame(0, $this->page()['rejections']['after']);
    }

    public function test_user_without_an_outlet_sees_no_figures(): void
    {
        $this->outlet->update(['is_active' => false]);

        $props = $this->page();

        $this->assertNull($props['outlet']);
        $this->assertNull($props['usage']);
        $this->assertNull($props['rejections']);
    }

    public function test_needs_reports_access(): void
    {
        $this->actingAs(User::factory()->create())->get(route('reports.menu-sold-out.index'))->assertForbidden();
    }

    private function page(?string $month = null): array
    {
        $props = [];
        $this->actingAs($this->user)
            ->get(route('reports.menu-sold-out.index', array_filter(['month' => $month])))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $page->component('Dashboard/Reports/MenuSoldOut');
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    private function mark(int $productId, string $name, string $at, ?Outlet $outlet = null): void
    {
        $this->audit('menu.sold_out_marked', $productId, $name, $at, $outlet ?? $this->outlet);
    }

    private function audit(string $event, int $productId, string $name, string $at, Outlet $outlet): void
    {
        AuditLog::create([
            'event' => $event, 'module' => 'products', 'auditable_type' => 'App\\Models\\Product', 'auditable_id' => $productId,
            'target_label' => $name, 'description' => 'x', 'meta' => ['outlet_id' => $outlet->id], 'created_at' => $at,
        ]);
    }

    private function table(Outlet $outlet): DiningTable
    {
        $area = DineArea::create(['outlet_id' => $outlet->id, 'name' => 'Area '.$outlet->code, 'is_active' => true]);

        return DiningTable::create(['dine_area_id' => $area->id, 'name' => 'Meja 1', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0]);
    }

    private function order(DiningTable $table, string $status, string $notes, string $updatedAt): void
    {
        // The creating hook adds the access token.
        $order = new DineOrder([
            'dine_table_id' => $table->id, 'status' => $status, 'notes' => $notes,
            'payment_option' => DineOrder::PAY_AT_COUNTER, 'subtotal' => 10000, 'item_count' => 1,
        ]);
        $order->timestamps = false;
        $order->forceFill(['created_at' => $updatedAt, 'updated_at' => $updatedAt])->save();
    }
}
