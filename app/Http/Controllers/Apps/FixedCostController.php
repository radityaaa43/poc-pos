<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFixedCostRequest;
use App\Models\FixedCost;
use App\Services\FixedCostService;
use App\Services\OutletAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Biaya tetap (REQ-013): the monthly costs of the outlets the user can access. */
class FixedCostController extends Controller
{
    public function __construct(
        private readonly FixedCostService $fixedCostService,
        private readonly OutletAccessService $outletAccessService,
    ) {}

    public function index(Request $request): Response
    {
        $outlets = $this->outletAccessService->accessibleOutlets($request->user());
        $filters = $request->validate(['outlet_id' => ['nullable', 'integer'], 'status' => ['nullable', 'string']])
            + ['outlet_id' => null, 'status' => null];
        $month = FixedCostService::currentMonth();

        $costs = FixedCost::query()
            ->whereIn('outlet_id', $outlets->modelKeys())
            ->when($filters['outlet_id'], fn ($query, $id) => $query->where('outlet_id', $id))
            ->when($filters['status'], fn ($query, $status) => $query->shownAs($status, $month->toDateString()))
            ->with('outlet:id,name')
            ->latest('start_month')
            ->latest('id')
            ->paginate($this->perPage(15))
            ->withQueryString()
            ->through(fn (FixedCost $cost) => [
                'id' => $cost->id,
                'name' => $cost->name,
                'outlet' => $cost->outlet->name,
                'monthly_amount' => $cost->monthly_amount,
                'start_month' => $cost->start_month->format('Y-m'),
                'end_month' => $cost->end_month?->format('Y-m'),
                'status' => $cost->shownStatus($month->toDateString()),
            ]);

        return Inertia::render('Dashboard/FixedCosts/Index', [
            'costs' => $costs,
            'filters' => $filters,
            'outlets' => $outlets->map->only(['id', 'code', 'name'])->values(),
            'minStartMonth' => $month->subMonth()->format('Y-m'),
        ]);
    }

    public function store(StoreFixedCostRequest $request): RedirectResponse
    {
        $this->fixedCostService->create($request->validated(), $request->user());

        return to_route('fixed-costs.index')->with('success', __('messages.fixed_costs.created'));
    }
}
