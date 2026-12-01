<?php

namespace App\Testing\E2e\Scenarios;

use App\Http\Controllers\TourController;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BillPayment;
use App\Models\BillSplit;
use App\Models\BillSplitPart;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\DineArea;
use App\Models\DineOrder;
use App\Models\DineReservation;
use App\Models\DiningTable;
use App\Models\KitchenItem;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\BillSplitService;
use App\Services\CashierShiftService;
use App\Services\DineOrderService;
use App\Services\KitchenItemService;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Arrange scenarios for the dine-in group (areas, tables, guest menu, orders queue).
 */
class DineIn
{
    /**
     * @return array<string, \Closure(array<string, string>): array<string, mixed>>
     */
    public static function registry(): array
    {
        return [
            // An area plus one table in the E2E outlet (or --arg=outlet=<code>).
            // --arg=area=<name> --arg=name=<table> --arg=active=0|1.
            'dine.table' => function (array $options): array {
                $outlet = Outlet::where('code', $options['outlet'] ?? E2eSeeder::OUTLET_CODE)->firstOrFail();
                $area = DineArea::create([
                    'name' => $options['area'] ?? 'Area '.Str::upper(Str::random(5)),
                    'outlet_id' => $outlet->id,
                    'sort_order' => 0,
                    'is_active' => true,
                ]);
                $table = DiningTable::create([
                    'dine_area_id' => $area->id,
                    'name' => $options['name'] ?? 'M'.Str::upper(Str::random(5)),
                    'capacity' => 4,
                    'is_active' => ($options['active'] ?? '1') === '1',
                ]);

                return [
                    'area_id' => $area->id, 'area_name' => $area->name,
                    'table_id' => $table->id, 'table_name' => $table->name, 'token' => $table->token,
                ];
            },

            // A reservation in the E2E outlet, bypassing the clash check: --arg=table_id=<id> --arg=name=<guest>,
            // --arg=days=<offset from today> --arg=time=<H:i> --arg=phone=<number>.
            // #557: two paid table bills in a random past month, one paid with a split part (a paid part row).
            'split-bill-metrics' => function (): array {
                $warehouse = Warehouse::where('code', E2eSeeder::WAREHOUSE_CODE)->firstOrFail();
                $table = DiningTable::firstOrCreate(['name' => 'Meja Split E2E'], ['is_active' => true, 'capacity' => 4, 'sort_order' => 9]);
                $cashier = User::where('email', 'cashier@e2e.test')->firstOrFail();
                $year = random_int(2018, 2024);
                $month = random_int(1, 12);
                $moment = sprintf('%d-%02d-10 10:00:00', $year, $month);

                $bill = function (string $invoice) use ($warehouse, $table, $cashier, $moment): Transaction {
                    $bill = Transaction::create([
                        'invoice' => $invoice, 'cashier_id' => $cashier->id, 'warehouse_id' => $warehouse->id,
                        'cash' => 0, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0, 'service_charge' => 0,
                        'tax_total' => 0, 'grand_total' => 20000, 'payment_method' => 'cash', 'payment_status' => 'paid',
                    ]);
                    $bill->forceFill(['created_at' => $moment, 'updated_at' => $moment])->save();
                    DineOrder::create([
                        'transaction_id' => $bill->id, 'dine_table_id' => $table->id, 'cashier_id' => $cashier->id,
                        'status' => DineOrder::STATUS_COMPLETED, 'submitted_at' => $moment, 'payment_option' => DineOrder::PAY_AT_COUNTER,
                        'subtotal' => 20000, 'item_count' => 1, 'source' => 'qr',
                    ]);
                    $tender = $bill->tenders()->create(['method' => 'cash', 'amount' => 20000, 'payment_status' => 'paid']);
                    $tender->forceFill(['created_at' => $moment, 'updated_at' => $moment])->save();

                    return $bill;
                };

                $a = $bill('SBE-'.Str::upper(Str::random(8)));
                $bill('SBE-'.Str::upper(Str::random(8)));
                $split = BillSplit::create([
                    'outlet_id' => $warehouse->outlet_id, 'dine_table_id' => $table->id, 'type' => BillSplit::TYPE_EQUAL,
                    'parts_count' => 2, 'status' => BillSplit::STATUS_COMPLETED, 'created_by' => $cashier->id,
                ]);
                $split->billSplitTransactions()->create(['transaction_id' => $a->id]);
                $split->parts()->create(['position' => 1, 'amount' => 10000, 'status' => BillSplitPart::STATUS_PAID]);

                return ['month' => sprintf('%d-%02d', $year, $month)];
            },

            'dine.reservation' => function (array $options): array {
                $at = now()->addDays((int) ($options['days'] ?? 0))->setTimeFromTimeString($options['time'] ?? '12:00');
                $reservation = DineReservation::create([
                    'outlet_id' => Outlet::where('code', E2eSeeder::OUTLET_CODE)->firstOrFail()->id,
                    'dine_table_id' => $options['table_id'],
                    'guest_name' => $options['name'],
                    'phone' => $options['phone'] ?? '0812 0000 0000',
                    'party_size' => 2,
                    'reserved_at' => $at,
                    'status' => 'booked',
                ]);

                return ['reservation_id' => $reservation->id, 'date' => $at->format('Y-m-d')];
            },

            // A submitted guest order: --arg=token=<table token> --arg=product_id=<id> --arg=qty=<n> --arg=notes=<text>
            // and --arg=option=pay_later (default pay_at_counter), which skips the outlet setting the menu button needs.
            // --arg=modifier_option_ids=1,2 and --arg=note=<text> put a chosen option and note on the line (REQ-008 T4).
            // --arg=accept=1 accepts it through the real service (an unpaid bill of the table, on --arg=cashier=<email>'s
            // open shift), --arg=source=pos|qr says who ordered, --arg=add_on_to=<order id> links it to the original, and
            // --arg=pending=1 then leaves the bill waiting on a guest online charge (one attempt, no tender rows, AC-12).
            'dine.order' => function (array $options): array {
                $table = DiningTable::where('token', $options['token'])->firstOrFail();
                $product = Product::findOrFail($options['product_id']);
                $qty = (int) ($options['qty'] ?? 1);
                $optionIds = isset($options['modifier_option_ids'])
                    ? array_map('intval', array_filter(explode(',', $options['modifier_option_ids'])))
                    : null;
                $unitPrice = (int) $product->sell_price + (int) ModifierOption::whereIn('id', $optionIds ?: [])->sum('price_delta');

                $attributes = [
                    'dine_table_id' => $table->id,
                    'status' => DineOrder::STATUS_SUBMITTED,
                    'submitted_at' => now(),
                    'payment_option' => ($options['option'] ?? DineOrder::PAY_AT_COUNTER) === DineOrder::PAY_LATER
                        ? DineOrder::PAY_LATER : DineOrder::PAY_AT_COUNTER,
                    'notes' => $options['notes'] ?? null,
                    'subtotal' => $unitPrice * $qty,
                    'item_count' => $qty,
                ];
                if (isset($options['source'])) {
                    $attributes['source'] = $options['source'];
                }
                $accepted = ($options['accept'] ?? '0') === '1';
                if ($accepted) {
                    $attributes['cashier_id'] = User::where('email', $options['cashier'] ?? 'cashier@e2e.test')->firstOrFail()->id;
                }
                if (isset($options['add_on_to'])) {
                    $attributes['add_on_to_dine_order_id'] = (int) $options['add_on_to'];
                }

                $order = DineOrder::create($attributes);
                $order->items()->create([
                    'product_id' => $product->id, 'qty' => $qty, 'price' => $unitPrice,
                    'note' => $options['note'] ?? null, 'modifier_option_ids' => $optionIds ?: null,
                ]);

                $bill = null;
                if ($accepted) {
                    app(DineOrderService::class)->accept($order);
                    $bill = Transaction::find($order->fresh()->transaction_id);
                    if ($bill && ($options['pending'] ?? '0') === '1') {
                        // The guest's online charge is in flight: pending after one attempt, and no tender rows.
                        $bill->update(['payment_attempt' => 1, 'payment_method' => 'qris', 'payment_status' => 'pending']);
                    }
                }

                return [
                    'order_id' => $order->id, 'access_token' => $order->access_token, 'subtotal' => $order->subtotal,
                    'bill_id' => $bill?->id, 'invoice' => $bill?->invoice,
                ];
            },

            // A guest bill to pay online, in its own outlet (so its payment settings never touch other groups' steps):
            // a warehouse, a table, a cashier with an open shift there, one product (10000, stock 20) and a submitted
            // order of --arg=qty (default 2). --arg=accepted=1 (default) accepts it through the real service, 0 leaves it submitted.
            // --arg=gateway=midtrans (default) | xendit | none; --arg=needs_prep=0|1 flags the product for the kitchen;
            // --arg=staff=1 lets that cashier sign in (POS, her shift, history, sales report; this outlet only), and
            // --arg=returns=1 lets her record and complete sales returns too.
            // --arg=pay_later=1 makes it a Bayar Belakangan order: accepting puts it in the kitchen while unpaid.
            // Returns access_token, table_token (the table's menu), invoice (null until accepted), grand_total, outlet_code, product_id, her shift_id and cashier_email, and the keys that sign the gateway's webhooks.
            'dine.bill' => function (array $options): array {
                $suffix = Str::upper(Str::random(5));
                $gateway = $options['gateway'] ?? 'midtrans';
                $qty = (int) ($options['qty'] ?? 2);

                return DB::transaction(function () use ($suffix, $gateway, $qty, $options) {
                    // Codes must sort AFTER the shared E2E outlet and warehouse ('E2E', 'WH-E2E'): the super admin's default
                    // outlet and the first warehouse are the first by code, and specs of other features rely on the shared ones.
                    $outlet = Outlet::create(['code' => "PAY{$suffix}", 'name' => "Outlet Tagihan {$suffix}", 'is_active' => true, 'is_sales_enabled' => true]);
                    $warehouse = Warehouse::create([
                        'code' => "WH-PAY{$suffix}", 'name' => "Gudang Tagihan {$suffix}", 'type' => 'branch',
                        'is_active' => true, 'sort_order' => 1, 'outlet_id' => $outlet->id,
                    ]);
                    // Its own row, also for 'none': else the outlet would inherit the shared Midtrans or Xendit setting.
                    PaymentSetting::create([
                        'outlet_id' => $outlet->id,
                        'default_gateway' => $gateway === 'none' ? 'cash' : $gateway,
                        'midtrans_enabled' => $gateway === 'midtrans',
                        'midtrans_server_key' => PublicFlows::MIDTRANS_SERVER_KEY,
                        'midtrans_client_key' => 'SB-Mid-client-public-e2e',
                        'xendit_enabled' => $gateway === 'xendit',
                        'xendit_secret_key' => 'xnd_development_public_e2e',
                        'xendit_public_key' => 'xnd_public_development_public_e2e',
                        'xendit_callback_token' => E2eSeeder::XENDIT_CALLBACK_TOKEN,
                    ]);

                    $cashier = User::create([
                        'name' => "Kasir Tagihan {$suffix}",
                        'email' => 'bill-'.Str::lower($suffix).'@e2e.test',
                        'password' => Hash::make(E2eSeeder::PASSWORD),
                    ]);
                    $shift = app(CashierShiftService::class)->openShift($cashier, $cashier, 100000, null, $warehouse->id);

                    // A cashier who can sign in: the POS list, her shift, the history and the sales report of this outlet only.
                    if (($options['staff'] ?? '0') === '1') {
                        $cashier->markEmailAsVerified();
                        $cashier->update(['completed_tours' => TourController::TOURS]); // else a tour overlay blocks clicks
                        $cashier->syncPermissions(['dashboard-access', 'transactions-access', 'dine-orders-process', 'transactions-confirm-payment', 'cashier-shifts-access', 'cashier-shifts-close', 'reports-access']);
                        $cashier->outlets()->sync([$outlet->id => ['is_default' => true]]);
                    }
                    if (($options['returns'] ?? '0') === '1') {
                        $cashier->givePermissionTo(['sales-returns-access', 'sales-returns-create', 'sales-returns-complete']);
                    }

                    $product = Product::create([
                        'category_id' => Category::where('name', 'E2E Kategori')->firstOrFail()->id,
                        'barcode' => "E2E-DB{$suffix}", 'title' => "Hidangan {$suffix}",
                        'buy_price' => 5000, 'sell_price' => 10000, 'stock' => 20, 'tax_type' => 'exclusive', 'tax_rate' => 0,
                        'needs_preparation' => ($options['needs_prep'] ?? '0') === '1',
                    ]);
                    $warehouse->products()->attach($product->id, ['stock' => 20]);

                    $area = DineArea::create(['name' => "Area {$suffix}", 'outlet_id' => $outlet->id, 'sort_order' => 0, 'is_active' => true]);
                    $table = DiningTable::create(['dine_area_id' => $area->id, 'name' => "M{$suffix}", 'capacity' => 4, 'is_active' => true]);
                    $order = DineOrder::create([
                        'dine_table_id' => $table->id,
                        'cashier_id' => $cashier->id, // accept() takes the open shift of this user
                        'status' => DineOrder::STATUS_SUBMITTED,
                        'submitted_at' => now(),
                        'payment_option' => ($options['pay_later'] ?? '0') === '1' ? DineOrder::PAY_LATER : DineOrder::PAY_AT_COUNTER,
                        'subtotal' => 10000 * $qty,
                        'item_count' => $qty,
                    ]);
                    $order->items()->create(['product_id' => $product->id, 'qty' => $qty, 'price' => 10000]);

                    if (($options['accepted'] ?? '1') === '1') {
                        app(DineOrderService::class)->accept($order);
                    }

                    $bankAccount = ($options['bank'] ?? '0') === '1'
                        ? BankAccount::create(['outlet_id' => $outlet->id, 'bank_name' => 'BCA', 'account_number' => '1234567890', 'account_name' => "Toko {$suffix}", 'is_active' => true])
                        : null;

                    return [
                        'order_id' => $order->id,
                        'access_token' => $order->access_token,
                        'table_id' => $table->id,
                        'table_name' => $table->name,
                        'table_token' => $table->token,
                        'outlet_code' => $outlet->code, // for a second table of this outlet (dine.table)
                        'product_id' => $product->id, // in stock in this outlet, for its dine.order
                        'invoice' => Transaction::find($order->fresh()->transaction_id)?->invoice,
                        'grand_total' => 10000 * $qty,
                        'shift_id' => $shift->id,
                        'cashier_email' => $cashier->email, // password 'password'; can sign in only with --arg=staff=1
                        'bank_account_id' => $bankAccount?->id,
                        'midtrans_server_key' => PublicFlows::MIDTRANS_SERVER_KEY,
                        'xendit_callback_token' => E2eSeeder::XENDIT_CALLBACK_TOKEN,
                    ];
                });
            },

            // What staff do to the order of --arg=access_token=<uuid>: --arg=action=reject (a submitted order),
            // cash-paid (the cashier settles the accepted bill in cash, as the POS list does) or qris-pending
            // (the cashier starts her own QRIS charge: the bill is pending with a tender row, and takes over a guest charge).
            'dine.bill-act' => function (array $options): array {
                $order = DineOrder::where('access_token', $options['access_token'])->firstOrFail();
                $service = app(DineOrderService::class);

                // Each action by name: a typo must fail, not become a cash payment.
                match ($options['action'] ?? null) {
                    'reject' => $service->reject($order),
                    'cash-paid' => $service->pay($order, User::findOrFail($order->cashier_id), [['method' => 'cash', 'amount' => (int) $order->subtotal]]),
                    'qris-pending' => $service->pay($order, User::findOrFail($order->cashier_id), [['method' => 'qris', 'amount' => (int) $order->subtotal]]),
                    default => throw new \InvalidArgumentException('dine.bill-act: unknown action '.($options['action'] ?? '(none)').' (reject, cash-paid, qris-pending).'),
                };

                return ['status' => $order->fresh()->status];
            },

            // Lowers a product's stock (product and E2E warehouse together): --arg=product_id --arg=stock.
            'dine.set-stock' => function (array $options): array {
                $stock = (int) $options['stock'];
                Product::whereKey($options['product_id'])->update(['stock' => $stock]);
                ProductWarehouse::where('product_id', $options['product_id'])->update(['stock' => $stock]);

                return ['stock' => $stock];
            },

            // A served order whose bill is still unpaid: the queue drops it, the POS Belum Lunas keeps it (#626).
            // Accepted like the queue's Terima, then its kitchen items go the way the kitchen display moves them
            // (Mulai Buat -> Siap -> Serahkan), leaving the sale unpaid: --arg=access_token=<uuid> --arg=cashier=<email>.
            'dine.served-unpaid' => function (array $options): array {
                $order = DineOrder::where('access_token', $options['access_token'])->firstOrFail();
                $cashier = User::where('email', $options['cashier'] ?? 'cashier@e2e.test')->firstOrFail();
                $order->update(['cashier_id' => $cashier->id]); // accept() takes this user's open shift

                app(DineOrderService::class)->accept($order);

                $transaction = Transaction::findOrFail($order->fresh()->transaction_id);
                $kitchen = app(KitchenItemService::class);
                foreach (KitchenItem::where('transaction_id', $transaction->id)->get() as $item) {
                    $kitchen->start($item, $cashier); // Mulai Buat
                    $kitchen->ready($item, $cashier); // Siap
                }
                $kitchen->handOverAll($transaction, $cashier); // Serahkan

                return [
                    'order_id' => $order->id,
                    'status' => $order->fresh()->status,
                    'payment_status' => $transaction->payment_status,
                    'invoice' => $transaction->invoice,
                ];
            },
            'dine.order-state' => function (array $options): array {
                $order = isset($options['access_token'])
                    ? DineOrder::where('access_token', $options['access_token'])->firstOrFail()
                    : DineOrder::findOrFail($options['order_id']);
                $transaction = $order->transaction_id ? Transaction::find($order->transaction_id) : null;

                return [
                    'order_id' => $order->id,
                    'status' => $order->status,
                    'payment_option' => $order->payment_option,
                    'notes' => $order->notes,
                    'subtotal' => $order->subtotal,
                    'item_count' => $order->item_count,
                    'payment_attempt' => $transaction?->payment_attempt,
                    'payment_failure_reason' => $transaction?->payment_failure_reason,
                    'is_pay_later' => $transaction?->is_pay_later,
                    'payment_reference' => $transaction?->payment_reference,
                    'late_superseded_payment_at' => $transaction?->late_superseded_payment_at?->toIso8601String(),
                    'paid_after_close_at' => $transaction?->paid_after_close_at?->toIso8601String(),
                    'overpaid_amount' => $transaction?->overpaid_amount,
                    'shift_id' => $transaction?->cashier_shift_id,
                    // How many audit entries of each event the bill has (a step checks "once", not "some").
                    'audit' => $transaction
                        ? AuditLog::where('auditable_type', $transaction->getMorphClass())->where('auditable_id', $transaction->id)
                            ->selectRaw('event, COUNT(*) as total')->groupBy('event')->pluck('total', 'event')->map(fn ($total) => (int) $total)->all()
                        : [],
                    'in_open_bills' => $transaction ? Transaction::openBills()->whereKey($transaction->id)->exists() : false,
                    'orders_on_table' => DineOrder::where('dine_table_id', $order->dine_table_id)->count(),
                    'invoice' => $transaction?->invoice,
                    'payment_status' => $transaction?->payment_status,
                    'payment_method' => $transaction?->payment_method,
                    'cash' => $transaction?->cash,
                    'change' => $transaction?->change,
                    'preparing' => $order->preparing_at !== null,
                    'ready' => $order->ready_at !== null,
                    'served' => $order->served_at !== null,
                    'receivables' => $transaction ? Receivable::where('transaction_id', $transaction->id)->count() : 0,
                    'kitchen_items' => $transaction ? $transaction->kitchenItems()->count() : 0,
                    'grand_total' => $transaction?->grand_total,
                    'product_stock' => isset($options['product_id']) ? (int) Product::find($options['product_id'])->stock : null,
                    'warehouse_stock' => isset($options['product_id'])
                        ? (int) ProductWarehouse::where('product_id', $options['product_id'])->sum('stock') : null,
                ];
            },

            // #429: the latest split-part payment of a table: --arg=table_id=<id>.
            'dine.latest-part-payment' => function (array $options): array {
                $partIds = BillSplitPart::whereHas('billSplit', fn ($q) => $q->where('dine_table_id', (int) $options['table_id']))->pluck('id');
                $payment = BillPayment::whereIn('bill_split_part_id', $partIds)->latest('id')->first();

                return $payment
                    ? ['id' => $payment->id, 'amount' => (int) $payment->amount, 'status' => $payment->status, 'method' => $payment->method]
                    : ['id' => null];
            },

            // A table looked up by name (the UI never shows the token): --arg=name=<table name>.
            'dine.table-state' => function (array $options): array {
                $table = DiningTable::with('area')->where('name', $options['name'])->first();

                return [
                    'exists' => (bool) $table, 'token' => $table?->token, 'is_active' => $table?->is_active,
                    'area_name' => $table?->area?->name, 'capacity' => $table?->capacity,
                    'orders' => $table?->orders()->count(),
                ];
            },

            // How many dine areas have a blank (empty or whitespace) name, so a step checks its own claim instead of
            // counting rows that other steps in the shared e2e database add.
            'dine.blank-areas' => fn (): array => ['count' => DineArea::whereRaw("TRIM(name) = ''")->count()],

            // A user holding only the listed permissions (password 'password'), in the E2E outlet:
            // --arg=email=<email> --arg=permissions=dine-orders-access,dine-tables-access.
            'dine.user' => function (array $options): array {
                $user = User::updateOrCreate(['email' => $options['email']], [
                    'name' => 'E2E Dine '.Str::upper(Str::random(4)),
                    'password' => Hash::make(E2eSeeder::PASSWORD),
                    'completed_tours' => TourController::TOURS, // else a tour overlay blocks clicks
                ]);
                $user->markEmailAsVerified();
                $user->syncRoles([]);
                $user->syncPermissions(explode(',', $options['permissions']));
                $user->outlets()->sync([Outlet::where('code', E2eSeeder::OUTLET_CODE)->firstOrFail()->id => ['is_default' => true]]);

                return ['user_id' => $user->id, 'email' => $user->email];
            },

            // Closes every open shift of --arg=cashier=<email>, so accepting needs a fresh open-shift.
            'dine.close-shifts' => function (array $options): array {
                $user = User::where('email', $options['cashier'])->firstOrFail();
                $closed = CashierShift::open()->where('user_id', $user->id)
                    ->update(['status' => CashierShift::STATUS_CLOSED, 'closed_at' => now()]);

                return ['closed' => $closed];
            },

            // The figures of one QR-payment report month: a fresh outlet whose four accepted bills are all
            // settled — two paid online by the guest 5 and 15 minutes before the kitchen took them, one in
            // cash, one paid online after a superseded payment. Accepted --arg=days ahead
            // (default 400) so no other step shares the month.
            'dine.qr-report' => function (array $options): array {
                $suffix = Str::upper(Str::random(5));
                $at = now()->addDays((int) ($options['days'] ?? 400))->startOfDay()->addHours(12);

                return DB::transaction(function () use ($suffix, $at) {
                    $outlet = Outlet::create(['code' => "QRP{$suffix}", 'name' => "Outlet QR {$suffix}", 'is_active' => true, 'is_sales_enabled' => true]);
                    $warehouse = Warehouse::create([
                        'code' => "WH-QRP{$suffix}", 'name' => "Gudang QR {$suffix}", 'type' => 'branch',
                        'is_active' => true, 'sort_order' => 1, 'outlet_id' => $outlet->id,
                    ]);
                    $cashier = User::create([
                        'name' => "Kasir QR {$suffix}",
                        'email' => 'qr-'.Str::lower($suffix).'@e2e.test',
                        'password' => Hash::make(E2eSeeder::PASSWORD),
                    ]);
                    $product = Product::create([
                        'category_id' => Category::where('name', 'E2E Kategori')->firstOrFail()->id,
                        'barcode' => "E2E-QR{$suffix}", 'title' => "Hidangan QR {$suffix}",
                        'buy_price' => 5000, 'sell_price' => 10000, 'stock' => 20, 'tax_type' => 'exclusive', 'tax_rate' => 0,
                    ]);
                    $warehouse->products()->attach($product->id, ['stock' => 20]);
                    $area = DineArea::create(['name' => "Area QR {$suffix}", 'outlet_id' => $outlet->id, 'sort_order' => 0, 'is_active' => true]);
                    $table = DiningTable::create(['dine_area_id' => $area->id, 'name' => "Q{$suffix}", 'capacity' => 4, 'is_active' => true]);

                    // $kitchenMinutes = minutes from accept to the kitchen taking the line (null = no kitchen line).
                    $bill = function (string $method, bool $payLater, ?int $kitchenMinutes, bool $doublePaid) use ($cashier, $warehouse, $product, $table, $at): void {
                        $sale = Transaction::create([
                            'cashier_id' => $cashier->id,
                            'warehouse_id' => $warehouse->id,
                            'invoice' => 'TRX-QR'.Str::upper(Str::random(8)),
                            'cash' => 0, 'change' => 0, 'discount' => 0, 'shipping_cost' => 0,
                            'grand_total' => 10000,
                            'payment_method' => $method,
                            'payment_status' => 'paid',
                            'is_pay_later' => $payLater,
                            'late_superseded_payment_at' => $doublePaid ? $at->copy()->addMinutes(3) : null,
                        ]);
                        DineOrder::create([
                            'dine_table_id' => $table->id,
                            'cashier_id' => $cashier->id,
                            'status' => DineOrder::STATUS_COMPLETED,
                            'payment_option' => DineOrder::PAY_AT_COUNTER,
                            'subtotal' => 10000,
                            'item_count' => 1,
                            'submitted_at' => $at,
                            'accepted_at' => $at,
                            'transaction_id' => $sale->id,
                        ]);
                        if ($kitchenMinutes === null) {
                            return;
                        }
                        $detail = $sale->details()->create([
                            'transaction_id' => $sale->id, 'product_id' => $product->id, 'qty' => 1, 'conversion_factor' => 1,
                            'base_unit_price' => 10000, 'unit_price' => 10000, 'price' => 10000, 'discount_total' => 0, 'cost_total' => 0,
                        ]);
                        KitchenItem::create([
                            'transaction_id' => $sale->id, 'transaction_detail_id' => $detail->id, 'product_id' => $product->id,
                            'warehouse_id' => $warehouse->id, 'qty' => 1, 'status' => KitchenItem::STATUS_ACCEPTED,
                            'accepted_at' => $at->copy()->addMinutes($kitchenMinutes),
                        ]);
                    };

                    $bill('qris', false, 5, false);
                    $bill('qris', false, 15, false);
                    $bill('cash', false, null, false);
                    $bill('qris', true, null, true);

                    return [
                        'outlet_id' => $outlet->id,
                        'month' => $at->format('Y-m'),
                        'paid' => 4, 'paid_online' => 3, 'online_percent' => 75.0,
                        'median_minutes' => 10.0, 'timed' => 2, 'double_paid' => 1,
                    ];
                });
            },
            // Toggles the guest self-order setting: --arg=enabled=0|1.
            'dine.self-order' => function (array $options): array {
                Setting::set('dine_in_self_order_enabled', ($options['enabled'] ?? '1') === '1' ? '1' : '0');

                return ['enabled' => $options['enabled'] ?? '1'];
            },

            // The orders at the table --arg=name=<table>, oldest first, with what links each to its bill (#426).
            'dine.table-orders' => fn (array $options): array => [
                'orders' => DineOrder::with('transaction')
                    ->whereHas('table', fn ($table) => $table->where('name', $options['name']))
                    ->orderBy('id')->get()
                    ->map(fn (DineOrder $order): array => [
                        'order_id' => $order->id,
                        'access_token' => $order->access_token,
                        'source' => $order->source,
                        'add_on_to' => $order->add_on_to_dine_order_id,
                        'transaction_id' => $order->transaction_id,
                        'parent_transaction_id' => data_get($order, 'transaction.parent_transaction_id'),
                    ])->all(),
            ],

            // Opens an equal split of the table's unpaid bills through the real service, so a step can look at the
            // guest side while a split is open: --arg=name=<table> --arg=parts=<n> --arg=cashier=<email> (needs an
            // open shift, `pos.open-shift`). Returns the split id and its part count.
            'dine.split-open' => function (array $options): array {
                $table = DiningTable::where('name', $options['name'])->firstOrFail();
                $cashier = User::where('email', $options['cashier'] ?? 'cashier@e2e.test')->firstOrFail();
                $split = app(BillSplitService::class)->create($table, (int) ($options['parts'] ?? 2), $cashier);

                return ['split_id' => $split->id, 'parts' => $split->parts()->count()];
            },

            // The split rows of the table --arg=name=<table>: a step proves a refused split wrote nothing, and a
            // cancelled one kept its paid parts (#427).
            'dine.split-state' => function (array $options): array {
                $table = DiningTable::where('name', $options['name'])->firstOrFail();
                $splitIds = BillSplit::where('dine_table_id', $table->id)->pluck('id');

                return [
                    'splits' => $splitIds->count(),
                    'open_splits' => BillSplit::whereIn('id', $splitIds)->where('status', BillSplit::STATUS_OPEN)->count(),
                    'parts' => BillSplitPart::whereIn('bill_split_id', $splitIds)->count(),
                    'paid_parts' => BillSplitPart::whereIn('bill_split_id', $splitIds)->where('status', BillSplitPart::STATUS_PAID)->count(),
                ];
            },

            // The moves of --arg=order_id=<id>, newest first, for a step to read AC-15 back (who, from, to).
            'dine.move-state' => function (array $options): array {
                $audits = AuditLog::where('event', 'dine_order.moved')
                    ->where('auditable_id', (int) $options['order_id'])
                    ->orderByDesc('id')
                    ->get();

                return [
                    'moves' => $audits->count(),
                    'user_id' => $audits->first()?->user_id,
                    'before' => $audits->first()?->before,
                    'after' => $audits->first()?->after,
                    'order_ids' => $audits->first()?->meta['order_ids'] ?? [],
                ];
            },
        ];
    }
}
