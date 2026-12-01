<?php

namespace App\Http\Requests;

use App\Services\FixedCostService;
use App\Services\OutletAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFixedCostRequest extends FormRequest
{
    /** The route's permission and the outlet rule do the authorizing. */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $outlets = app(OutletAccessService::class)->accessibleOutlets($this->user());
        $lastMonth = FixedCostService::currentMonth()->subMonth()->format('Y-m');

        return [
            'outlet_id' => ['required', 'integer', Rule::in($outlets->modelKeys())],
            'name' => ['required', 'string', 'max:100'],
            'monthly_amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'start_month' => ['bail', 'required', 'date_format:Y-m', 'after_or_equal:'.$lastMonth],
            'end_month' => ['bail', 'nullable', 'date_format:Y-m', 'after_or_equal:start_month'],
        ];
    }

    /** One text per field, in the user's language. An outsider's outlet and a missing one read the same. */
    public function messages(): array
    {
        return [
            'outlet_id' => __('messages.fixed_costs.outlet'),
            'name.required' => __('messages.fixed_costs.name_required'),
            'name.max' => __('messages.fixed_costs.name_max'),
            'monthly_amount' => __('messages.fixed_costs.amount'),
            'start_month' => __('messages.fixed_costs.start_month'),
            'end_month' => __('messages.fixed_costs.end_month'),
        ];
    }
}
