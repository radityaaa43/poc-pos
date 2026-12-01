<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VoidOperatingExpenseRequest extends FormRequest
{
    /** The route's permission authorizes; the controller keeps the user to her own outlets. */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason' => __('messages.expense.reason_invalid'),
        ];
    }
}
