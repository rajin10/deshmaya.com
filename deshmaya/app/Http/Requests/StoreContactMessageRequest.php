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
            $this->merge(['phone' => \App\Support\ContactGuard::phoneInput(
                $this->input('phone'))]); // V160
        }
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Please tell us your name.',
            'company.required' => 'Please tell us your company name.',
            'country.required' => 'Please tell us your country.',
            'email.required' => 'Please give an email address we can reply to.',
            'email.email' => 'That email address does not look complete. Please check it.',
            'phone.regex' => 'That phone number does not look complete. Please include your country code.',
        ];
    }

    public function rules(): array
    {
        return [
            // V126: quote form er motoi — invisible-only field
            // blank lead, garbage phone unreachable lead banato.
            'name' => ['required', 'string', 'max:120', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'company' => ['required', 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'country' => ['required', 'string', 'max:100', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'email' => ['required', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:50',
                'regex:/^\(?\+?(?:[0-9][\s\-().\/]*){5,14}[0-9](?:\s*(?:ext\.?|x|#)\s*\d{1,6})?$/i'],
            'products' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'message' => ['nullable', 'string', 'max:5000', \App\Support\TextGuard::visible()],
        ];
    }
}
