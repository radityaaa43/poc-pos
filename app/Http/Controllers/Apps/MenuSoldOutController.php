<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Product;
use App\Services\CashierShiftService;
use App\Services\MenuSoldOutService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Marks a menu sold out for today, or available again, at the outlet of the user's open shift (never from input). */
class MenuSoldOutController extends Controller
{
    public function __construct(
        private readonly CashierShiftService $shifts,
        private readonly MenuSoldOutService $soldOut,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['product_id' => ['required', 'integer', 'exists:products,id']]);

        $this->soldOut->mark($this->outlet($request), Product::findOrFail($data['product_id']), $request->user());

        return back();
    }

    public function destroy(Request $request, Product $product): RedirectResponse
    {
        $this->soldOut->clear($this->outlet($request), $product);

        return back();
    }

    private function outlet(Request $request): Outlet
    {
        $outlet = $this->shifts->requireActiveShiftForUser($request->user()->id)->warehouse?->outlet;
        abort_unless((bool) $outlet, 422, __('messages.menu_sold_out.no_outlet'));

        return $outlet;
    }
}
