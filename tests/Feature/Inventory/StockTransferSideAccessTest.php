<?php

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockTransferService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** #759: a transfer opens for either warehouse's users; the sender sends and cancels, the receiver receives. */
class StockTransferSideAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $sender;

    private User $receiver;

    private User $outsider;

    private Warehouse $source;

    private Warehouse $destination;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);

        $this->source = $this->warehouseOfNewOutlet('WH-SRC');
        $this->destination = $this->warehouseOfNewOutlet('WH-DST');
        $outsiderOutlet = Outlet::create(['code' => 'OUT-NONE', 'name' => 'Outlet Lain', 'is_active' => true]);

        $this->sender = $this->userOf($this->source->outlet_id);
        $this->receiver = $this->userOf($this->destination->outlet_id);
        $this->outsider = $this->userOf($outsiderOutlet->id);

        $this->product = Product::create([
            'title' => 'Produk Transfer',
            'barcode' => 'ST-'.uniqid(),
            'sku' => 'SKU-ST-'.uniqid(),
            'image' => '',
            'description' => '',
            'buy_price' => 5000,
            'sell_price' => 10000,
            'stock' => 50,
            'category_id' => Category::create(['name' => 'Kategori Transfer', 'image' => '', 'description' => ''])->id,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
            'min_stock' => 0,
            'max_stock' => 100,
            'is_composite' => false,
        ]);
        $this->product->warehouses()->attach($this->source->id, ['stock' => 50]);
    }

    private function warehouseOfNewOutlet(string $code): Warehouse
    {
        $outlet = Outlet::create(['code' => 'OUT-'.$code, 'name' => 'Outlet '.$code, 'is_active' => true]);

        return Warehouse::create(['outlet_id' => $outlet->id, 'code' => $code, 'name' => 'Gudang '.$code, 'type' => 'branch', 'is_active' => true, 'sort_order' => 0]);
    }

    /** Every transfer permission, so only the warehouse side decides. */
    private function userOf(int $outletId): User
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        $user->givePermissionTo(['stock-transfers-access', 'stock-transfers-send', 'stock-transfers-receive', 'stock-transfers-cancel']);
        $user->outlets()->attach($outletId, ['is_default' => true]);

        return $user;
    }

    private function transfer(string $status): StockTransfer
    {
        $transfer = StockTransfer::create([
            'source_warehouse_id' => $this->source->id,
            'destination_warehouse_id' => $this->destination->id,
            'document_number' => 'TRF-'.uniqid(),
            'status' => 'draft',
            'created_by' => $this->sender->id,
        ]);
        $transfer->items()->create(['product_id' => $this->product->id, 'qty' => 10]);

        if ($status === 'in_transit') {
            app(StockTransferService::class)->send($transfer, $this->sender->id);
        }

        return $transfer->fresh();
    }

    // --- Web ---

    public function test_either_side_opens_the_transfer_and_is_offered_only_its_own_actions(): void
    {
        $transfer = $this->transfer('draft');

        $this->actingAs($this->sender)->get(route('stock-transfers.show', $transfer))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/StockTransfers/Show')
                ->where('sides', ['send' => true, 'receive' => false, 'cancel' => true]));

        $this->actingAs($this->receiver)->get(route('stock-transfers.show', $transfer))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/StockTransfers/Show')
                ->where('sides', ['send' => false, 'receive' => true, 'cancel' => false]));
    }

    public function test_a_user_of_neither_warehouse_gets_404_on_the_page_and_every_action(): void
    {
        $draft = $this->transfer('draft');
        $inTransit = $this->transfer('in_transit');
        $this->actingAs($this->outsider);

        $this->get(route('stock-transfers.show', $draft))->assertNotFound();
        $this->post(route('stock-transfers.send', $draft))->assertNotFound();
        $this->post(route('stock-transfers.cancel', $draft))->assertNotFound();
        $this->post(route('stock-transfers.receive', $inTransit))->assertNotFound();
        $this->post(route('stock-transfers.cancel', $inTransit))->assertNotFound();

        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertSame('in_transit', $inTransit->fresh()->status);
    }

    public function test_only_the_sender_sends_a_draft(): void
    {
        $transfer = $this->transfer('draft');

        $this->actingAs($this->receiver)->post(route('stock-transfers.send', $transfer))->assertNotFound();
        $this->assertSame('draft', $transfer->fresh()->status);

        $this->actingAs($this->sender)->post(route('stock-transfers.send', $transfer))->assertRedirect();
        $this->assertSame('in_transit', $transfer->fresh()->status);
    }

    public function test_only_the_receiver_receives_a_transfer_in_transit(): void
    {
        $transfer = $this->transfer('in_transit');

        $this->actingAs($this->sender)->post(route('stock-transfers.receive', $transfer))->assertNotFound();
        $this->assertSame('in_transit', $transfer->fresh()->status);

        $this->actingAs($this->receiver)->post(route('stock-transfers.receive', $transfer))->assertRedirect();
        $this->assertSame('completed', $transfer->fresh()->status);
    }

    public function test_only_the_sender_cancels(): void
    {
        $draft = $this->transfer('draft');
        $inTransit = $this->transfer('in_transit');

        $this->actingAs($this->receiver);
        $this->post(route('stock-transfers.cancel', $draft))->assertNotFound();
        $this->post(route('stock-transfers.cancel', $inTransit))->assertNotFound();
        $this->assertSame(['draft', 'in_transit'], [$draft->fresh()->status, $inTransit->fresh()->status]);

        $this->actingAs($this->sender);
        $this->post(route('stock-transfers.cancel', $draft))->assertRedirect();
        $this->post(route('stock-transfers.cancel', $inTransit))->assertRedirect();
        $this->assertSame(['cancelled', 'cancelled'], [$draft->fresh()->status, $inTransit->fresh()->status]);
    }

    // --- API ---

    public function test_the_api_opens_the_transfer_for_either_side_and_not_for_a_user_of_neither(): void
    {
        $transfer = $this->transfer('draft');

        foreach ([$this->sender, $this->receiver] as $user) {
            Sanctum::actingAs($user, ['*']);
            $this->getJson('/api/v1/stock-transfers/'.$transfer->id)->assertOk()->assertJsonPath('data.id', $transfer->id);
        }

        Sanctum::actingAs($this->outsider, ['*']);
        $this->getJson('/api/v1/stock-transfers/'.$transfer->id)->assertNotFound();
    }

    public function test_the_api_sends_for_the_sender_and_receives_for_the_receiver_only(): void
    {
        $transfer = $this->transfer('draft');
        $url = '/api/v1/stock-transfers/'.$transfer->id;

        foreach ([$this->receiver, $this->outsider] as $user) {
            Sanctum::actingAs($user, ['*']);
            $this->postJson($url.'/send')->assertNotFound();
        }
        Sanctum::actingAs($this->sender, ['*']);
        $this->postJson($url.'/send')->assertOk()->assertJsonPath('data.status', 'in_transit');

        foreach ([$this->sender, $this->outsider] as $user) {
            Sanctum::actingAs($user, ['*']);
            $this->postJson($url.'/receive')->assertNotFound();
        }
        Sanctum::actingAs($this->receiver, ['*']);
        $this->postJson($url.'/receive')->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_the_api_cancels_for_the_sender_only(): void
    {
        $transfer = $this->transfer('in_transit');
        $url = '/api/v1/stock-transfers/'.$transfer->id.'/cancel';

        foreach ([$this->receiver, $this->outsider] as $user) {
            Sanctum::actingAs($user, ['*']);
            $this->postJson($url)->assertNotFound();
        }
        $this->assertSame('in_transit', $transfer->fresh()->status);

        Sanctum::actingAs($this->sender, ['*']);
        $this->postJson($url)->assertOk()->assertJsonPath('data.status', 'cancelled');
    }
}
