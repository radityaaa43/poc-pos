<?php

namespace Tests\Feature\DineIn\Concerns;

use App\Models\BankAccount;
use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\User;
use App\Services\BillSplitService;
use App\Services\CashierShiftService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Testing\TestResponse;

/** #429: an equal split of the 25000 dine-in bill in two parts, and the calls that pay a part. */
trait MakesSplitParts
{
    use MakesDineBills;

    protected function setUpSplitParts(): void
    {
        $this->withoutVite();
        $this->setUpDineBill();
        $this->seed(PermissionSeeder::class);
        $this->cashier->givePermissionTo(['dine-orders-process', 'dine-orders-access', 'transactions-access', 'transactions-confirm-payment']);
    }

    private function split(): BillSplit
    {
        $this->acceptedOrder();

        return app(BillSplitService::class)->create($this->table, 2, $this->cashier);
    }

    private function partAt(BillSplit $split, int $position = 1): BillSplitPart
    {
        return $split->parts()->where('position', $position)->firstOrFail();
    }

    /** @param  array<string, mixed>  $tender */
    private function payPart(BillSplit $split, BillSplitPart $part, array $tender, ?User $cashier = null): TestResponse
    {
        return $this->actingAs($cashier ?? $this->cashier)->post(
            route('dine.table-bill.pay-part', ['split' => $split->id, 'part' => $part->id]),
            ['tenders' => [['amount' => $part->amount, ...$tender]]],
        );
    }

    private function payCash(BillSplit $split, BillSplitPart $part): TestResponse
    {
        return $this->payPart($split, $part, ['method' => 'cash', 'cash_received' => (int) $part->amount]);
    }

    private function transferTender(): array
    {
        $account = BankAccount::firstOrCreate(['account_number' => '123'], ['bank_name' => 'BCA', 'account_name' => 'Toko', 'outlet_id' => null, 'is_active' => true]);

        return ['method' => 'bank_transfer', 'bank_account_id' => $account->id];
    }

    /** Charges the part (QRIS unless said otherwise) and returns the new pending row. */
    private function charge(BillSplit $split, BillSplitPart $part, string $method = 'qris'): BillPayment
    {
        $this->payPart($split, $part, ['method' => $method])->assertSessionHasNoErrors();

        return BillPayment::latest('id')->firstOrFail();
    }

    private function transferAction(string $action, BillSplit $split, BillSplitPart $part, ?User $cashier = null): TestResponse
    {
        return $this->actingAs($cashier ?? $this->cashier)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route("dine.table-bill.{$action}-transfer", ['split' => $split->id, 'part' => $part->id]));
    }

    /** A second cashier with an open shift of her own, holding no bills. */
    private function otherCashier(array $permissions = ['dine-orders-process', 'dine-orders-access', 'transactions-confirm-payment']): User
    {
        $other = User::factory()->create();
        $other->givePermissionTo($permissions);
        app(CashierShiftService::class)->openShift($other, $other, 100000, null, $this->warehouse->id);

        return $other;
    }
}
