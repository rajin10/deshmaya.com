<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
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
        // V154: sudhu asol integer shape (int, ba +/0 shoho
        // digit-string, TextGuard::integerValue er motoi)
        // holei snapshot/dedupe — float 1.9/"1e3"/overflow
        // string (int) cast e product 1 hoye jeto, validation
        // 422 na diye lead bhul product e boshto.
        $rawProductId = $this->input('product_id');
        $productIdInt = null;
        if (is_int($rawProductId)) {
            $productIdInt = $rawProductId;
        } elseif (is_string($rawProductId)
            && preg_match('/^[+-]?\d+$/', trim($rawProductId)) === 1) {
            $significant = ltrim(ltrim(trim($rawProductId), '+-'), '0');
            if (strlen($significant) <= 18) {
                $productIdInt = (int) trim($rawProductId);
            }
        }
        // V153: dedupe er jonno asol product id mone rakho —
        // deactivate er pore resubmit e product_id null hoye
        // duplicate lead banto. Client spoof korte parbe na,
        // ekhanei overwrite.
        $this->merge(['dedupe_product_id' => $productIdInt]);
        if ($productIdInt !== null) {
            $product = \App\Models\Product::withTrashed()
                ->find($productIdInt);
            if (! $product || $product->trashed() || ! $product->is_active) {
                $this->merge([
                    'product_id' => null,
                    'product_name' => $product?->name,
                ]);
            }
        }
        if (is_string($this->input('phone'))) {
            $this->merge(['phone' => \App\Support\ContactGuard::phoneInput(
                $this->input('phone'))]); // V160
        }
    }

    /**
     * V163: product page theke submit er pore product
     * inactive/trashed hole back() sei page ei ferot
     * pathato, kintu show() active-only bole 404 — error
     * shoho lead hariye jeto. Tokhon quote form ei pathao
     * (old dedupe id theke inactive option dekhabe, V162);
     * baki khetre default back().
     */
    protected function failedValidation(Validator $validator): void
    {
        if ($this->expectsJson()) {
            parent::failedValidation($validator);
        }
        $productId = $this->input('dedupe_product_id');
        $redirect = url()->previous();
        if (is_int($productId)) {
            $product = \App\Models\Product::withTrashed()
                ->find($productId);
            if ($product
                && ($product->trashed() || ! $product->is_active)) {
                $redirect = route('request-quote');
            }
        }
        // prepareForValidation er merge original request e
        // jay na bole handler er flash e dedupe_product_id
        // thakto na — inactive product form theke hariye
        // jeto. Old input nijei sajiye redirect dao.
        $input = $this->except(['password',
            'password_confirmation', 'current_password']);
        $input['dedupe_product_id'] = $productId;
        $input['product_id'] = $this->input('product_id');

        throw new \Illuminate\Http\Exceptions\HttpResponseException(
            redirect($redirect)->withInput($input)
                ->withErrors($validator));
    }

    public function rules(): array
    {
        return [
            // V122: invisible-only name/country blank buyer
            // banato; "call-me" phone success bole unreachable
            // buyer rekhe dito.
            'name' => ['required', 'string', 'max:120',
                \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'company' => ['nullable', 'string', 'max:180',
                \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'email' => ['required', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:50',
                // V126: dot/slash separator ar (+44) form o cholbe.
                'regex:/^\(?\+?(?:[0-9][\s\-().\/]*){5,14}[0-9](?:\s*(?:ext\.?|x|#)\s*\d{1,6})?$/i'],
            'country' => ['required', 'string', 'max:100',
                \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'product_id' => [
                'nullable',
                'integer',
                \App\Support\TextGuard::integerValue(),
                // V154: nested array id te exists query 500
                // dito — age fail hole exists cholbe na.
                'bail',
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
