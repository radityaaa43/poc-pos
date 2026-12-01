<?php

namespace Tests\Feature\Transactions;

use App\Models\Outlet;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** #670 TC-1, TC-17: the queue columns are added empty and reversibly, and (outlet, day, seq) is unique. */
class QueueNumberMigrationTest extends TestCase
{
    // MySQL commits on DDL; RefreshDatabase then migrates afresh for the next test. DatabaseMigrations would roll
    // every migration back, and an old one's down() fails on MySQL.
    use RefreshDatabase;

    private const COLUMNS = ['queue_outlet_id', 'queue_day', 'queue_seq', 'queue_number'];

    public function test_existing_sales_get_no_number_and_the_migration_reverses(): void
    {
        $migration = require database_path('migrations/2027_01_02_200001_add_queue_number_to_transactions_and_create_queue_counters.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('transactions', 'queue_number'));
        $this->assertFalse(Schema::hasTable('queue_counters'));

        $old = $this->sale('TRX-OLD');
        $migration->up();

        $row = (array) DB::table('transactions')->where('id', $old)->first(self::COLUMNS);
        $this->assertSame(array_fill_keys(self::COLUMNS, null), $row);
        $this->assertTrue(Schema::hasTable('queue_counters'));
    }

    public function test_two_sales_of_an_outlet_and_day_never_share_a_running_number(): void
    {
        $this->assertContains('transactions_queue_outlet_day_seq_unique', array_column(Schema::getIndexes('transactions'), 'name'));
        $outlet = Outlet::create(['code' => 'OUT-1', 'name' => 'Outlet 1', 'is_active' => true]);
        $numbered = ['queue_outlet_id' => $outlet->id, 'queue_day' => '2027-01-02', 'queue_seq' => 1];
        // Any number of sales without one.
        $this->sale('TRX-1');
        $this->sale('TRX-2');
        $this->sale('TRX-3', $numbered);

        $this->expectException(QueryException::class);
        $this->sale('TRX-4', $numbered);
    }

    /** @param  array<string, mixed>  $queue */
    private function sale(string $invoice, array $queue = []): int
    {
        return DB::table('transactions')->insertGetId($queue + [
            'cashier_id' => User::factory()->create()->id, 'invoice' => $invoice, 'cash' => 0, 'change' => 0, 'discount' => 0, 'grand_total' => 1000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
