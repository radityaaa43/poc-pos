<?php

namespace Tests\Feature\CashierShifts;

use App\Models\CashierShift;
use App\Models\ShiftCashMovement;
use App\Models\User;
use App\Services\CashierShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * #793 R7, R8: a status check made before the lock must be repeated on what the lock reads. SQLite ignores FOR UPDATE, so
 * each test lets the competing request commit just before the locking read, as the lock's wait would on MySQL. The
 * refused request rolls back with it (the test shares one connection), so the refusal is what each test asserts.
 */
class CashierShiftLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_second_open_that_lands_just_before_the_cashier_lock_is_refused(): void
    {
        $cashier = User::factory()->create();
        $fired = false;
        DB::beforeExecuting(function (string $sql) use (&$fired, $cashier) {
            if (! $fired && preg_match('/^select \* from [`"]users[`"] where .*id/', $sql)) {
                $fired = true;
                $this->openShiftRow($cashier);
            }
        });

        try {
            app(CashierShiftService::class)->openShift($cashier, $cashier, 50000);
            $this->fail('The second open was not refused.');
        } catch (ValidationException $e) {
            $this->assertSame('Kasir ini masih memiliki shift aktif.', $e->errors()['opening_cash'][0]);
        }

        $this->assertTrue($fired, 'the cashier row was never locked');
    }

    public function test_a_cash_movement_that_meets_a_close_just_before_the_shift_lock_is_refused(): void
    {
        $cashier = User::factory()->create();
        $shift = $this->openShiftRow($cashier);
        $fired = false;
        DB::beforeExecuting(function (string $sql) use (&$fired, $shift) {
            if (! $fired && preg_match('/^select \* from [`"]cashier_shifts[`"] where .*id/', $sql)) {
                $fired = true;
                // The close commits: the shift is closed with the drawer summed as it stood.
                DB::table('cashier_shifts')->where('id', $shift->id)->update(['status' => CashierShift::STATUS_CLOSED, 'closed_at' => now()]);
            }
        });

        try {
            app(CashierShiftService::class)->recordCashMovement($shift, $cashier, ShiftCashMovement::TYPE_OUT, 20000);
            $this->fail('The movement after the close was not refused.');
        } catch (ValidationException $e) {
            $this->assertSame('Shift sudah ditutup, tidak dapat mencatat pergerakan kas.', $e->errors()['shift'][0]);
        }

        $this->assertTrue($fired, 'the shift row was never locked');
        $this->assertSame(0, ShiftCashMovement::where('cashier_shift_id', $shift->id)->count());
        $this->assertSame(100000, (int) $shift->fresh()->expected_cash);
    }

    private function openShiftRow(User $cashier): CashierShift
    {
        return CashierShift::create([
            'user_id' => $cashier->id,
            'opened_by' => $cashier->id,
            'opened_at' => now(),
            'opening_cash' => 100000,
            'expected_cash' => 100000,
            'status' => CashierShift::STATUS_OPEN,
        ]);
    }
}
