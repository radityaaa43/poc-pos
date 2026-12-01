<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePaymentFeeRateRequest;
use App\Services\OutletAccessService;
use App\Services\PaymentFeeRateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PaymentFeeController extends Controller
{
    public function __construct(
        private readonly OutletAccessService $outletAccessService,
        private readonly PaymentFeeRateService $rates,
    ) {}

    public function index(Request $request): Response
    {
        $outlets = $this->outletAccessService->accessibleOutlets($request->user());

        // An outlet the user may not see is refused; absent means their first one.
        $data = $request->validate(
            ['outlet_id' => ['nullable', 'integer', Rule::in($outlets->modelKeys())]],
            ['outlet_id' => __('messages.payment_fees.outlet')],
        );
        $outletId = (int) ($data['outlet_id'] ?? $outlets->first()?->getKey()) ?: null;
        $today = now('Asia/Jakarta')->toDateString();

        return Inertia::render('Dashboard/PaymentFees/Index', [
            'outlets' => $outlets->map->only(['id', 'name'])->values(),
            'outletId' => $outletId,
            'methods' => $this->rates->methodsFor($outletId, $today),
            'today' => $today,
        ]);
    }

    public function store(StorePaymentFeeRateRequest $request): RedirectResponse
    {
        $this->rates->save($request->validated(), $request->user());

        return back()->with('success', __('messages.payment_fees.saved'));
    }
}
