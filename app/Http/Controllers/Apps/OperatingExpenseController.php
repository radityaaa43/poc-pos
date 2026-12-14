<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOperatingExpenseRequest;
use App\Http\Requests\VoidOperatingExpenseRequest;
use App\Models\OperatingExpense;
use App\Services\OperatingExpenseService;
use App\Services\OutletAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class OperatingExpenseController extends Controller
{
    public function __construct(
        private readonly OperatingExpenseService $expenseService,
        private readonly OutletAccessService $outletAccessService,
    ) {}

    public function index(Request $request): Response
    {
        $outlets = $this->outletAccessService->accessibleOutlets($request->user());
        $active = $this->outletAccessService->activeOutlet($request);
        // Only an accessible outlet: the asked one, else the active one, else the first.
        $outletId = collect([$request->integer('outlet_id'), $active?->id])
            ->first(fn ($id) => $id && $outlets->contains('id', $id)) ?? $outlets->first()?->getKey();

        $today = $this->expenseService->today();
        $month = $request->input('month');
        // A hand-typed address (?month[]=1) falls back too, instead of failing the page.
        if (! is_string($month) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $month = substr($today, 0, 7);
        }
        $from = "{$month}-01";
        $to = Carbon::parse($from)->endOfMonth()->toDateString();

        $filters = [
            'category' => in_array($request->input('category'), OperatingExpense::CATEGORIES, true) ? $request->input('category') : null,
            'status' => in_array($request->input('status'), OperatingExpense::STATUSES, true) ? $request->input('status') : null,
        ];

        // Dated in the month or voided in it, so the rows add up to Total bulan.
        $expenses = OperatingExpense::query()
            ->where('outlet_id', $outletId)
            ->where(fn ($query) => $query
                ->whereBetween('expense_date', [$from, $to])
                ->orWhereBetween('voided_on', [$from, $to]))
            ->when($filters['category'], fn ($query, $category) => $query->where('category', $category))
            ->when($filters['status'], fn ($query, $status) => $query->where('status', $status))
            ->with(['creator:id,name', 'voider:id,name'])
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate($this->perPage())
            ->withQueryString();

        return Inertia::render('Dashboard/Expenses/Index', [
            'expenses' => $expenses,
            'total' => $this->expenseService->netTotal($outletId ? [$outletId] : [], $from, $to),
            'outlets' => $outlets->map->only(['id', 'name'])->values(),
            'outletId' => $outletId,
            'month' => $month,
            'filters' => $filters,
            'categories' => OperatingExpense::CATEGORIES,
            // From the server, so the browser's time zone never moves the allowed days.
            'today' => $today,
            'minDate' => $this->expenseService->minDate(),
        ]);
    }

    public function store(StoreOperatingExpenseRequest $request): RedirectResponse
    {
        $this->expenseService->record($request->validated(), $request->user());

        return back()->with('success', __('messages.expense.recorded'));
    }

    public function void(VoidOperatingExpenseRequest $request, OperatingExpense $expense): RedirectResponse
    {
        abort_unless($this->outletAccessService->accessibleOutlets($request->user())->contains('id', $expense->outlet_id), 403);

        $this->expenseService->voidExpense($expense, $request->user(), $request->validated('reason'));

        return back()->with('success', __('messages.expense.voided'));
    }
}
