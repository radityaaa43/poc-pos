<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreReadyScreenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'language' => ['required', 'in:id,en'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => __('messages.ready_screen.name_required'),
            'language.required' => __('messages.ready_screen.language'),
            'language.in' => __('messages.ready_screen.language'),
        ];
    }
}
