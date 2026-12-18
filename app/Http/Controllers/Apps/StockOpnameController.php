<?php

namespace App\Http\Controllers\Apps;

use App\Exports\StockOpnameTemplateExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreStockOpnameItemRequest;
use App\Http\Requests\StoreStockOpnameRequest;
use App\Http\Requests\UpdateStockOpnameItemRequest;
use App\Http\Requests\UpdateStockOpnameRequest;
use App\Imports\StockOpnameTemplateImport;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\OutletAccessService;
use App\Services\StockMutationService;
use App\Services\StockOpnameVarianceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;

class StockOpnameController extends Controller
{
    public function __construct(
        protected readonly StockMutationService $stockMutationService,
        protected readonly AuditLogService $auditLogService,
        protected readonly OutletAccessService $outletAccessService,
        protected readonly StockOpnameVarianceService $stockOpnameVarianceService
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'search' => $request->input('search'),
            'status' => $request->input('status'),
            'date_from' => $request->input('date_from'),
            'date_to' => $request->input('date_to'),
            'warehouse_id' => $request->input('warehouse_id'),
        ];

        $warehouseIds = $this->outletAccessService->warehousesFor($request->user())->pluck('id');
        $stockOpnames = StockOpname::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->with(['creator:id,name', 'finalizer:id,name', 'warehouse:id,code,name'])
            ->when($filters['search'], function ($query, $search) {
                $query->where(function ($builder) use ($search) {
                    $builder
                        ->where('code', 'like', '%'.$search.'%')
                        ->orWhere('notes', 'like', '%'.$search.'%');
                });
            })
            ->when($filters['status'], fn ($query, $status) => $query->where('status', $status))
            ->when($filters['date_from'], fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['date_to'], fn ($query, $date) => $query->whereDate('created_at', '<=', $date))
            ->when($filters['warehouse_id'], fn ($query, $warehouseId) => $query->where('warehouse_id', $warehouseId))
            ->withCount('items')
            ->latest()
            ->paginate($this->perPage())->withQueryString()
            ->withQueryString();

        $outlet = $this->outletAccessService->activeOutlet($request);
        $variance = $this->stockOpnameVarianceService->byMonth($outlet ? Warehouse::where('outlet_id', $outlet->id)->pluck('id')->all() : [], now());

        return Inertia::render('Dashboard/StockOpnames/Index', [
            'stockOpnames' => $stockOpnames,
            'filters' => $filters,
            'warehouses' => $this->outletAccessService->warehousesFor($request->user()),
            'variance' => $variance,
        ]);
    }

    public function create(): Response
    {
        $warehouses = $this->outletAccessService->warehousesFor(request()->user());

        return Inertia::render('Dashboard/StockOpnames/Create', [
            'warehouses' => $warehouses,
        ]);
    }

    public function store(StoreStockOpnameRequest $request): RedirectResponse
    {
        $this->ensureWarehouseAccess($request->user(), $request->validated('warehouse_id'));

        $stockOpname = StockOpname::create([
            'code' => $this->generateCode(),
            'warehouse_id' => $request->validated('warehouse_id'),
            'notes' => $request->validated('notes'),
            'status' => 'draft',
            'created_by' => $request->user()?->id,
        ]);

        return to_route('stock-opnames.show', $stockOpname);
    }

    public function show(Request $request, StockOpname $stockOpname): Response
    {
        $this->ensureWarehouseAccess($request->user(), $stockOpname->warehouse_id);
        $stockOpname->load([
            'creator:id,name',
            'finalizer:id,name',
            'items.product.category:id,name',
        ]);

        $productFilters = [
            'search' => $request->input('product_search', ''),
        ];

        $selectedProductIds = $stockOpname->items->pluck('product_id');

        $availableProducts = blank($productFilters['search'])
            ? collect()
            : Product::query()
                ->with('category:id,name')
                ->where(function ($builder) use ($productFilters) {
                    $builder
                        ->where('title', 'like', '%'.$productFilters['search'].'%')
                        ->orWhere('barcode', 'like', '%'.$productFilters['search'].'%')
                        ->orWhere('sku', 'like', '%'.$productFilters['search'].'%');
                })
                ->whereNotIn('id', $selectedProductIds)
                ->orderBy('title')
                ->limit(20)
                ->get()
                ->map(function ($product) use ($stockOpname) {
                    $pivotStock = 0;
                    if ($stockOpname->warehouse_id) {
                        $wh = $product->warehouses()->where('warehouse_id', $stockOpname->warehouse_id)->first();
                        $pivotStock = $wh?->pivot->stock ?? 0;
                    }

                    return [
                        ...$product->toArray(),
                        'warehouse_stock' => $pivotStock,
                    ];
                });

        return Inertia::render('Dashboard/StockOpnames/Show', [
            'stockOpname' => $stockOpname,
            'availableProducts' => $availableProducts,
            'productFilters' => $productFilters,
            'categories' => $stockOpname->isDraft()
                ? Category::query()
                    ->whereIn('id', DB::table('products')
                        ->join('product_warehouse', 'product_warehouse.product_id', '=', 'products.id')
                        ->where('product_warehouse.warehouse_id', $stockOpname->warehouse_id)
                        ->select('products.category_id'))
                    ->orderBy('name')
                    ->get(['id', 'name'])
                : [],
        ]);
    }

    public function update(UpdateStockOpnameRequest $request, StockOpname $stockOpname): RedirectResponse
    {
        $this->ensureWarehouseAccess($request->user(), $stockOpname->warehouse_id);
        $this->ensureDraft($stockOpname);

        DB::transaction(fn () => $this->lockDraft($stockOpname)->update($request->validated()));

        return back()->with('success', 'Catatan stock opname berhasil diperbarui.');
    }

    public function storeItem(StoreStockOpnameItemRequest $request, StockOpname $stockOpname): RedirectResponse
    {
        $this->ensureWarehouseAccess($request->user(), $stockOpname->warehouse_id);
        $this->ensureDraft($stockOpname);

        $product = Product::findOrFail($request->validated('product_id'));

        DB::transaction(function () use ($stockOpname, $product) {
            $locked = $this->lockDraft($stockOpname);

            if ($locked->items()->where('product_id', $product->id)->exists()) {
                throw ValidationException::withMessages([
                    'product_id' => 'Produk sudah ada di sesi stock opname ini.',
                ]);
            }

            $systemStock = 0;
            if ($locked->warehouse_id) {
                $wh = $product->warehouses()->where('warehouse_id', $locked->warehouse_id)->first();
                $systemStock = $wh?->pivot->stock ?? 0;
            }

            $locked->items()->create([
                'product_id' => $product->id,
                'system_stock' => $systemStock,
            ]);
        });

        return back()->with('success', 'Produk berhasil ditambahkan ke stock opname.');
    }

    public function updateItem(
        UpdateStockOpnameItemRequest $request,
        StockOpname $stockOpname,
        StockOpnameItem $item
    ): RedirectResponse {
        $this->ensureWarehouseAccess($request->user(), $stockOpname->warehouse_id);
        $this->ensureDraft($stockOpname);
        $this->ensureItemBelongsToOpname($stockOpname, $item);

        $validated = $request->validated();
        $physicalStock = $validated['physical_stock'] ?? null;
        $adjustmentReason = $validated['adjustment_reason'] ?? null;
        $count = StockOpnameItem::countAttributes($item->system_stock, $physicalStock, $adjustmentReason);

        if ($count['difference'] !== null && $count['difference'] !== 0 && blank($adjustmentReason)) {
            throw ValidationException::withMessages([
                'adjustment_reason' => 'Alasan adjustment wajib diisi jika ada selisih stok.',
            ]);
        }

        DB::transaction(function () use ($stockOpname, $item, $count) {
            $this->lockDraft($stockOpname);
            $item->update($count);
        });

        return back()->with('success', 'Item stock opname berhasil diperbarui.');
    }

    public function finalize(Request $request, StockOpname $stockOpname): RedirectResponse
    {
        $this->ensureWarehouseAccess($request->user(), $stockOpname->warehouse_id);

        $beforeStatus = $stockOpname->status;

        DB::transaction(function () use ($request, $stockOpname) {
            // Lock the session first, so an upload or edit that commits meanwhile is either applied here or refused, never lost.
            $locked = StockOpname::whereKey($stockOpname->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($locked);
            $locked->load('items.product');

            foreach ($locked->items as $item) {
                if ($item->difference !== null && $item->difference !== 0 && blank($item->adjustment_reason)) {
                    throw ValidationException::withMessages([
                        'finalize' => 'Masih ada item selisih yang belum memiliki alasan adjustment.',
                    ]);
                }
            }

            foreach ($locked->items as $item) {
                if ($item->physical_stock === null) {
                    continue;
                }

                $product = $item->product()->lockForUpdate()->first();

                if (! $product) {
                    continue;
                }

                $stockAfter = (int) $item->physical_stock;

                if ($locked->warehouse_id) {
                    // ponytail: opname is per-warehouse — only touch that warehouse's pivot, then recompute the legacy aggregate
                    $before = ProductWarehouse::where([
                        'product_id' => $product->id,
                        'warehouse_id' => $locked->warehouse_id,
                    ])->lockForUpdate()->first();

                    $stockBefore = (int) ($before?->stock ?? 0);

                    ProductWarehouse::updateOrCreate(
                        ['product_id' => $product->id, 'warehouse_id' => $locked->warehouse_id],
                        ['stock' => $stockAfter]
                    );

                    $product->update(['stock' => $product->stockTotal()]);
                } else {
                    $stockBefore = (int) $product->stock;
                    $product->update(['stock' => $stockAfter]);
                }

                $this->stockMutationService->recordStockOpnameAdjustment(
                    product: $product,
                    stockOpname: $locked,
                    stockBefore: $stockBefore,
                    stockAfter: $stockAfter,
                    reason: $item->adjustment_reason,
                    userId: $request->user()?->id,
                );
            }

            $locked->update([
                'status' => 'finalized',
                'finalized_by' => $request->user()?->id,
                'finalized_at' => now(),
            ]);
        });

        $stockOpname->refresh();
        $stockOpname->load('items.product');

        // Snapshot the cost at finalize so the variance report never revalues an old opname at today's price.
        $unitCosts = $this->stockOpnameVarianceService->snapshotUnitCosts($stockOpname);

        $this->auditLogService->log(
            event: 'stock.opname.finalized',
            module: 'stock',
            auditable: $stockOpname,
            description: 'Stock opname difinalisasi.',
            before: ['status' => $beforeStatus],
            after: ['status' => $stockOpname->status],
            meta: [
                'code' => $stockOpname->code,
                'notes' => $stockOpname->notes,
                'items' => $stockOpname->items->map(fn (StockOpnameItem $item) => [
                    'product_id' => $item->product_id,
                    'product_title' => $item->product?->title,
                    'stock_before' => (int) $item->system_stock,
                    'stock_after' => $item->physical_stock !== null ? (int) $item->physical_stock : null,
                    'difference' => $item->difference !== null ? (int) $item->difference : null,
                    'unit_cost' => $unitCosts[$item->product_id] ?? null,
                    'reason' => $item->adjustment_reason,
                    'reference' => $stockOpname->code,
                ])->values()->all(),
            ],
        );

        return back()->with('success', 'Stock opname berhasil difinalisasi.');
    }

    /** The counting sheet of a draft (REQ-016): the warehouse's products without their system stock. */
    public function downloadTemplate(Request $request, StockOpname $stockOpname)
    {
        $this->ensureWarehouseAccess($request->user(), $stockOpname->warehouse_id);
        $this->ensureDraft($stockOpname, 'messages.stock.opname_template.finalized');

        $categoryId = $request->validate(['category_id' => ['nullable', 'integer', 'exists:categories,id']])['category_id'] ?? null;
        $warehouseName = Warehouse::query()->whereKey($stockOpname->warehouse_id)->value('name');
        $fileName = 'stock-opname-'.$stockOpname->code.($warehouseName ? '-'.Str::slug($warehouseName) : '').'.xlsx';

        return Excel::download(new StockOpnameTemplateExport($stockOpname, $categoryId), $fileName);
    }

    /**
     * Fills the draft from a counted template, all or nothing: the whole file is checked first, then applied in
     * one transaction. Stock itself is untouched here; it changes at finalize.
     */
    public function uploadTemplate(Request $request, StockOpname $stockOpname): RedirectResponse
    {
        $this->ensureWarehouseAccess($request->user(), $stockOpname->warehouse_id);
        $this->ensureDraft($stockOpname, 'messages.stock.opname_template.finalized');

        $tooBig = __('messages.stock.opname_template.file.too_big');
        $notXlsx = __('messages.stock.opname_template.file.not_xlsx');
        $request->validate(['file' => ['required', 'file', 'extensions:xlsx', 'max:2048']], [
            'file.required' => __('messages.stock.opname_template.file.required'),
            'file.file' => $notXlsx,
            'file.extensions' => $notXlsx,
            'file.max' => $tooBig,
            'file.uploaded' => $tooBig,
        ]);

        $file = $request->file('file');
        $parsed = (new StockOpnameTemplateImport)->read($file);
        $summary = DB::transaction(fn () => $this->applyTemplate($stockOpname, $parsed, mb_substr($file->getClientOriginalName(), 0, 255)));

        return to_route('stock-opnames.show', $stockOpname)
            ->with('success', __('messages.stock.opname_template.summary', $summary));
    }

    /**
     * @param  array{rows: array<int, array{id: ?int, physical: ?int, note: ?string}>, errors: array<int, list<string>>}  $parsed
     * @return array{filled: int, added: int, missing: int}
     */
    protected function applyTemplate(StockOpname $stockOpname, array $parsed, string $fileName): array
    {
        // The row lock makes an upload that races a finalize lose cleanly; the draft check is repeated under it.
        $locked = StockOpname::whereKey($stockOpname->id)->lockForUpdate()->firstOrFail();
        $this->ensureDraft($locked, 'messages.stock.opname_template.finalized');

        ['rows' => $rows, 'errors' => $errors] = $parsed;
        $ids = collect($rows)->pluck('id')->filter()->unique()->all();
        $known = Product::whereIn('id', $ids)->pluck('id')->flip();
        $stocks = ProductWarehouse::where('warehouse_id', $locked->warehouse_id)->whereIn('product_id', $ids)->pluck('stock', 'product_id');
        foreach ($rows as $row => $line) {
            if ($line['id'] !== null && ! $known->has($line['id'])) {
                $errors[$row][] = __('messages.stock.opname_template.row.unknown_id');
            } elseif ($line['id'] !== null && ! $stocks->has($line['id'])) {
                $errors[$row][] = __('messages.stock.opname_template.row.not_in_warehouse');
            }
        }
        if ($errors !== []) {
            $this->refuseRows($errors);
        }

        $items = $locked->items()->get()->keyBy('product_id');
        $now = now();
        $new = [];
        foreach ($rows as $line) {
            $item = $items->get($line['id']);
            if ($item) {
                // An empty Catatan keeps the reason the item already has.
                $item->fill(StockOpnameItem::countAttributes($item->system_stock, $line['physical'], $line['note'] ?? $item->adjustment_reason));
                $item->save();

                continue;
            }

            $systemStock = (int) $stocks[$line['id']];
            $new[] = [
                'stock_opname_id' => $locked->id,
                'product_id' => $line['id'],
                'system_stock' => $systemStock,
                ...StockOpnameItem::countAttributes($systemStock, $line['physical'], $line['note']),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($new, 500) as $chunk) {
            StockOpnameItem::insert($chunk);
        }

        $this->auditLogService->log(
            event: 'stock.opname.template_uploaded',
            module: 'stock',
            auditable: $locked,
            description: 'Hasil hitung stock opname diunggah dari template Excel.',
            meta: [
                'code' => $locked->code,
                'warehouse_id' => $locked->warehouse_id,
                'warehouse' => Warehouse::query()->whereKey($locked->warehouse_id)->value('name'),
                'file_name' => $fileName,
                'rows_filled' => count($rows),
                'items_added' => count($new),
            ],
        );

        return [
            'filled' => count($rows),
            'added' => count($new),
            'missing' => $locked->items()
                ->where('difference', '!=', 0)
                ->where(fn ($query) => $query->whereNull('adjustment_reason')->orWhere('adjustment_reason', ''))
                ->count(),
        ];
    }

    /** One message per bad row (AC-10: every row number and cause), keyed `rows.<Excel row>`. */
    protected function refuseRows(array $errors): never
    {
        ksort($errors);
        $messages = [];
        foreach ($errors as $row => $causes) {
            $messages["rows.{$row}"] = __('messages.stock.opname_template.row.line', ['row' => $row, 'causes' => implode('; ', $causes)]);
        }

        throw ValidationException::withMessages($messages);
    }

    /** @param  string  $messageKey  the refusal shown for a finalized session; the template endpoints use their own wording (AC-14) */
    /** Re-read the session under a row lock and require draft, so an edit cannot land on one finalized meanwhile (#792). */
    protected function lockDraft(StockOpname $stockOpname): StockOpname
    {
        $locked = StockOpname::whereKey($stockOpname->id)->lockForUpdate()->firstOrFail();
        $this->ensureDraft($locked);

        return $locked;
    }

    protected function ensureDraft(StockOpname $stockOpname, string $messageKey = 'messages.stock.opname_final_edit'): void
    {
        if (! $stockOpname->isDraft()) {
            throw ValidationException::withMessages([
                'stock_opname' => __($messageKey),
            ]);
        }
    }

    protected function ensureWarehouseAccess($user, ?int $warehouseId): void
    {
        $warehouse = $warehouseId ? Warehouse::findOrFail($warehouseId) : null;
        abort_unless($this->outletAccessService->canUseWarehouse($user, $warehouse), 403);
    }

    protected function ensureItemBelongsToOpname(StockOpname $stockOpname, StockOpnameItem $item): void
    {
        if ($item->stock_opname_id !== $stockOpname->id) {
            abort(404);
        }
    }

    protected function generateCode(): string
    {
        do {
            $code = 'SO-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
        } while (StockOpname::where('code', $code)->exists());

        return $code;
    }
}
