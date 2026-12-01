<?php

namespace App\Testing\E2e\Scenarios;

use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\PaymentFeeRate;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\StockWasteService;
use App\Services\TransactionTenderService;
use App\Services\UnpaidSaleCancellationService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Arrange scenarios for the payment-fee rates and the fee on the profit report (`paymentfees.*`, REQ-013). */
class PaymentFees
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        return [
            // An outlet of this feature's own with no rate yet, so no other step's figures carry a fee.
            'paymentfees.outlet' => function (): array {
                $outlet = Outlet::firstOrCreate(
                    ['code' => 'E2E-FEE'],
                    ['name' => 'Outlet E2E Biaya', 'is_active' => true, 'is_sales_enabled' => false],
                );
                PaymentFeeRate::where('outlet_id', $outlet->id)->delete();
                $today = now('Asia/Jakarta');

                return [
                    'id' => $outlet->id,
                    'today' => $today->toDateString(),
                    'tomorrow' => $today->addDay()->toDateString(),
                ];
            },

            // A selling outlet of its own per call, so a retry or another step never adds to its figures. The
            // super-admin's shift moves there, which makes it the outlet the profit report shows.
            // --arg=rates=<method>:<percent>:<fixed>[,…] from --arg=from=today, else from long ago.
            'paymentfees.shop' => function (array $options): array {
                $code = 'E2EF'.Str::upper(Str::random(8));
                $outlet = Outlet::create(['code' => $code, 'name' => "Outlet {$code}", 'is_active' => true, 'is_sales_enabled' => true]);
                $warehouse = Warehouse::create(['code' => $code, 'name' => "Gudang {$code}", 'type' => 'branch', 'is_active' => true, 'sort_order' => 900, 'outlet_id' => $outlet->id]);

                // Its own settings, so what other steps switch on or off globally changes nothing here.
                PaymentSetting::create([
                    'outlet_id' => $outlet->id,
                    'default_gateway' => 'midtrans',
                    'bank_transfer_enabled' => true,
                    'midtrans_enabled' => true,
                    'midtrans_server_key' => E2eSeeder::MIDTRANS_SERVER_KEY,
                    'midtrans_client_key' => 'SB-Mid-client-e2e',
                    'xendit_enabled' => false,
                ]);
                $account = BankAccount::create([
                    'outlet_id' => $outlet->id, 'bank_name' => "Bank {$code}", 'account_number' => '1234567890',
                    'account_name' => 'PT Uji E2E', 'is_active' => true, 'sort_order' => 0,
                ]);

                $admin = self::admin();
                foreach (array_filter(explode(',', $options['rates'] ?? '')) as $rate) {
                    [$method, $percent, $fixed] = explode(':', $rate);
                    PaymentFeeRate::create([
                        'outlet_id' => $outlet->id,
                        'method' => $method,
                        'rate_percent' => $percent,
                        'fixed_amount' => (int) $fixed,
                        // The app's own day, the one a payment is dated by.
                        'effective_from' => ($options['from'] ?? '') === 'today' ? now()->toDateString() : '2020-01-01',
                        'created_by' => $admin->id,
                    ]);
                }

                self::closeShifts($admin);
                app(CashierShiftService::class)->openShift($admin, $admin, 500000, null, $warehouse->id);

                return ['bank_account_id' => $account->id, 'server_key' => E2eSeeder::MIDTRANS_SERVER_KEY];
            },

            // Leaves nothing selling behind: later features list the outlets and warehouses.
            'paymentfees.close' => function (): array {
                self::closeShifts(self::admin());
                $ids = Outlet::where('code', 'like', 'E2EF%')->pluck('id');
                Warehouse::whereIn('outlet_id', $ids)->update(['is_active' => false]);

                return ['closed' => Outlet::whereKey($ids)->update(['is_active' => false, 'is_sales_enabled' => false])];
            },

            // A real checkout of one new product (cost: half the price) in the shop the super-admin's shift is open in.
            // --arg=price=<rupiah> --arg=pay=cash|qris|gopay|later, or split parts <method>:<amount>,<method>:<amount>.
            'paymentfees.sale' => function (array $options): array {
                $admin = self::admin();
                $shift = CashierShift::open()->where('user_id', $admin->id)->with('warehouse.outlet')->firstOrFail();
                $outlet = $shift->warehouse->outlet;
                $price = (int) $options['price'];
                $pay = $options['pay'];

                $tenders = [];
                if (str_contains($pay, ':')) {
                    foreach (explode(',', $pay) as $part) {
                        [$method, $amount] = explode(':', $part);
                        $tenders[] = ['method' => $method, 'amount' => (int) $amount]
                            + ($method === 'bank_transfer' ? ['bank_account_id' => BankAccount::where('outlet_id', $outlet->id)->value('id')] : []);
                    }
                }

                $product = DB::transaction(function () use ($shift, $price): Product {
                    $product = Product::create([
                        'category_id' => Category::where('name', 'E2E Kategori')->firstOrFail()->id,
                        'barcode' => 'E2E-'.Str::upper(Str::random(10)),
                        'title' => 'Biaya '.Str::upper(Str::random(6)),
                        'buy_price' => intdiv($price, 2), 'sell_price' => $price, 'stock' => 20,
                        'tax_type' => 'exclusive', 'tax_rate' => 0,
                    ]);
                    $shift->warehouse->products()->attach($product->id, ['stock' => 20]);

                    return $product;
                });
                Cart::create([
                    'cashier_id' => $admin->id, 'warehouse_id' => $shift->warehouse_id, 'product_id' => $product->id,
                    'unit_id' => $product->baseUnit()?->id ?: 1, 'conversion_factor' => 1, 'qty' => 1, 'price' => $price,
                ]);

                $sale = app(CheckoutService::class)->execute(new CheckoutContext(
                    userId: $admin->id,
                    customer: null,
                    voucher: null,
                    manualDiscount: 0,
                    shippingCost: 0,
                    requestedRedeemPoints: 0,
                    isPayLater: $pay === 'later',
                    dueDate: null,
                    orderType: 'in_store',
                    note: 'E2E biaya',
                    customerNpwp: null,
                    isCashPayment: $pay === 'cash',
                    cashAmount: $pay === 'cash' ? $price : 0,
                    paymentGateway: in_array($pay, ['qris', 'gopay'], true) ? 'qris' : null,
                    useTenders: $tenders !== [],
                    tenderInput: $tenders,
                    outlet: $outlet,
                    bankAccountId: null,
                ))->transaction;

                // The gateway charge the POS screens and API create after checkout, on the faked gateway.
                $gateway = app(PaymentGatewayManager::class);
                $stored = fn (array $charge): array => [
                    'payment_reference' => $charge['reference'] ?? null,
                    'payment_url' => $charge['payment_url'] ?? null,
                    'qr_string' => $charge['qr_string'] ?? null,
                ];
                if ($pay === 'qris') {
                    $sale->update($stored($gateway->createQrisPayment($sale, PaymentSetting::forOutlet($outlet))));
                }
                // A QRIS charge paid by GoPay: the API POS stores the gateway's own name for the method.
                if ($pay === 'gopay') {
                    $sale->update(['payment_method' => 'gopay', 'payment_status' => 'paid']);
                }
                foreach ($sale->tenders()->whereIn('method', TransactionTenderService::GATEWAY_METHODS)->get() as $tender) {
                    $tender->update($stored($gateway->createTenderPayment($sale, $tender, PaymentSetting::forOutlet($outlet))));
                }

                return ['id' => $sale->id, 'invoice' => $sale->invoice, 'grand_total' => (int) $sale->grand_total, 'product_id' => $product->id];
            },

            // Confirms the sale's waiting bank transfer, as the cashier does when the money shows in the bank.
            'paymentfees.confirm-transfer' => function (array $options): array {
                $status = app(TransactionTenderService::class)->confirmTransfer(Transaction::findOrFail($options['id']));

                return ['status' => $status];
            },

            // Cancels a sale nobody paid, through the service `transactions:expire` uses (without expiring others).
            'paymentfees.cancel' => function (array $options): array {
                $status = DB::transaction(function () use ($options): string {
                    $sale = Transaction::lockForUpdate()->findOrFail($options['id']);
                    app(UnpaidSaleCancellationService::class)->cancel($sale, "Batal {$sale->invoice}", 'Dibatalkan sebelum dibayar.');

                    return $sale->refresh()->payment_status;
                });

                return ['status' => $status];
            },

            // Moves a sale and its payment to yesterday. Straight to the table: the model dates a payment only once.
            'paymentfees.yesterday' => function (array $options): array {
                $yesterday = now()->subDay();
                DB::table('transactions')->where('id', $options['id'])->update(['created_at' => $yesterday, 'paid_at' => $yesterday]);

                return ['day' => $yesterday->toDateString()];
            },

            // One unit of the sold product recorded as damaged, under a limit high enough to need no approval.
            'paymentfees.waste' => function (array $options): array {
                $shift = CashierShift::open()->where('user_id', self::admin()->id)->with('warehouse.outlet')->firstOrFail();
                Setting::setForOutlet(StockWasteService::LIMIT_KEY, '999999999', $shift->warehouse->outlet);
                // Only a raw material or a menu can be wasted. A query, so no model hook rewrites the sold product.
                Product::whereKey($options['product_id'])->update(['is_raw_material' => true]);
                $waste = app(StockWasteService::class)->record([
                    'warehouse_id' => $shift->warehouse_id, 'reason' => 'damaged', 'note' => null,
                    'client_key' => (string) Str::uuid(),
                    'lines' => [['product_id' => (int) $options['product_id'], 'qty' => 1]],
                ], User::factory()->create(['name' => 'Pencatat E2E']));

                return ['id' => $waste->id];
            },
        ];
    }

    private static function closeShifts(User $user): void
    {
        CashierShift::open()->where('user_id', $user->id)
            ->update(['status' => CashierShift::STATUS_CLOSED, 'closed_at' => now()]);
    }

    private static function admin(): User
    {
        return User::where('email', 'superadmin@e2e.test')->firstOrFail();
    }
}
