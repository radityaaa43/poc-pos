<?php

namespace App\Testing\E2e;

use App\Models\Customer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

/**
 * Registered by AppServiceProvider only when APP_ENV=e2e. Nothing here may run anywhere else.
 */
class E2eServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // A running `npm run dev` writes public/hot; e2e always serves the built assets.
        Vite::useHotFile(storage_path('framework/e2e.hot'));

        // #612: `crm.points-race` leaves a marker; the first retrieval of that customer inside a checkout request
        // lowers the balance through the query builder, so the controller's model keeps the stale pre-lock value.
        // That reproduces a lost race (balance read before the lock) from a browser; PHPUnit proves the real one.
        Event::listen('eloquent.retrieved: '.Customer::class, function (Customer $customer): void {
            if (app()->runningInConsole()
                || ! request()->routeIs('transactions.store', 'transactions.sync', 'api.pos.checkout', 'api.pos.transactions.sync')) {
                return;
            }

            $to = Cache::pull("e2e:points-race:{$customer->id}");
            if ($to !== null) {
                DB::table('customers')->where('id', $customer->id)->update(['loyalty_points' => (int) $to]);
            }
        });

        // Each request is a fresh PHP process under `artisan serve`, so faking in boot() is enough.
        // Http::preventStrayRequests() is deliberately not used: other outbound HTTP may be legitimate.
        $midtrans = function (Request $request) {
            $orderId = $request['transaction_details']['order_id'] ?? 'e2e-order';

            return Http::response([
                'order_id' => $orderId,
                'token' => 'e2e-snap-token',
                'redirect_url' => "http://pay.e2e.test/midtrans/{$orderId}",
                'qr_string' => "00020101e2e-qris-{$orderId}",
            ], 201);
        };

        // Core API: a superseded guest charge is expired there (a successful expiry answers status_code 407).
        $midtransExpire = fn () => Http::response(['status_code' => '407', 'transaction_status' => 'expire'], 200);

        Http::fake([
            'app.sandbox.midtrans.com/*' => $midtrans,
            'app.midtrans.com/*' => $midtrans,
            'api.sandbox.midtrans.com/*' => $midtransExpire,
            'api.midtrans.com/*' => $midtransExpire,
            // Before the catch-all below: the first matching fake answers.
            'api.xendit.co/invoices/*' => fn () => Http::response(['status' => 'EXPIRED'], 200),
            'api.xendit.co/*' => function (Request $request) {
                $externalId = $request['external_id'] ?? 'e2e-order';

                return Http::response([
                    'id' => "e2e-invoice-{$externalId}",
                    'invoice_url' => "http://pay.e2e.test/xendit/{$externalId}",
                    'qr_string' => "00020101e2e-qris-{$externalId}",
                ], 200);
            },
            // Per-outlet `wa_service_url` setting seeded by E2eSeeder.
            'wa.e2e.test/*' => fn () => Http::response(['connected' => true, 'status' => true]),
        ]);

        $this->commands([ResetCommand::class, ArrangeCommand::class]);
    }
}
