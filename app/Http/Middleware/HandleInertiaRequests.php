<?php

namespace App\Http\Middleware;

use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\Outlet;
use App\Models\Payable;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\BillSettingsService;
use App\Services\CashierShiftService;
use App\Services\OutletAccessService;
use App\Services\PayableAgingService;
use App\Services\QueueNumberSettingsService;
use App\Services\ReceivableService;
use App\Support\ProductionSecurityBaseline;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $lowStockNotifications = [];
        $expiringBatchNotifications = [];
        $receivableNotifications = [];
        $payableNotifications = [];
        $activeCashierShift = null;
        $securityWarnings = [];
        $stepUpFreshUntil = null;
        $pendingApprovalCount = 0;
        $pendingDineOrdersCount = 0;
        $activeShift = null;
        $activeOutlet = null;
        $availableOutlets = collect();

        if ($request->user()) {
            $userId = $request->user()->id;
            $outletAccess = app(OutletAccessService::class);
            $warehouseIds = $outletAccess->warehousesFor($request->user())->pluck('id');
            $outletIds = $outletAccess->accessibleOutlets($request->user())->pluck('id');
            $includeLegacy = Outlet::active()->count() <= 1;

            if ($request->user()->can('discounts-approve')) {
                $pendingApprovalCount = Transaction::query()
                    ->where('discount_approval_status', 'pending')
                    ->where(function ($query) use ($warehouseIds, $includeLegacy) {
                        if ($warehouseIds->isEmpty()) {
                            $query->whereRaw('1 = 0');
                        } else {
                            $query->whereIn('warehouse_id', $warehouseIds);
                            if ($includeLegacy) {
                                $query->orWhereNull('warehouse_id');
                            }
                        }
                    })
                    ->count();
            }

            if ($request->user()->can('dine-orders-access')) {
                $pendingDineOrdersCount = DineOrder::query()
                    ->pending()
                    ->whereHas('table.area', function ($query) use ($outletIds) {
                        if ($outletIds->isEmpty()) {
                            $query->whereRaw('1 = 0');
                        } else {
                            $query->whereIn('outlet_id', $outletIds);
                        }
                    })
                    ->count();
            }

            $lowStockNotifications = Product::query()
                ->leftJoinSub(
                    DB::table('product_warehouse')
                        ->select('product_id', DB::raw('SUM(stock) as warehouse_stock'))
                        ->whereIn('warehouse_id', $warehouseIds)
                        ->groupBy('product_id'),
                    'warehouse_totals',
                    fn ($join) => $join->on('warehouse_totals.product_id', '=', 'products.id')
                )
                ->where('min_stock', '>', 0)
                ->where(function ($query) use ($includeLegacy) {
                    $query->whereColumn('warehouse_totals.warehouse_stock', '<=', 'min_stock');
                    if ($includeLegacy) {
                        $query->orWhere(function ($legacy) {
                            $legacy->whereNull('warehouse_totals.warehouse_stock')
                                ->whereColumn('stock', '<=', 'min_stock');
                        });
                    }
                })
                ->whereNotExists(function ($query) use ($userId) {
                    $query->selectRaw('1')
                        ->from('product_notification_reads as pr')
                        ->whereColumn('pr.product_id', 'products.id')
                        ->where('pr.user_id', $userId)
                        ->whereColumn('pr.updated_at', '>=', 'products.updated_at');
                })
                ->orderByDesc('updated_at')
                ->limit(10)
                ->get(['products.id', 'title', DB::raw('COALESCE(warehouse_totals.warehouse_stock, products.stock) as warehouse_stock'), 'updated_at'])
                ->map(function ($product) {
                    return [
                        'id' => $product->id,
                        'title' => $product->title,
                        'stock' => (int) $product->warehouse_stock,
                        'time' => optional($product->updated_at)->diffForHumans(),
                    ];
                });

            $expiringBatchNotifications = ProductBatch::with('product:id,title')
                ->whereIn('warehouse_id', $warehouseIds)
                ->where('stock', '>', 0)
                ->whereNotNull('expired_at')
                ->whereBetween('expired_at', [now(), now()->addDays(30)])
                ->orderBy('expired_at')
                ->limit(10)
                ->get()
                ->map(function ($batch) {
                    return [
                        'id' => $batch->id,
                        'title' => $batch->product?->title,
                        'batch_number' => $batch->batch_number,
                        'stock' => (int) $batch->stock,
                        'time' => optional($batch->expired_at)->diffForHumans(),
                    ];
                });

            $payableAgingService = new PayableAgingService;
            $receivableService = new ReceivableService;

            $receivableNotifications = $receivableService->scopeQuery(Receivable::query(), $warehouseIds)
                ->whereNot('status', 'paid')
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<=', now()->addDays(3))
                ->orderBy('due_date')
                ->limit(5)
                ->get(['id', 'invoice', 'customer_id', 'due_date', 'total', 'paid', 'status'])
                ->map(function ($item) {
                    $remaining = max(0, ($item->total ?? 0) - ($item->paid ?? 0));

                    return [
                        'id' => $item->id,
                        'title' => "Piutang: {$item->invoice}",
                        'subtitle' => 'Sisa '.number_format($remaining, 0, ',', '.'),
                        // Whole days in the app's time zone, negative when past due; the screen words it.
                        'due_days' => (int) today()->diffInDays($item->due_date),
                        'status' => $item->status,
                        'aging_bucket' => $item->aging_bucket,
                    ];
                });

            $payableNotifications = $payableAgingService->scopeQuery(Payable::query(), $warehouseIds)
                ->whereNot('status', 'paid')
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<=', now()->addDays(3))
                ->orderBy('due_date')
                ->limit(5)
                ->get(['id', 'document_number', 'due_date', 'total', 'paid', 'status'])
                ->map(function ($item) {
                    $remaining = max(0, ($item->total ?? 0) - ($item->paid ?? 0));

                    return [
                        'id' => $item->id,
                        'title' => "Hutang: {$item->document_number}",
                        'subtitle' => 'Sisa '.number_format($remaining, 0, ',', '.'),
                        // Whole days in the app's time zone, negative when past due; the screen words it.
                        'due_days' => (int) today()->diffInDays($item->due_date),
                        'status' => $item->status,
                        'aging_bucket' => $item->aging_bucket,
                    ];
                });

            $activeShift = CashierShift::query()
                ->with('user:id,name', 'warehouse:id,code,name,outlet_id', 'warehouse.outlet')
                ->open()
                ->where('user_id', $userId)
                ->latest('opened_at')
                ->first();

            $activeOutlet = $outletAccess->activeOutlet($request);
            $availableOutlets = $outletAccess->accessibleOutlets($request->user());

            if ($activeShift) {
                $activeCashierShift = app(CashierShiftService::class)->summarizeForDisplay($activeShift);
                // The POS caches these to recompute an offline bill the way the server would (#418).
                $billSettings = app(BillSettingsService::class)->get($activeShift->warehouse?->outlet);
                $activeCashierShift['service_charge_rate'] = $billSettings['service_charge_rate'];
                $activeCashierShift['tax_kind'] = $billSettings['tax_kind'];
                $activeCashierShift['pb1_rate'] = $billSettings['pb1_rate'];
                // The offline POS says a queued counter order has no queue number (REQ-012 AC-11).
                $activeCashierShift['queue_number_enabled'] = app(QueueNumberSettingsService::class)->get($activeShift->warehouse?->outlet)['queue_enabled'];
            }

            $securityWarnings = ProductionSecurityBaseline::issues();

            $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
            if ($confirmedAt > 0) {
                $stepUpFreshUntil = now()
                    ->setTimestamp($confirmedAt + (int) config('auth.password_timeout', 900))
                    ->toISOString();
            }
        }

        $storeProfile = [
            'name' => 'Toko Anda',
            'logo' => null,
            'address' => '',
            'phone' => '',
            'email' => '',
            'website' => '',
            'city' => '',
        ];
        $outlet = $activeShift?->warehouse?->outlet;
        if (! $outlet && $request->user()) {
            $outlet = app(OutletAccessService::class)->activeOutlet($request);
        }

        if (Schema::hasTable('settings')) {
            $logo = Setting::getForOutlet('store_logo', $outlet);
            if ($logo && ! str_starts_with($logo, 'http') && ! str_starts_with($logo, '/storage')) {
                $logo = asset('storage/'.ltrim($logo, '/'));
            }

            $storeProfile = [
                'name' => Setting::getForOutlet('store_name', $outlet, 'Toko Anda'),
                'logo' => $logo,
                'address' => Setting::getForOutlet('store_address', $outlet, ''),
                'phone' => Setting::getForOutlet('store_phone', $outlet, ''),
                'email' => Setting::getForOutlet('store_email', $outlet, ''),
                'website' => Setting::getForOutlet('store_website', $outlet, ''),
                'city' => Setting::getForOutlet('store_city', $outlet, ''),
            ];

            $printerSettings = [
                'autoPrint' => Setting::getBoolForOutlet('printer_auto_print', $outlet, false),
                'paperSize' => Setting::getForOutlet('printer_paper_size', $outlet, '80mm'),
            ];
        } else {
            $printerSettings = [
                'autoPrint' => false,
                'paperSize' => '80mm',
            ];
        }

        return [
            ...parent::share($request),
            // Inertia 3 carries only Inertia::flash() data; pages read the session flash from this prop.
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'partReceipt' => $request->session()->get('partReceipt'),
                'queueWarning' => $request->session()->get('queueWarning'),
                'togetherReceipt' => $request->session()->get('togetherReceipt'),
                'readyScreenLink' => $request->session()->get('readyScreenLink'),
                'attendance' => $request->session()->get('attendance'),
            ],
            'auth' => [
                'user' => $request->user(),
                'permissions' => $request->user() ? $request->user()->getPermissions() : [],
                'super' => $request->user() ? $request->user()->isSuperAdmin() : false,
                'completedTours' => $request->user()?->completed_tours ?? [],
                'currentOutlet' => $activeOutlet?->only(['id', 'code', 'name']),
                'outlets' => $availableOutlets->map(fn (Outlet $outlet) => $outlet->only(['id', 'code', 'name']))->values(),
                'outletLocked' => (bool) $activeShift,
                // REQ-015: null hides the clock button; `open` is the user's open entry for the top bar.
                'attendance' => $request->user()?->can('attendance-clock') ? $this->attendanceBar($request->user()) : null,
            ],
            'locale' => [
                'current' => app()->getLocale(),
                'available' => ['id', 'en'],
                'names' => [
                    'id' => 'Indonesia',
                    'en' => 'English',
                ],
            ],
            'lowStockNotifications' => $lowStockNotifications,
            'expiringBatchNotifications' => $expiringBatchNotifications,
            'receivableNotifications' => $receivableNotifications,
            'payableNotifications' => $payableNotifications,
            'activeCashierShift' => $activeCashierShift,
            'storeProfile' => $storeProfile,
            'printerSettings' => $printerSettings,
            'pendingApprovalCount' => $pendingApprovalCount,
            'pendingDineOrdersCount' => $pendingDineOrdersCount,
            'appVersion' => config('app.version'),
            'security' => [
                'warnings' => $securityWarnings,
                'publicRegistrationEnabled' => config('security.auth.public_registration'),
                'stepUpFreshUntil' => $stepUpFreshUntil,
            ],
        ];
    }

    /** @return array{open: array{outlet: string, since: string}|null} */
    private function attendanceBar(User $user): array
    {
        $open = app(AttendanceService::class)->openEntry($user);

        return ['open' => $open ? [
            'outlet' => $open->outlet->name,
            'since' => AttendanceService::wibTime($open->clock_in_at),
        ] : null];
    }
}
