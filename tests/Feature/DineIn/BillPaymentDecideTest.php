<?php

namespace Tests\Feature\DineIn;

use App\Models\BillPayment;
use App\Models\BillPaymentAllocation;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\Transaction;
use App\Services\BillPaymentGatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Feature\DineIn\Concerns\MakesSplitParts;
use Tests\TestCase;

/** #429 plan 5.6: what a notification does to a part's payment row, one case per row of the decision table. */
class BillPaymentDecideTest extends TestCase
{
    use MakesSplitParts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSplitParts();
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: ?string, 4: ?string}> */
    public static function table(): array
    {
        // [expected, row attributes, notified status, notified reference, what else happened]
        return [
            'pending on a pending row' => ['ignore', ['status' => 'pending'], 'pending', 'r1', null],
            'failed on a pending row' => ['fail', ['status' => 'pending'], 'failed', 'r1', null],
            'failed on a paid row' => ['ignore', ['status' => 'paid', 'payment_reference' => 'r1'], 'failed', 'r1', null],
            'failed on a failed row' => ['ignore', ['status' => 'failed'], 'failed', 'r1', null],
            'paid again, same reference' => ['ignore', ['status' => 'paid', 'payment_reference' => 'r1'], 'paid', 'r1', null],
            'paid again, no reference' => ['ignore', ['status' => 'paid', 'payment_reference' => 'r1'], 'paid', null, null],
            'paid on a paid row storing none' => ['unmatched', ['status' => 'paid'], 'paid', 'r1', null],
            'paid with another reference' => ['flag', ['status' => 'paid', 'payment_reference' => 'r1'], 'paid', 'r2', null],
            'paid on a pending row' => ['book', ['status' => 'pending'], 'paid', 'r1', null],
            'paid on a failed row' => ['book', ['status' => 'failed'], 'paid', 'r1', null],
            'another amount' => ['flag', ['status' => 'pending'], 'paid', 'r1', 'amount'],
            'no amount' => ['flag', ['status' => 'pending'], 'paid', 'r1', 'no_amount'],
            'the part already paid' => ['flag', ['status' => 'failed'], 'paid', 'r1', 'part_paid'],
            'the split cancelled' => ['flag', ['status' => 'failed'], 'paid', 'r1', 'split_cancelled'],
            'another charge live' => ['flag', ['status' => 'failed'], 'paid', 'r1', 'other_live'],
            'a transfer waiting' => ['flag', ['status' => 'failed'], 'paid', 'r1', 'other_transfer'],
            'the other charge stale' => ['book', ['status' => 'failed'], 'paid', 'r1', 'other_stale'],
            'the bills owe less than the part' => ['flag', ['status' => 'pending'], 'paid', 'r1', 'bills_paid'],
        ];
    }

    #[DataProvider('table')]
    public function test_the_decision(string $expected, array $attributes, string $notified, ?string $reference, ?string $also): void
    {
        $split = $this->split();
        $part = $this->partAt($split);
        $row = $this->row($part, $attributes);
        $amount = match ($also) {
            'amount' => (int) $part->amount + 1,
            'no_amount' => null,
            default => $part->amount.'.00',
        };

        match ($also) {
            'part_paid' => $part->update(['status' => BillSplitPart::STATUS_PAID]),
            'split_cancelled' => $split->update(['status' => BillSplit::STATUS_CANCELLED]),
            'other_live' => $this->row($part, ['status' => 'pending']),
            'other_transfer' => $this->row($part, ['status' => 'pending', 'method' => 'bank_transfer'])->forceFill(['created_at' => now()->subDay()])->save(),
            'other_stale' => $this->row($part, ['status' => 'pending'])->forceFill(['created_at' => now()->subMinutes(25)])->save(),
            'bills_paid' => BillPaymentAllocation::create([
                'bill_payment_id' => $this->row($part, ['status' => 'paid', 'bill_split_part_id' => null, 'method' => 'cash'])->id,
                'transaction_id' => $split->billSplitTransactions()->sole()->transaction_id,
                'amount' => 20000,
            ]),
            default => null,
        };

        $bills = Transaction::whereIn('id', $split->billSplitTransactions()->pluck('transaction_id'))->orderBy('id')->get();

        $this->assertSame($expected, (new ReflectionMethod(BillPaymentGatewayService::class, 'decide'))->invoke(
            app(BillPaymentGatewayService::class), $row->fresh(), $part->fresh(), $split->fresh(), $bills, $notified, $reference, $amount,
        ));
    }

    /** @param  array<string, mixed>  $attributes */
    private function row(BillSplitPart $part, array $attributes): BillPayment
    {
        return BillPayment::create([
            'cashier_shift_id' => $this->cashier->cashierShifts()->open()->sole()->id,
            'cashier_id' => $this->cashier->id,
            'amount' => $part->amount,
            'method' => 'qris',
            'bill_split_part_id' => $part->id,
            ...$attributes,
        ]);
    }
}
