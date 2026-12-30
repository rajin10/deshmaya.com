<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // V122: Bangla/fullwidth digit phone ASCII kore nao —
        // na hole niche regex e asol buyer o atke jeto.
        // V134: product page kholar pore product deactivate
        // hole form dead-end hoto (selector nai, lead hariye
        // jeto). Naam snapshot rekhe product_id baad dao.
        // V136: product_name client theke neya hobe na — lomba/
        // array value te 500, spoofed naam lead e boshto.
        // Snapshot sudhu server thekei (inactive product).
        $this->merge(['product_name' => null]);
        if (is_numeric($this->input('product_id'))) {
            $product = \App\Models\Product::withTrashed()
                ->find((int) $this->input('product_id'));
            if (! $product || $product->trashed() || ! $product->is_active) {
                $this->merge([
                    'product_id' => null,
                    'product_name' => $product?->name,
                ]);
            }
        }
        if (is_string($this->input('phone'))) {
            $this->merge(['phone' => trim(
                \App\Support\ContactGuard::normalize($this->input('phone')))]);
        }
    }

    public function rules(): array
    {
        return [
            // V122: invisible-only name/country blank buyer
            // banato; "call-me" phone success bole unreachable
            // buyer rekhe dito.
            'name' => ['required', 'string', 'max:120',
                \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'company' => ['nullable', 'string', 'max:180',
                \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'email' => ['required', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:50',
                // V126: dot/slash separator ar (+44) form o cholbe.
                'regex:/^\(?\+?(?:[0-9][\s\-().\/]*){5,14}[0-9](?:\s*(?:ext\.?|x|#)\s*\d{1,6})?$/i'],
            'country' => ['required', 'string', 'max:100',
                \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'product_id' => [
                'nullable',
                'integer',
                Rule::exists('products', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true),
            ],
            'quantity' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999.999'],
            'unit' => ['required', Rule::in(['kg', 'tonnes', 'cartons', 'containers'])],
            'message' => ['nullable', 'string', 'max:5000',
                \App\Support\TextGuard::visible()],
        ];
    }

    public function messages(): array
    {
        return [
            'product_id.exists' => 'Please select an available product.',
        ];
    }
}
