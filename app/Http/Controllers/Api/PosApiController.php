<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ShiftCloseBlockedException;
use App\Http\Controllers\Controller;
use App\Http\Resources\CartResource;
use App\Http\Resources\CashierShiftResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\TransactionResource;
use App\Http\Traits\ApiResponder;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\DiscountApprovalLog;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\CheckoutPreviewService;
use App\Services\CheckoutService;
use App\Services\MenuSoldOutService;
use App\Services\Modifiers\ModifierSelection;
use App\Services\OfflineSaleCartService;
use App\Services\OutletAccessService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\PriceListService;
use App\Services\TransactionTenderService;
use App\Services\UnitConversionService;
use App\Support\Checkout\CheckoutContext;
use App\Support\Checkout\CheckoutFingerprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PosApiController extends Controller
{
    use ApiResponder;

    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly CheckoutPreviewService $checkoutPreviewService,
        private readonly UnitConversionService $unitConversionService,
        private readonly PriceListService $priceListService,
        private readonly TransactionTenderService $tenderService,
        private readonly OutletAccessService $outletAccessService,
        private readonly CheckoutService $checkoutService,
        private readonly OfflineSaleCartService $offlineCarts,
        private readonly MenuSoldOutService $menuSoldOut,
    ) {}

    /**
     * GET /api/v1/pos/shift
     * Current active shift (or null).
     */
    public function currentShift(Request $request): JsonResponse
    {
        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);

        return $this->ok([
            'shift' => $shift ? new CashierShiftResource($shift->load('warehouse')) : null,
        ]);
    }

    /**
     * POST /api/v1/pos/shift/open
     * Open a cashier shift.
     */
    public function openShift(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'opening_cash' => ['required', 'numeric', 'min:0'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $warehouseId = $validated['warehouse_id'] ?? null;
        if (! $warehouseId) {
            $warehouse = $this->outletAccessService->salesWarehousesFor($request->user())->first();
            $warehouseId = $warehouse?->id;
        }

        if (! $this->outletAccessService->canSellAtWarehouse(
            $request->user(),
            $warehouseId ? Warehouse::find($warehouseId) : null
        )) {
            return $this->forbidden('Outlet tidak dapat digunakan oleh pengguna ini.');
        }

        try {
            $shift = $this->cashierShiftService->openShift(
                cashier: $request->user(),
                actor: $request->user(),
                openingCash: (int) $validated['opening_cash'],
                notes: $validated['notes'] ?? null,
                warehouseId: $warehouseId,
            );
        } catch (ValidationException $e) {
            return $this->validationError($e->errors(), $e->getMessage());
        }

        return $this->created(
            new CashierShiftResource($shift->load('warehouse')),
            'Shift kasir berhasil dibuka'
        );
    }

    /**
     * POST /api/v1/pos/shift/close
     * Close the active shift with actual cash count.
     */
    public function closeShift(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'closing_cash' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);

        if (! $shift) {
            return $this->error('Tidak ada shift aktif.', 422);
        }

        try {
            $closed = $this->cashierShiftService->closeShift(
                shift: $shift,
                actor: $request->user(),
                actualCash: (int) $validated['closing_cash'],
                closeNotes: $validated['notes'] ?? null,
            );
        } catch (ShiftCloseBlockedException $e) {
            return $this->error($e->getMessage(), 422, [...$e->errors(), 'blockers' => $e->blockers]);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->ok(
            new CashierShiftResource($closed->load('warehouse')),
            'Shift kasir berhasil ditutup'
        );
    }

    /**
     * GET /api/v1/pos/products?search=&category_id=&page=&per_page=
     * Searchable product list (for the POS picker).
     */
    public function products(Request $request): JsonResponse
    {
        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $warehouseId = $shift?->warehouse_id;

        $products = Product::query()
            ->with('category')
            ->forPos($warehouseId)
            ->when($request->string('search')->toString(), function ($q, $search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('title', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%");
                });
            })
            ->when($request->integer('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->latest()
            ->paginate($this->perPage());

        // One read for the whole page, not one per product (REQ-014).
        $marked = $this->menuSoldOut->markedIds($shift?->warehouse?->outlet, $products->pluck('id'));

        // Attach warehouse stock if shift is active
        $products->through(function (Product $product) use ($warehouseId, $marked) {
            $data = (new ProductResource($product))->resolve();
            $data['stock'] = $product->stockIn($warehouseId);
            $data['sold_out'] = ($product->is_composite && $data['stock'] < 1) || isset($marked[$product->id]);
            $data['sell_price'] = $product->is_composite ? $product->compositeSellPrice() : $data['sell_price'];

            return $data;
        });

        return $this->paginated($products);
    }

    /**
     * POST /api/v1/pos/products/scan
     * Scan barcode → return product with warehouse stock.
     */
    public function scan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => ['required', 'string'],
        ]);

        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $warehouseId = $shift?->warehouse_id;

        $product = Product::whereRaw('LOWER(barcode) = ?', [strtolower($validated['barcode'])])
            ->where('is_raw_material', false)
            ->when($warehouseId, fn ($q) => $q->where(fn ($q) => $q->where('is_composite', true)
                ->orWhereHas('warehouses', fn ($w) => $w->where('product_warehouse.warehouse_id', $warehouseId))))
            ->first();

        if (! $product) {
            return $this->notFound('Produk dengan barcode tersebut tidak ditemukan.');
        }

        $data = (new ProductResource($product->load('category')))->resolve();
        $data['stock'] = $product->stockIn($warehouseId);
        if ($product->is_composite) {
            $data['sell_price'] = $product->compositeSellPrice();
        }
        $data['units'] = $product->units()->get()->map(fn ($u) => [
            'id' => $u->id,
            'name' => $u->name,
            'conversion_factor' => (float) $u->pivot->conversion_factor,
        ]);

        return $this->ok($data, 'Produk ditemukan');
    }

    /**
     * GET /api/v1/pos/cart
     * Current active cart.
     */
    public function cart(Request $request): JsonResponse
    {
        $carts = Cart::with('product', 'unit')
            ->where('cashier_id', $request->user()->id)
            ->active()
            ->latest()
            ->get();

        $customer = $request->integer('customer_id')
            ? Customer::find($request->integer('customer_id'))
            : null;

        $checkout = $this->checkoutPreviewService->checkout($request->user(), $customer, [
            'manual_discount' => (int) $request->integer('discount', 0),
            'shipping_cost' => (int) $request->integer('shipping_cost', 0),
            'redeem_points' => (int) $request->integer('redeem_points', 0),
            'order_type' => $request->query('order_type'),
        ], $carts);

        return $this->ok([
            'items' => CartResource::collection($carts),
            'summary' => [
                'subtotal' => (float) data_get($checkout, 'summary.subtotal', 0), 'subtotal_after_promo' => (float) data_get($checkout, 'summary.subtotal_after_promo', 0),
                'discount_total' => (float) data_get($checkout, 'summary.discount_total', 0),
                'voucher_discount' => (float) data_get($checkout, 'summary.voucher_discount_total', 0),
                'loyalty_discount' => (float) data_get($checkout, 'summary.loyalty_discount_total', 0),
                'manual_discount' => (float) data_get($checkout, 'summary.manual_discount_total', 0),
                'shipping_cost' => (float) $request->integer('shipping_cost', 0),
                'service_charge' => (int) data_get($checkout, 'summary.service_charge', 0),
                'tax_kind' => data_get($checkout, 'summary.tax_kind'),
                'tax_rate' => (float) data_get($checkout, 'summary.tax_rate', 0),
                'tax_total' => (float) data_get($checkout, 'summary.tax_total', 0),
                'tax_included' => (int) data_get($checkout, 'summary.tax_included', 0), 'tax_included_rate' => data_get($checkout, 'summary.tax_included_rate'),
                'grand_total' => (float) data_get($checkout, 'summary.grand_total', 0),
                'points_earned' => (int) data_get($checkout, 'summary.points_earned', 0),
                'available_points' => (int) data_get($checkout, 'customer.available_points', 0),
            ],
        ]);
    }

    /**
     * POST /api/v1/pos/cart
     * Add product to cart.
     */
    public function addToCart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'qty' => ['required', 'numeric', 'min:0.01'],
            'unit_id' => ['nullable', 'integer', 'exists:units,id'],
        ]);

        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);

        if (! $shift) {
            return $this->error('Shift kasir belum dibuka.', 422);
        }

        $warehouseId = $shift->warehouse_id;
        $outlet = $shift->loadMissing('warehouse.outlet')->warehouse?->outlet;

        $product = Product::find($validated['product_id']);
        $inCart = Cart::baseQtyInCart($request->user()->id, (int) $validated['product_id']);

        if (! $product) {
            return $this->notFound('Produk tidak ditemukan.');
        }

        if ($product->is_raw_material) {
            return $this->error('Bahan baku tidak dapat dijual.', 422);
        }

        if ($this->menuSoldOut->markedIds($outlet, [$product->id])) {
            return $this->error(__('messages.menu_sold_out.refused', ['menu' => $product->title]), 422);
        }

        if ($product->is_composite) {
            $product->load('components');
            foreach ($product->components as $component) {
                $needed = (float) $component->pivot->qty * ($validated['qty'] + $inCart);
                $avail = (int) ($component->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0);
                if ($avail < $needed) {
                    return $this->error("Stok {$component->title} tidak mencukupi.", 422);
                }
            }
            $sellPrice = $product->compositeSellPrice();
            $unitId = null;
            $conversionFactor = 1;
        } else {
            $baseUnitId = $product->baseUnit()?->id;
            $unitId = (int) ($validated['unit_id'] ?? $baseUnitId ?? 1);

            if (isset($validated['unit_id']) && ! $product->units()->whereKey($unitId)->exists()) {
                return $this->error('Satuan tidak valid untuk produk ini.', 422);
            }

            $baseQty = $this->unitConversionService->toBaseUnit($product, $unitId, $validated['qty']);

            $availableStock = $warehouseId
                ? (int) ($product->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
                : (int) $product->stock;

            if ($availableStock < $baseQty + $inCart) {
                return $this->error("Stok tidak mencukupi. Tersedia: {$availableStock}", 422);
            }

            $sellPrice = $this->unitConversionService->getSellPrice($product, $unitId);
            $pu = $product->units()->where('unit_id', $unitId)->first();
            $conversionFactor = $pu?->pivot->conversion_factor ?? 1;
        }

        // The mobile channel has no modifier panel: a menu with groups gets its required defaults (decision 13).
        $defaults = ModifierSelection::defaultsLine($product, $outlet, $warehouseId);

        $cart = Cart::with('product')
            ->where('product_id', $validated['product_id'])
            ->where(['unit_id' => $unitId, 'line_key' => $defaults['line_key']]) // never into a web line that carries options or a note
            ->where('cashier_id', $request->user()->id)
            ->active()
            ->first();

        if ($cart) {
            $cart->increment('qty', $validated['qty']);
            // The options are resolved again on every add, so an option price that changed since the first add is
            // charged at today's price on the merged line, never the price it had then (#418 review).
            $cart->price = ($sellPrice + $defaults['total']) * $cart->qty;
            $cart->modifier_total = $defaults['total'];
            $cart->save();
        } else {
            $cart = Cart::create([
                'cashier_id' => $request->user()->id,
                'warehouse_id' => $warehouseId,
                'product_id' => $validated['product_id'],
                'unit_id' => $unitId,
                'conversion_factor' => $conversionFactor,
                'qty' => $validated['qty'],
                'price' => ($sellPrice + $defaults['total']) * $validated['qty'],
                'note' => null,
                'line_key' => $defaults['line_key'],
                'modifier_option_ids' => $defaults['option_ids'] ?: null,
                'modifier_total' => $defaults['total'],
            ]);
        }

        return $this->ok(
            new CartResource($cart->load('product', 'unit')),
            'Produk ditambahkan ke keranjang'
        );
    }

    /**
     * PUT /api/v1/pos/cart/{cart}
     * Update cart quantity.
     */
    public function updateCart(Request $request, Cart $cart): JsonResponse
    {
        $validated = $request->validate([
            'qty' => ['required', 'numeric', 'min:0.01'],
        ]);

        if ($cart->cashier_id !== $request->user()->id) {
            return $this->forbidden('Bukan keranjang milik Anda.');
        }

        $shift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);

        if (! $shift) {
            return $this->error('Shift kasir belum dibuka.', 422);
        }

        $warehouseId = $shift->warehouse_id;

        $product = $cart->product;

        $baseQty = $product->is_composite
            ? (int) ceil($validated['qty'])
            : $this->unitConversionService->toBaseUnit($product, $cart->unit_id, $validated['qty']);
        $availableStock = $product->stockIn($warehouseId);
        $otherRows = Cart::baseQtyInCart($request->user()->id, $cart->product_id, $cart->id);

        if ($availableStock < $baseQty + $otherRows) {
            return $this->error("Stok tidak mencukupi. Tersedia: {$availableStock}", 422);
        }

        $cart->qty = $validated['qty'];
        $cart->price = $product->is_composite
            ? $product->compositeSellPrice() * $validated['qty']
            : $this->unitConversionService->getSellPrice($product, $cart->unit_id) * $validated['qty'];
        $cart->update(['price' => $cart->price + $cart->modifier_total * $validated['qty']]);

        return $this->ok(new CartResource($cart->load('product', 'unit')), 'Keranjang diperbarui');
    }

    /**
     * DELETE /api/v1/pos/cart/{cart}
     * Remove item from cart.
     */
    public function removeFromCart(Request $request, Cart $cart): JsonResponse
    {
        if ($cart->cashier_id !== $request->user()->id) {
            return $this->forbidden('Bukan keranjang milik Anda.');
        }

        $cart->delete();

        return $this->noContent();
    }

    /**
     * POST /api/v1/pos/cart/clear
     * Clear active cart.
     */
    public function clearCart(Request $request): JsonResponse
    {
        Cart::where('cashier_id', $request->user()->id)->active()->delete();

        return $this->ok(null, 'Keranjang dikosongkan');
    }

    /**
     * POST /api/v1/pos/hold
     * Hold current cart.
     */
    public function holdCart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:50'],
        ]);

        $userId = $request->user()->id;
        $activeCarts = Cart::where('cashier_id', $userId)->active()->get();

        if ($activeCarts->isEmpty()) {
            return $this->error('Keranjang kosong, tidak ada yang bisa ditahan.', 422);
        }

        $holdId = 'HOLD-'.strtoupper(Str::random(10));
        $label = $validated['label'] ?? 'Transaksi '.now()->format('H:i');

        Cart::where('cashier_id', $userId)->active()->update([
            'hold_id' => $holdId,
            'hold_label' => $label,
            'held_at' => now(),
        ]);

        return $this->ok(['hold_id' => $holdId, 'label' => $label], 'Transaksi ditahan');
    }

    /**
     * GET /api/v1/pos/holds
     * List held carts.
     */
    public function heldCarts(Request $request): JsonResponse
    {
        $held = Cart::with('product:id,title,sell_price,image')
            ->where('cashier_id', $request->user()->id)
            ->held()
            ->get()
            ->groupBy('hold_id')
            ->map(function ($items, $holdId) {
                $first = $items->first();

                return [
                    'hold_id' => $holdId,
                    'label' => $first->hold_label,
                    'held_at' => optional($first->held_at)->toISOString(),
                    'items_count' => (int) $items->sum('qty'),
                    'total' => (float) $items->sum('price'),
                ];
            })
            ->values();

        return $this->ok(['holds' => $held]);
    }

    /**
     * POST /api/v1/pos/holds/{holdId}/resume
     * Resume a held cart.
     */
    public function resumeHold(Request $request, string $holdId): JsonResponse
    {
        $userId = $request->user()->id;

        $activeCount = Cart::where('cashier_id', $userId)->active()->count();
        if ($activeCount > 0) {
            return $this->error('Selesaikan atau tahan transaksi aktif terlebih dahulu.', 422);
        }

        $held = Cart::where('cashier_id', $userId)->forHold($holdId)->get();
        if ($held->isEmpty()) {
            return $this->notFound('Transaksi ditahan tidak ditemukan.');
        }

        Cart::where('cashier_id', $userId)->forHold($holdId)->update([
            'hold_id' => null,
            'hold_label' => null,
            'held_at' => null,
        ]);

        return $this->ok(null, 'Transaksi dilanjutkan');
    }

    /**
     * DELETE /api/v1/pos/holds/{holdId}
     * Delete a held cart.
     */
    public function deleteHold(Request $request, string $holdId): JsonResponse
    {
        $deleted = Cart::where('cashier_id', $request->user()->id)->forHold($holdId)->delete();

        if ($deleted === 0) {
            return $this->notFound('Transaksi ditahan tidak ditemukan.');
        }

        return $this->noContent();
    }

    /**
     * POST /api/v1/pos/checkout
     * Complete a transaction. Supports cash, pay_later, and payment gateways.
     */
    public function checkout(Request $request, PaymentGatewayManager $paymentGatewayManager, string $pointsShortfall = 'cap', bool $offlineSync = false): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer_voucher_id' => ['nullable', 'integer', 'exists:customer_vouchers,id'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'shipping_cost' => ['nullable', 'integer', 'min:0'],
            'redeem_points' => ['nullable', 'integer', 'min:0'],
            'cash' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:cash,bank_transfer,midtrans,xendit,qris,pay_later'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'due_date' => ['nullable', 'date'],
            'customer_npwp' => ['nullable', 'string', 'max:50'],
            'order_type' => ['nullable', 'in:in_store,takeaway,delivery'],
            'order_name' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:1000'],
            'tenders' => ['nullable', 'array', 'max:2'],
            'tenders.*.method' => ['required', 'string'],
            'tenders.*.amount' => ['required', 'integer', 'min:1'],
            'tenders.*.cash_received' => ['nullable', 'integer', 'min:0'],
            'tenders.*.bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'client_uuid' => ['nullable', 'uuid'],
            'sync_fingerprint' => ['nullable', 'string', 'max:64'],
        ]);

        $paymentMethod = $validated['payment_method'] ?? 'cash';
        $isPayLater = $paymentMethod === 'pay_later';
        $tenderInput = $validated['tenders'] ?? [];
        $useTenders = ! $isPayLater && $tenderInput !== [];
        $paymentGateway = ! $isPayLater && $paymentMethod !== 'cash' ? $paymentMethod : null;
        $activeShift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $activeShift?->load('warehouse.outlet');
        $outlet = $activeShift?->warehouse?->outlet;

        $customer = isset($validated['customer_id']) ? Customer::find($validated['customer_id']) : null;

        if ($isPayLater) {
            if (! $outlet || ! Setting::getBoolForOutlet('pay_later_enabled', $outlet)) {
                throw ValidationException::withMessages(['pay_later' => 'Bayar belakangan tidak aktif di outlet ini']);
            }

            // A guest has no customer record to chase, so the note must say who owes.
            if (! $customer && mb_strlen(trim((string) ($validated['note'] ?? ''))) < 2) {
                throw ValidationException::withMessages(['note' => 'Catatan minimal 2 karakter wajib diisi untuk bayar belakangan tanpa pelanggan.']);
            }

            if ($customer?->may_buy_on_credit && ! $request->filled('due_date')) {
                return $this->error('Tanggal jatuh tempo wajib diisi untuk nota barang.', 422);
            }
        }

        if ($paymentGateway) {
            $paymentSetting = PaymentSetting::forOutlet($outlet);
            $gatewayReady = $paymentSetting && ($paymentGateway === 'qris'
                ? $paymentSetting->isGatewayReady(PaymentSetting::GATEWAY_MIDTRANS)
                    || $paymentSetting->isGatewayReady(PaymentSetting::GATEWAY_XENDIT)
                : $paymentSetting->isGatewayReady($paymentGateway));

            if (! $gatewayReady) {
                return $this->error('Gateway pembayaran belum dikonfigurasi.', 422);
            }
        }

        $isCashPayment = ! $paymentGateway && ! $isPayLater && ! $useTenders;
        $cashAmount = $isCashPayment ? max(0, (int) $validated['cash'] ?? 0) : 0;
        $voucher = isset($validated['customer_voucher_id']) ? CustomerVoucher::find($validated['customer_voucher_id']) : null;
        $manualDiscount = max(0, (int) ($validated['discount'] ?? 0));

        $context = new CheckoutContext(
            userId: $request->user()->id,
            customer: $customer,
            voucher: $voucher,
            manualDiscount: $manualDiscount,
            shippingCost: max(0, (int) ($validated['shipping_cost'] ?? 0)),
            requestedRedeemPoints: max(0, (int) ($validated['redeem_points'] ?? 0)),
            isPayLater: $isPayLater,
            dueDate: $validated['due_date'] ?? null,
            orderType: $validated['order_type'] ?? null,
            orderName: $validated['order_name'] ?? null,
            note: isset($validated['note']) ? trim($validated['note']) ?: null : null,
            customerNpwp: $validated['customer_npwp'] ?? null,
            isCashPayment: $isCashPayment,
            cashAmount: $cashAmount,
            paymentGateway: $paymentGateway,
            useTenders: $useTenders,
            tenderInput: $tenderInput,
            outlet: $outlet,
            bankAccountId: $validated['bank_account_id'] ?? null,
            clientUuid: $validated['client_uuid'] ?? null,
            syncFingerprint: $validated['sync_fingerprint'] ?? null,
            // Internal only: set by syncOne() so offline flush never consumes live carts.
            onlyCartIds: array_map('intval', (array) $request->input('only_cart_ids', [])) ?: null,
            // Set by the caller: the token API caps a short redemption; an offline sync caps it and audits (#612 A1).
            pointsShortfall: $pointsShortfall,
            offlineSync: $offlineSync,
        );

        try {
            $result = $this->checkoutService->execute($context);
            $transaction = $result->transaction;
        } catch (ValidationException $e) {
            return $this->validationError($e->errors(), $e->getMessage());
        } catch (HttpException $e) {
            // ponytail: legacy 422 for empty cart surfaces as a clean JSON error
            if ($e->getMessage() === 'Keranjang kosong.') {
                return $this->error('Keranjang kosong.', 422);
            }

            throw $e;
        }

        // Discount approval flow
        if ($transaction->discount > 0 && $transaction->needsDiscountApproval()) {
            $transaction->update([
                'discount_approval_status' => 'pending',
                'payment_status' => 'pending_approval',
            ]);

            DiscountApprovalLog::create([
                'transaction_id' => $transaction->id,
                'cashier_id' => $request->user()->id,
                'requested_discount' => $manualDiscount,
                'status' => 'pending',
            ]);

            return $this->ok(
                new TransactionResource($transaction->load('details.product', 'customer', 'cashier', 'tenders')),
                'Transaksi menunggu approval supervisor.',
                202, ['queue_warning' => $result->queueWarning]
            );
        }

        // Payment gateway
        if ($useTenders) {
            $gatewayTenders = $transaction->tenders()
                ->whereIn('method', [TransactionTender::METHOD_MIDTRANS, TransactionTender::METHOD_XENDIT, TransactionTender::METHOD_QRIS])
                ->where('payment_status', TransactionTender::STATUS_PENDING)
                ->get();

            try {
                $paymentSetting ??= PaymentSetting::forOutlet($outlet);
                foreach ($gatewayTenders as $tender) {
                    $paymentResponse = $paymentGatewayManager->createTenderPayment($transaction, $tender, $paymentSetting);
                    $tender->update([
                        'payment_reference' => $paymentResponse['reference'] ?? null,
                        'payment_url' => $paymentResponse['payment_url'] ?? null,
                        'qr_string' => $paymentResponse['qr_string'] ?? null,
                    ]);
                }

                if ($gatewayTenders->count() === 1) {
                    $transaction->update($gatewayTenders->first()->only(['payment_reference', 'payment_url', 'qr_string']));
                }
            } catch (\Throwable $e) {
                // Gateway failure — transaction still valid, just no payment URL
                $transaction->update(['payment_status' => 'pending']);
            }
        } elseif ($paymentGateway) {
            try {
                $paymentResponse = $paymentGateway === 'qris'
                    ? $paymentGatewayManager->createQrisPayment($transaction, $paymentSetting)
                    : $paymentGatewayManager->createPayment($transaction, $paymentGateway, $paymentSetting);

                $transaction->update([
                    'payment_method' => $paymentGateway === 'qris'
                        ? ($paymentResponse['raw']['payment_type'] ?? 'qris')
                        : $paymentGateway,
                    'payment_reference' => $paymentResponse['reference'] ?? null,
                    'payment_url' => $paymentResponse['payment_url'] ?? null,
                    'qr_string' => $paymentResponse['qr_string'] ?? null,
                ]);
            } catch (\Throwable $e) {
                // Gateway failure — transaction still valid, just no payment URL
                $transaction->update(['payment_status' => 'pending']);
            }
        }

        $resource = new TransactionResource($transaction->load('details.product', 'customer', 'cashier', 'warehouse', 'tenders'));

        if ($paymentGateway === 'qris') {
            $data = $resource->toArray(request());
            $data['payment_method'] = $transaction->payment_method;

            return $this->created($data, 'Transaksi berhasil — scan QR untuk membayar', ['queue_warning' => $result->queueWarning]);
        }

        return $this->created($resource, 'Transaksi berhasil', ['queue_warning' => $result->queueWarning]);
    }

    /**
     * POST /api/v1/pos/transactions/sync
     * Flush offline-queued transactions. Each item carries its own items[]
     * because server-side carts do not exist while offline. Prices are
     * revalidated server-side; the client grand_total is ignored.
     */
    public function syncTransactions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'transactions' => ['required', 'array', 'max:50'],
            'transactions.*.client_uuid' => ['required', 'uuid'],
            'transactions.*.customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'transactions.*.customer_voucher_id' => ['nullable', 'integer', 'exists:customer_vouchers,id'],
            'transactions.*.discount' => ['nullable', 'integer', 'min:0'],
            'transactions.*.shipping_cost' => ['nullable', 'integer', 'min:0'],
            'transactions.*.redeem_points' => ['nullable', 'integer', 'min:0'],
            'transactions.*.cash' => ['nullable', 'numeric', 'min:0'],
            'transactions.*.payment_method' => ['nullable', 'in:cash,pay_later,bank_transfer'],
            'transactions.*.bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'transactions.*.pay_later' => ['nullable', 'boolean'],
            'transactions.*.add_on_to' => ['nullable', 'string'],
            'transactions.*.due_date' => ['nullable', 'date'],
            'transactions.*.order_type' => ['nullable', 'in:in_store,takeaway,delivery'],
            'transactions.*.order_name' => ['nullable', 'string', 'max:20'],
            'transactions.*.note' => ['nullable', 'string', 'max:1000'],
            'transactions.*.cart_ids' => ['nullable', 'array'],
            'transactions.*.cart_ids.*' => ['integer'],
            'transactions.*.items' => ['required', 'array', 'min:1'],
            'transactions.*.items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'transactions.*.items.*.qty' => ['required', 'numeric', 'min:0.01'],
            'transactions.*.items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'transactions.*.items.*.modifier_option_ids' => ['nullable', 'array', 'max:50'],
            'transactions.*.items.*.modifier_option_ids.*' => ['integer'],
            'transactions.*.items.*.note' => ['nullable', 'string', 'max:100'],
            'transactions.*.items.*.line_key' => ['nullable', 'string', 'max:40'],
        ]);

        $results = [];

        foreach ($validated['transactions'] as $index => $payload) {
            $uuid = $payload['client_uuid'];
            $fingerprint = CheckoutFingerprint::fromSyncPayload($payload);

            // Idempotency: already synced?
            if ($existing = Transaction::where('client_uuid', $uuid)->first()) {
                $existingFingerprint = $existing->sync_fingerprint;

                if (! $existingFingerprint || $existingFingerprint === $fingerprint) {
                    Cart::discardQueued($payload['cart_ids'] ?? [], $request->user()->id);
                }

                $results[] = array_merge([
                    'client_uuid' => $uuid,
                    'status' => ($existingFingerprint && $existingFingerprint !== $fingerprint)
                        ? 'conflict'
                        : 'duplicate',
                    'transaction_id' => $existing->id,
                    'invoice' => $existing->invoice,
                ], $existingFingerprint && $existingFingerprint !== $fingerprint ? [
                    'reason' => 'UUID sudah dipakai dengan payload berbeda.',
                ] : []);

                continue;
            }

            $response = $this->syncOne($request, $payload, $uuid, $fingerprint);

            if (in_array($response['status'], ['synced', 'pending_approval'], true)) {
                Cart::discardQueued($payload['cart_ids'] ?? [], $request->user()->id);
            }

            $results[] = array_merge(['client_uuid' => $uuid], $response);
        }

        return $this->ok(['results' => $results]);
    }

    private function syncOne(Request $request, array $payload, string $uuid, string $fingerprint): array
    {
        $user = $request->user();

        if (! $user) {
            return ['status' => 'failed', 'reason' => 'Tidak terautentikasi.'];
        }

        // Pay later needs the online outlet setting and (for guests) a note, so a queued entry can't be replayed blind.
        $payLater = ($payload['pay_later'] ?? false) || ($payload['payment_method'] ?? '') === 'pay_later';
        if ($payLater || isset($payload['add_on_to'])) { // nor can an add-on: it needs its original order
            return ['status' => 'failed', 'reason' => $payLater ? 'Bayar belakangan offline tidak lagi didukung — masukkan ulang saat online' : 'Pesanan tambahan tidak tersedia saat offline'];
        }

        // Rebuild cart rows from the offline items, then reuse the normal
        // checkout flow so pricing/stock/loyalty logic has a single source.
        try {
            $shift = $this->cashierShiftService->getActiveShiftForUser($user->id);

            if (! $shift) {
                return ['status' => 'failed', 'reason' => 'Shift kasir belum dibuka. Transaksi offline tetap tersimpan di antrean.'];
            }

            $outlet = $shift->loadMissing('warehouse.outlet')->warehouse?->outlet;

            // Offline contract: an explicitly selected voucher must be
            // valid for this customer, otherwise fail before checkout so
            // the record stays in the queue for cashier review.
            if (! empty($payload['customer_voucher_id'])) {
                $voucher = CustomerVoucher::find($payload['customer_voucher_id']);

                $voucherValid = $voucher
                    && (! $payload['customer_id'] || (int) $voucher->customer_id === (int) $payload['customer_id'])
                    && $voucher->is_active
                    && ! $voucher->is_used
                    && (! $voucher->starts_at || $voucher->starts_at->lte(now()))
                    && (! $voucher->expires_at || $voucher->expires_at->gte(now()));

                if (! $voucherValid) {
                    return ['status' => 'failed', 'reason' => 'Voucher tidak valid untuk transaksi ini.'];
                }
            }

            // Rebuild the lines with their options and note; a row written before T3 gets the menu's required
            // defaults. Any refusal removes the lines made so far, so a failed sale leaves no cart behind.
            $createdCartIds = $this->offlineCarts->build($payload['items'], $user->id, $shift->warehouse_id, $outlet);

            // Reuse checkout() with a synthesized request. Offline supports cash and bank_transfer
            // (pay later was refused above); interactive gateways (midtrans/xendit/qris) are validated against payment_method.
            $isBankTransfer = ($payload['payment_method'] ?? 'cash') === 'bank_transfer';

            $checkoutRequest = new Request(array_filter([
                'customer_id' => $payload['customer_id'] ?? null,
                'customer_voucher_id' => $payload['customer_voucher_id'] ?? null,
                'discount' => $payload['discount'] ?? 0,
                'shipping_cost' => $payload['shipping_cost'] ?? 0,
                'redeem_points' => $payload['redeem_points'] ?? 0,
                'cash' => $payload['cash'] ?? null,
                'payment_method' => $isBankTransfer ? 'bank_transfer' : 'cash',
                'bank_account_id' => $payload['bank_account_id'] ?? null,
                'order_type' => $payload['order_type'] ?? null,
                'order_name' => $payload['order_name'] ?? null,
                'note' => $payload['note'] ?? null,
                'client_uuid' => $uuid,
                'sync_fingerprint' => $fingerprint,
                'only_cart_ids' => $createdCartIds,
            ], fn ($value) => $value !== null));

            $checkoutRequest->setUserResolver(fn () => $user);

            try {
                // Offline sync caps a short redemption and writes one audit row instead of refusing (#612 A1, BR-5).
                $response = $this->checkout($checkoutRequest, app(PaymentGatewayManager::class), 'cap_audit', offlineSync: true);
            } catch (UniqueConstraintViolationException $e) {
                // Lost a race: another worker committed the same client_uuid
                // between our pre-check and this checkout. Nothing was
                // committed by us (the transaction rolled back atomically).
                $existing = Transaction::where('client_uuid', $uuid)->first();

                if (! $existing) {
                    report($e);

                    return ['status' => 'failed', 'reason' => 'Gagal sinkronisasi: transaksi tidak dapat diselesaikan.'];
                }

                return [
                    'status' => ($existing->sync_fingerprint && $existing->sync_fingerprint !== $fingerprint)
                        ? 'conflict'
                        : 'duplicate',
                    'transaction_id' => $existing->id,
                    'invoice' => $existing->invoice,
                ] + (($existing->sync_fingerprint && $existing->sync_fingerprint !== $fingerprint) ? [
                    'reason' => 'UUID sudah dipakai dengan payload berbeda.',
                ] : []);
            }

            // checkout() succeeded (2xx) — carts were consumed by it.
            $json = json_decode($response->getContent(), true);

            if ($response->isSuccessful()) {
                return [
                    'status' => $response->getStatusCode() === 202 ? 'pending_approval' : 'synced',
                    'transaction_id' => data_get($json, 'data.id'),
                    'invoice' => data_get($json, 'data.invoice'),
                    'grand_total' => (int) data_get($json, 'data.grand_total', 0),
                ];
            }

            // Checkout failed — remove the carts we just created.
            $this->deleteCarts($createdCartIds);

            return ['status' => 'failed', 'reason' => data_get($json, 'message', 'Checkout gagal.')];
        } catch (ValidationException $e) {
            // An expected refusal (missing product, a required group with no available default): keep the reason.
            return ['status' => 'failed', 'reason' => $e->getMessage()];
        } catch (\Throwable $e) {
            report($e);

            return ['status' => 'failed', 'reason' => $e->getMessage()];
        }
    }

    private function deleteCarts(array $ids): void
    {
        if ($ids !== []) {
            Cart::whereIn('id', $ids)->delete();
        }
    }

    /**
     * GET /api/v1/pos/transactions?page=&per_page=&date_from=&date_to=
     * Transaction history (this cashier, or all for super-admin).
     */
    public function transactions(Request $request): JsonResponse
    {
        $query = Transaction::query()
            ->with(['cashier:id,name', 'warehouse:id,code,name', 'customer:id,name', 'tenders'])
            ->withSum('details as total_items', 'qty')
            ->orderByDesc('created_at');

        if (! $request->user()->isSuperAdmin()) {
            $query->where('cashier_id', $request->user()->id);
        }

        $warehouseIds = $this->outletAccessService->warehousesFor($request->user())->pluck('id');
        $query->whereIn('warehouse_id', $warehouseIds);

        $query
            ->when($request->string('invoice')->toString(), fn ($q, $inv) => $q->where('invoice', 'like', "%{$inv}%"))
            ->when($request->string('date_from')->toString(), fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($request->string('date_to')->toString(), fn ($q, $d) => $q->whereDate('created_at', '<=', $d));

        $transactions = $query->paginate($this->perPage());

        return $this->paginated($transactions, TransactionResource::collection($transactions));
    }

    /**
     * GET /api/v1/pos/transactions/{transaction}
     * Transaction detail with items.
     */
    public function transactionDetail(Request $request, Transaction $transaction): JsonResponse
    {
        if (! $request->user()->isSuperAdmin() && $transaction->cashier_id !== $request->user()->id) {
            return $this->forbidden('Bukan transaksi Anda.');
        }

        $warehouseIds = $this->outletAccessService->warehousesFor($request->user())->pluck('id');
        if (! $warehouseIds->contains($transaction->warehouse_id)) {
            return $this->notFound('Transaksi tidak ditemukan.');
        }

        $transaction->load('details.product', 'customer', 'cashier', 'warehouse', 'receivable', 'bankAccount', 'tenders');

        return $this->ok(new TransactionResource($transaction));
    }
}
