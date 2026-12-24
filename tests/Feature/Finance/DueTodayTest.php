<?php

namespace Tests\Feature\Finance;

use App\Models\Customer;
use App\Models\CustomerSegmentMembership;
use App\Models\Payable;
use App\Models\Receivable;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CrmAutomationService;
use App\Services\CustomerSegmentationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// #807 (owner, 2026-12-24): a bill is past due from the first day after its due date, never on the day itself.
class DueTodayTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Customer $customer;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        // Mid-afternoon: a comparison against now() would call a bill due today late.
        $this->travelTo(today()->setTime(14, 0));
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->first();
        $this->admin->markEmailAsVerified();
        $this->customer = Customer::create(['name' => 'Tempo', 'no_telp' => '628111000807', 'address' => 'Jl. Tempo']);
        $this->supplier = Supplier::create(['name' => 'Supplier Tempo']);
        Warehouse::create(['code' => 'WH-TEMPO', 'name' => 'Gudang Tempo']);
    }

    /** @return array<string, array{int, string, string, bool}> days since due, aging bucket, status, past due */
    public static function dueDays(): array
    {
        return [
            'due today' => [0, 'current', 'unpaid', false],
            'due yesterday' => [1, '0-30', 'overdue', true],
        ];
    }

    #[DataProvider('dueDays')]
    public function test_lists_and_statements_follow_the_rule(int $daysAgo, string $bucket, string $status, bool $pastDue): void
    {
        $receivable = $this->receivable($daysAgo);
        $payable = $this->payable($daysAgo);

        $this->assertSame($bucket, $receivable->aging_bucket);
        $this->assertSame($bucket, $payable->aging_bucket);

        $this->actingAs($this->admin);
        $this->get(route('receivables.index'))->assertInertia(fn (Assert $page) => $page->where('receivables.data.0.status', $status));
        $this->get(route('payables.index'))->assertInertia(fn (Assert $page) => $page->where('payables.data.0.status', $status));
        $this->getJson(route('payables.supplier-statement', ['supplier_id' => $this->supplier->id]))
            ->assertOk()
            ->assertJsonPath('payables.0.status', $status)
            ->assertJsonPath('payables.0.aging_bucket', $bucket);

        Sanctum::actingAs($this->admin, ['*']);
        $this->getJson('/api/v1/receivables')->assertOk()->assertJsonFragment(['status' => $status]);
        $this->getJson('/api/v1/payables')->assertOk()->assertJsonFragment(['status' => $status]);
        $this->getJson("/api/v1/payables/supplier-statement?supplier_id={$this->supplier->id}")
            ->assertOk()
            ->assertJsonFragment(['status' => $status, 'aging_bucket' => $bucket]);
    }

    #[DataProvider('dueDays')]
    public function test_a_part_payment_stores_the_status_the_rule_gives(int $daysAgo, string $bucket, string $status, bool $pastDue): void
    {
        $stored = $pastDue ? 'overdue' : 'partial';
        $payment = ['amount' => 1000, 'paid_at' => today()->toDateString(), 'method' => 'cash'];
        [$webReceivable, $apiReceivable] = [$this->receivable($daysAgo), $this->receivable($daysAgo)];
        [$webPayable, $apiPayable] = [$this->payable($daysAgo), $this->payable($daysAgo)];

        $this->actingAs($this->admin);
        $this->post(route('receivables.pay', $webReceivable), $payment)->assertSessionHas('success');
        $this->post(route('payables.pay', $webPayable), $payment)->assertSessionHas('success');

        Sanctum::actingAs($this->admin, ['*']);
        $this->postJson("/api/v1/receivables/{$apiReceivable->id}/pay", $payment)->assertOk();
        $this->postJson("/api/v1/payables/{$apiPayable->id}/pay", $payment)->assertOk();

        foreach ([$webReceivable, $apiReceivable, $webPayable, $apiPayable] as $bill) {
            $this->assertSame($stored, $bill->fresh()->status);
        }
    }

    #[DataProvider('dueDays')]
    public function test_customer_audience_and_segment_follow_the_rule(int $daysAgo, string $bucket, string $status, bool $pastDue): void
    {
        $this->receivable($daysAgo);

        $audience = app(CrmAutomationService::class)->buildAudience(['receivable_status' => 'overdue'], now());
        app(CustomerSegmentationService::class)->syncAutoSegments();

        $this->assertCount($pastDue ? 1 : 0, $audience);
        $this->assertSame($pastDue, CustomerSegmentMembership::query()
            ->where('customer_id', $this->customer->id)
            ->whereHas('segment', fn ($segment) => $segment->where('slug', 'overdue_customer'))
            ->exists());
    }

    private function receivable(int $daysAgo): Receivable
    {
        return Receivable::create([
            'customer_id' => $this->customer->id,
            'invoice' => 'RCV-'.uniqid(),
            'total' => 100000,
            'paid' => 0,
            'status' => 'unpaid',
            'due_date' => today()->subDays($daysAgo),
        ]);
    }

    private function payable(int $daysAgo): Payable
    {
        return Payable::create([
            'supplier_id' => $this->supplier->id,
            'document_number' => 'INV-'.uniqid(),
            'total' => 100000,
            'paid' => 0,
            'status' => 'unpaid',
            'due_date' => today()->subDays($daysAgo),
        ]);
    }
}
