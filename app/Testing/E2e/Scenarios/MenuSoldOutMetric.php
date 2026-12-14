<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\AuditLog;
use App\Models\DineArea;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Arrange scenarios for the "Menu habis" report (`soldoutmetric.*`, REQ-014 metrics, #709). */
class MenuSoldOutMetric
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        return [
            // Three fresh outlets, each with a user who has reports-access there only (--arg=locale=id|en).
            // `usage`: menu A marked 3 times and menu B once, now. `rejected`: first mark 10 days ago, two sold-out
            // rejections and one "meja penuh" before it, one sold-out rejection after. `never`: nothing.
            'soldoutmetric.setup' => function (array $options): array {
                $suffix = Str::upper(Str::random(5));

                return DB::transaction(function () use ($suffix, $options) {
                    $sites = [];
                    foreach (['usage', 'rejected', 'never'] as $key) {
                        $code = "SM{$suffix}".Str::upper($key[0]);
                        $outlet = Outlet::create(['code' => $code, 'name' => "Outlet {$code}", 'is_active' => true, 'is_sales_enabled' => true]);
                        $sites[$key] = [$outlet, self::reader($outlet, $options['locale'] ?? 'id')];
                    }

                    $menuA = "Ayam SM{$suffix}";
                    $menuB = "Bakso SM{$suffix}";
                    foreach ([[1, $menuA], [1, $menuA], [1, $menuA], [2, $menuB]] as [$menu, $title]) {
                        self::mark($sites['usage'][0], $menu, $title, now());
                    }

                    $started = now()->subDays(10);
                    $rejected = $sites['rejected'][0];
                    self::mark($rejected, 1, $menuA, $started);
                    $area = DineArea::create(['name' => "Area SM{$suffix}", 'outlet_id' => $rejected->id, 'sort_order' => 0, 'is_active' => true]);
                    $table = DiningTable::create(['dine_area_id' => $area->id, 'name' => "T{$suffix}", 'capacity' => 4, 'is_active' => true]);
                    foreach ([[15, 'Stok habis'], [15, 'HABIS'], [15, 'meja penuh'], [3, 'menu habis ya']] as [$daysAgo, $reason]) {
                        $order = new DineOrder([
                            'dine_table_id' => $table->id, 'status' => DineOrder::STATUS_REJECTED,
                            'notes' => "[Penolakan: {$reason}]", 'subtotal' => 10000, 'item_count' => 1,
                        ]);
                        $order->timestamps = false;
                        $order->forceFill(['created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)])->save();
                    }

                    $wib = Carbon::now('Asia/Jakarta');

                    return array_map(fn (array $site) => ['email' => $site[1]->email, 'outlet' => $site[0]->name], $sites) + [
                        'menu_a' => $menuA,
                        'menu_b' => $menuB,
                        'previous_month' => $wib->copy()->subMonthNoOverflow()->format('Y-m'),
                        'started_on' => $started->copy()->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j F Y'),
                    ];
                });
            },
        ];
    }

    private static function mark(Outlet $outlet, int $menu, string $title, Carbon $at): void
    {
        AuditLog::create([
            'event' => 'menu.sold_out_marked', 'module' => 'products', 'auditable_type' => (new Product)->getMorphClass(),
            'auditable_id' => $menu, 'target_label' => $title, 'description' => 'Menu ditandai habis hari ini.',
            'meta' => ['outlet_id' => $outlet->id], 'created_at' => $at,
        ]);
    }

    private static function reader(Outlet $outlet, string $locale): User
    {
        $user = User::create([
            'name' => 'Pemilik '.$outlet->code,
            'email' => 'sm-'.Str::lower(Str::random(10)).'@e2e.test',
            'password' => Hash::make(E2eSeeder::PASSWORD),
            'completed_tours' => TourController::TOURS,
        ]);
        $user->markEmailAsVerified();
        $user->forceFill(['locale' => $locale])->save();
        $user->givePermissionTo(['dashboard-access', 'reports-access']);
        $user->outlets()->sync([$outlet->id => ['is_default' => true]]);

        return $user;
    }
}
