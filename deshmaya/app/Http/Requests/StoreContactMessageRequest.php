<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreContactMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // V127: quote form er moto Bangla/fullwidth digit
        // phone ASCII — na hole asol buyer atke jeto.
        if (is_string($this->input('phone'))) {
            $this->merge(['phone' => trim(
                \App\Support\ContactGuard::normalize($this->input('phone')))]);
        }
    }

    public function rules(): array
    {
        return [
            // V126: quote form er motoi — invisible-only field
            // blank lead, garbage phone unreachable lead banato.
            'name' => ['required', 'string', 'max:120', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'company' => ['required', 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'country' => ['required', 'string', 'max:100', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'email' => ['required', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:50',
                'regex:/^\(?\+?(?:[0-9][\s\-().\/]*){5,14}[0-9](?:\s*(?:ext\.?|x|#)\s*\d{1,6})?$/i'],
            'products' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'message' => ['nullable', 'string', 'max:5000', \App\Support\TextGuard::visible()],
        ];
    }
}
