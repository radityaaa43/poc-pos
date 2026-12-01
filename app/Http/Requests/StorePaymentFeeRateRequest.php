<?php

namespace App\Http\Requests;

use App\Services\OutletAccessService;
use App\Services\TransactionTenderService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaymentFeeRateRequest extends FormRequest
{
    // The route's permission:payment-fees-manage middleware authorizes.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $outletIds = app(OutletAccessService::class)->accessibleOutlets($this->user())->modelKeys();

        return [
            'outlet_id' => ['required', 'integer', Rule::in($outletIds)],
            'method' => ['required', 'string', Rule::in(TransactionTenderService::METHODS)],
            'rate_percent' => ['required', 'numeric', 'between:0,100', 'decimal:0,2'],
            'fixed_amount' => ['required', 'integer', 'between:0,1000000'],
            // The business day is Jakarta's, as everywhere money is dated.
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Jakarta')->toDateString()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        // There is no Indonesian validation file, so the errors a user can reach are translated here.
        return [
            'outlet_id' => __('messages.payment_fees.outlet'),
            'method' => __('messages.payment_fees.method'),
            'rate_percent' => __('messages.payment_fees.rate_percent'),
            'fixed_amount' => __('messages.payment_fees.fixed_amount'),
            'effective_from' => __('messages.payment_fees.effective_from'),
        ];
    }
}
