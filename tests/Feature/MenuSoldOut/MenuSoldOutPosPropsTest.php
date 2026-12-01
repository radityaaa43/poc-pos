<?php

namespace Tests\Feature\MenuSoldOut;

use App\Services\MenuSoldOutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\DineIn\Concerns\MakesPosTableOrders;
use Tests\TestCase;

/** REQ-014 AC-01, AC-02: what the POS page gets, and that it asks for the marks once. */
class MenuSoldOutPosPropsTest extends TestCase
{
    use MakesPosTableOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPosTable();
    }

    public function test_the_pos_tells_a_marked_menu_from_the_others_with_one_read(): void
    {
        foreach (['Ayam', 'Bakso', 'Cendol'] as $title) {
            $this->product($title, 5000);
        }
        app(MenuSoldOutService::class)->mark($this->outlet, $this->nasi, $this->cashier);

        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            $reads += str_contains($query->sql, 'menu_sold_outs') ? 1 : 0;
        });

        $this->actingAs($this->cashier)->get(route('transactions.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('products.0.title', 'Ayam')
                ->where('products.0.sold_out', false)
                ->where('products.0.sold_out_today', false)
                ->where('products.3.title', 'Nasi goreng')
                ->where('products.3.sold_out', true)
                ->where('products.3.sold_out_today', true));

        $this->assertSame(1, $reads);
    }
}
