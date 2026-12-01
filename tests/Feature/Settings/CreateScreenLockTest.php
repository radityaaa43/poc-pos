<?php

namespace Tests\Feature\Settings;

use App\Models\Outlet;
use App\Models\User;
use App\Services\QueueNumberSettingsService;
use App\Services\ReadyScreenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// #678 TC-2: two creates at once cannot pass the cap, because the outlet row is locked before the count.
class CreateScreenLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_locks_the_outlet_before_it_counts_and_inserts(): void
    {
        $outlet = Outlet::create(['code' => 'MAL', 'name' => 'Outlet MAL', 'is_sales_enabled' => true]);
        app(QueueNumberSettingsService::class)->update($outlet, ['queue_enabled' => true]);
        $actor = User::factory()->create();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            // The test itself runs in one transaction; the service's is the second level.
            if (DB::transactionLevel() > 1) {
                $queries[] = strtolower($query->sql);
            }
        });

        app(ReadyScreenService::class)->create($outlet, 'TV depan', 'id', $actor);

        // SQLite quotes names with ", MySQL (the CI backend job) with `: match both.
        $this->assertMatchesRegularExpression('/^select .* from [`"]outlets[`"] where/', $queries[0]);
        $this->assertMatchesRegularExpression('/^select .* from [`"]ready_screens[`"]/', $queries[1]);

        // SQLite renders no lock clause: only the MySQL job can show it.
        if (DB::getDriverName() === 'mysql') {
            $this->assertStringContainsString('for update', $queries[0]);
            $this->assertCount(1, array_filter($queries, fn (string $sql) => str_contains($sql, 'for update') || str_contains($sql, 'share mode') || str_contains($sql, 'for share')));
        }
    }
}
