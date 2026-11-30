<?php

namespace Tests\Feature\Modifiers;

use App\Models\Cart;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Services\Modifiers\ModifierSelection;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/** Offline and mobile channels, where the server has to pick the options (#418, REQ-008 AC-12/AC-13). */
class PosModifierOfflineTest extends ModifierSaleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs($this->cashier, ['*']);
    }

    private function syncItem(array $overrides = []): array
    {
        return array_merge(['product_id' => $this->menu->id, 'qty' => 1, 'unit_id' => null], $overrides);
    }

    private function sync(array $items, string $uuid = '550e8400-e29b-41d4-a716-446655440000'): TestResponse
    {
        return $this->postJson('/api/v1/pos/transactions/sync', [
            'transactions' => [[
                'client_uuid' => $uuid,
                'items' => $items,
                'cash' => 1000000,
            ]],
        ]);
    }

    public function test_synced_offline_sale_keeps_options_and_note(): void
    {
        $large = $this->option('Large');
        $boba = $this->option('Boba');

        $this->sync([$this->syncItem([
            'modifier_option_ids' => [$large->id, $boba->id],
            'note' => 'less ice',
            'line_key' => ModifierSelection::lineKey([$large->id, $boba->id], 'less ice'),
        ])])->assertOk()->assertJsonPath('data.results.0.status', 'synced');

        $detail = TransactionDetail::sole();
        $this->assertSame('less ice', $detail->note);
        $this->assertSame(8000, (int) $detail->modifier_total);
        $this->assertSame(
            [['Size', 'Large', 5000, $large->id], ['Topping', 'Boba', 3000, $boba->id]],
            $detail->modifiers->map(fn ($row) => [$row->group_name, $row->option_name, (int) $row->price_delta, (int) $row->modifier_option_id])->all()
        );
        $this->assertSame([[49, 49], [8, 8], [9, 9]], [$this->stockOf($this->menu), $this->stockOf($this->milk), $this->stockOf($this->boba)]);
        $this->assertSame(0, Cart::count());
    }

    public function test_sync_uses_latest_option_price(): void
    {
        $large = $this->option('Large');
        $this->option('Large')->update(['price_delta' => 7000]);

        $this->sync([$this->syncItem(['modifier_option_ids' => [$large->id]])])
            ->assertOk()->assertJsonPath('data.results.0.status', 'synced');

        $this->assertSame(7000, (int) TransactionDetail::sole()->modifiers->sole()->price_delta);
        $this->assertSame(27000, (int) Transaction::sole()->grand_total);
    }

    public function test_sync_refuses_unavailable_option(): void
    {
        $boba = $this->option('Boba');
        $this->option('Boba')->disabledOutlets()->attach($this->outlet->id);

        $response = $this->sync([$this->syncItem(['modifier_option_ids' => [$boba->id]])])
            ->assertOk()->assertJsonPath('data.results.0.status', 'failed');

        $this->assertStringContainsString(
            $this->refusal('option_unavailable', ['option' => 'Boba']),
            $response->json('data.results.0.reason')
        );
        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, Cart::count());
    }

    public function test_old_queue_row_gets_defaults(): void
    {
        $this->sync([$this->syncItem()])->assertOk()->assertJsonPath('data.results.0.status', 'synced');

        $detail = TransactionDetail::sole();
        $this->assertSame([$this->option('Regular')->id], $detail->modifiers->pluck('modifier_option_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(20000, (int) Transaction::sole()->grand_total);
    }

    public function test_api_cart_gets_required_defaults(): void
    {
        $this->postJson(route('api.pos.cart.add'), ['product_id' => $this->menu->id, 'qty' => 1])->assertOk();

        $cart = Cart::sole();
        $this->assertSame([$this->option('Regular')->id], array_map('intval', $cart->modifier_option_ids));
        $this->assertSame(0, $cart->modifier_total);
        $this->assertSame(20000, (int) $cart->price);
        $this->assertNotSame('', $cart->line_key);
    }

    public function test_api_refuses_when_no_default_available(): void
    {
        // The required group's default is short of ingredients while another option is still available.
        $this->option('Regular')->components()->attach($this->milk->id, ['qty' => 1]);
        $this->setStock($this->milk, 0);

        $this->postJson(route('api.pos.cart.add'), ['product_id' => $this->menu->id, 'qty' => 1])
            ->assertStatus(422)
            ->assertJsonPath('message', $this->refusal('default_unavailable', ['group' => 'Size']));

        $this->assertSame(0, Cart::count());
    }

    public function test_sync_fingerprint_includes_options(): void
    {
        $large = $this->option('Large');
        $regular = $this->option('Regular');

        $this->sync([$this->syncItem(['modifier_option_ids' => [$large->id]])])
            ->assertOk()->assertJsonPath('data.results.0.status', 'synced');

        $this->sync([$this->syncItem(['modifier_option_ids' => [$regular->id]])])
            ->assertOk()->assertJsonPath('data.results.0.status', 'conflict');

        $this->assertSame(1, Transaction::count());
    }

    /** The note alone changes the fingerprint: the same sale with another note is a conflict, not a duplicate (#418 review). */
    public function test_sync_fingerprint_includes_the_note(): void
    {
        $this->sync([$this->syncItem(['note' => 'es sedikit'])])
            ->assertOk()->assertJsonPath('data.results.0.status', 'synced');

        $this->sync([$this->syncItem(['note' => 'tanpa es'])])
            ->assertOk()->assertJsonPath('data.results.0.status', 'conflict');

        $this->assertSame(1, Transaction::count());
    }

    public function test_line_key_matches_the_js_fixture(): void
    {
        $cases = json_decode(file_get_contents(base_path('tests/fixtures/modifier-line-keys.json')), true);

        foreach ($cases as $case) {
            $this->assertSame(
                $case['line_key'],
                ModifierSelection::lineKey($case['option_ids'], $case['note']),
                json_encode($case)
            );
        }
    }
}
