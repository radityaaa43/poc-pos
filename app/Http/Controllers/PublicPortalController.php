<?php

namespace App\Http\Controllers;

use App\Models\PaymentSetting;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PublicPortalController extends Controller
{
    public function showTransaction(Request $request, $invoice)
    {
        $transaction = Transaction::where('invoice', $invoice)
            ->where('access_token', $request->token)
            ->with(['details.product', 'details.modifiers', 'customer', 'receivable', 'cashier:id,name'])
            ->firstOrFail();

        return Inertia::render('Public/TransactionDetail', [
            'transaction' => [
                'invoice' => $transaction->invoice,
                'created_at' => $transaction->created_at?->toISOString(),
                'payment_method' => $transaction->payment_method,
                'payment_status' => $transaction->payment_status,
                'grand_total' => (int) $transaction->grand_total,
                'amount_due' => $transaction->reducedAmountDue(),
                'discount' => (int) $transaction->discount,
                'shipping_cost' => (int) $transaction->shipping_cost,
                'tax_total' => (int) $transaction->tax_total,
                'tax_included' => (int) $transaction->tax_included,
                'tax_included_rate' => $transaction->tax_included_rate,
                'tax_rate' => (float) $transaction->tax_rate,
                'tax_kind' => $transaction->tax_kind,
                'service_charge' => (int) $transaction->service_charge,
                'cash' => (int) $transaction->cash,
                'change' => (int) $transaction->change,
                'cash_rounding' => (int) $transaction->cash_rounding,
                'customer_name' => $transaction->customer?->name ?? 'Umum',
                'cashier_name' => $transaction->cashier?->name ?? '-',
                'details' => $transaction->details->map(fn ($d) => [
                    'product_title' => $d->product?->title ?? '-',
                    'qty' => $d->qty,
                    'price' => (int) $d->price,
                    'note' => $d->note,
                    'modifiers' => $d->modifiers->map->only(['option_name', 'price_delta']),
                ]),
                'receivable' => $transaction->receivable ? [
                    'id' => $transaction->receivable->id,
                    'total' => (int) $transaction->receivable->total,
                    'paid' => (int) $transaction->receivable->paid,
                    'due_date' => $transaction->receivable->due_date?->toISOString(),
                    'status' => $transaction->receivable->status,
                    'remaining' => max(0, (int) $transaction->receivable->total - (int) $transaction->receivable->paid),
                ] : null,
            ],
            'token' => $request->token,
            // Flashed by payReceivable() when the payment cannot start.
            'error' => session('error'),
        ])->toResponse($request)->header('Cache-Control', 'no-store, max-age=0');
    }

    public function payReceivable(Request $request, Receivable $receivable)
    {
        $transaction = $receivable->transaction()->with('warehouse.outlet')->firstOrFail();
        abort_if($transaction->access_token !== $request->token, 403);

        $paymentGateway = app(PaymentGatewayManager::class);
        $paymentSetting = PaymentSetting::forOutlet($transaction->warehouse?->outlet);
        $gateway = $paymentSetting?->default_gateway ?? 'midtrans';

        if (! $paymentSetting || ! $paymentSetting->isGatewayReady($gateway)) {
            return back()->with('error', 'Gateway pembayaran belum dikonfigurasi.');
        }

        // Charge what the customer still owes, never the invoice total (it may be partly paid).
        $amount = (int) round($receivable->remaining);
        if ($amount <= 0) {
            return back()->with('error', 'Piutang ini sudah lunas.');
        }

        $response = $paymentGateway->createPayment($transaction, $gateway, $paymentSetting, $amount);

        if (isset($response['payment_url'])) {
            $transaction->update([
                'payment_reference' => $response['reference'] ?? null,
                'payment_url' => $response['payment_url'] ?? null,
            ]);
        }

        if (isset($response['payment_url'])) {
            return redirect($response['payment_url']);
        }

        return back()->with('error', 'Gagal memproses pembayaran.');
    }
}
