<?php

namespace App\Http\Requests;

use App\Models\OperatingExpense;
use App\Services\OperatingExpenseService;
use App\Services\OutletAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOperatingExpenseRequest extends FormRequest
{
    /** The route's permission authorizes; the outlet rule below keeps the user to her own outlets. */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $service = app(OperatingExpenseService::class);

        return [
            'outlet_id' => ['required', 'integer', Rule::in(app(OutletAccessService::class)->accessibleOutlets($this->user())->modelKeys())],
            'expense_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$service->minDate(), 'before_or_equal:'.$service->today()],
            'category' => ['required', Rule::in(OperatingExpense::CATEGORIES)],
            'amount' => ['required', 'integer', 'min:1', 'max:'.OperatingExpense::MAX_AMOUNT],
            'note' => ['nullable', 'string', 'max:255'],
            'client_key' => ['required', 'uuid'],
        ];
    }

    /** The refusals a user can reach from the form, in their language: the app ships no Indonesian validation file. */
    public function messages(): array
    {
        return [
            'outlet_id' => __('messages.expense.outlet_invalid'),
            'expense_date' => __('messages.expense.date_invalid'),
            'category' => __('messages.expense.category_invalid'),
            'amount' => __('messages.expense.amount_invalid'),
            'note' => __('messages.expense.note_invalid'),
            'client_key' => __('messages.expense.key_invalid'),
        ];
    }
}
