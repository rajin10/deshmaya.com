@extends('layouts.app')
@section('title', 'Request a Quote')
@section('description', 'Request pricing and availability for fresh produce and agricultural products from Bangladesh.')
@section('content')
    {{-- V153: old input middleware filter kore; blade re-flash old value dhore rakhto. --}}
<x-page-banner title="Request a Quote" subtitle="Tell us what your business needs." tone="produce" image="/images/features/home-shipment.jpg" />

<section class="section-shell">
    <x-quote-success-modal />
    <div class="container-shell quote-layout">
        <aside class="quote-intro">
            <p class="eyebrow">Let’s work together</p>
            <h2>Tell us about your requirements.</h2>
            <p>Share the product, quantity and destination you have in mind. Our export team will review your request and follow up with availability and next steps.</p>
            <x-picture class="quote-intro__image" src="/images/homepage-banner.jpg" alt="Fresh export produce" />
            <div class="quote-points">
                <p><span aria-hidden="true">✓</span> Product and seasonal availability</p>
                <p><span aria-hidden="true">✓</span> Buyer-specific packing options</p>
                <p><span aria-hidden="true">✓</span> Clear export coordination</p>
            </div>
        </aside>

        <div class="form-panel form-panel--quote">
            <div class="form-panel__heading"><p class="eyebrow">Buyer inquiry form</p><h2>Quote Request</h2><p>Share your destination, product and estimated quantity. We will confirm current availability, grading, packing and price for your order. Prices are confirmed per order and season.</p><p>Fields marked <span aria-hidden="true">*</span> are required. We use your details only to prepare your quotation.</p></div>
            @if (session('status'))
                <p role="status" class="form-alert form-alert--success">{{ session('status') }}</p>
            @endif
            @if ($errors->any())
                <div role="alert" class="form-alert form-alert--error">Please review the highlighted fields and try again.</div>
            @endif

            <form method="POST" action="{{ route('request-quote.submit') }}" class="form-grid">
                @csrf
                <div class="honeypot-field" aria-hidden="true">
                    <label for="quote-website">Leave this field empty</label>
                    <input id="quote-website" type="text" name="website" tabindex="-1" autocomplete="off">
                </div>
                <div class="form-field">
                    <label for="quote-name">Full Name <span aria-hidden="true">*</span></label>
                    <input id="quote-name" name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name" placeholder="Your full name" @error('name') aria-invalid="true" aria-describedby="quote-name-error" @enderror>
                    @error('name')<p class="field-error" id="quote-name-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="quote-company">Company Name <span class="field-optional">(Optional)</span></label>
                    <input id="quote-company" name="company" value="{{ old('company') }}" maxlength="180" autocomplete="organization" placeholder="Your company" @error('company') aria-invalid="true" aria-describedby="quote-company-error" @enderror>
                    @error('company')<p class="field-error" id="quote-company-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="quote-email">Email Address <span aria-hidden="true">*</span></label>
                    <input id="quote-email" type="email" name="email" value="{{ old('email') }}" required maxlength="254" autocomplete="email" placeholder="you@company.com" @error('email') aria-invalid="true" aria-describedby="quote-email-error" @enderror>
                    @error('email')<p class="field-error" id="quote-email-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="quote-phone">Phone Number <span class="field-optional">(Optional)</span></label>
                    <input id="quote-phone" type="tel" name="phone" value="{{ old('phone') }}" maxlength="50" autocomplete="tel" placeholder="+880 1XXX XXXXXX" @error('phone') aria-invalid="true" aria-describedby="quote-phone-error" @enderror>
                    @error('phone')<p class="field-error" id="quote-phone-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="quote-country">Destination Country <span aria-hidden="true">*</span></label>
                    <input id="quote-country" name="country" value="{{ old('country') }}" required maxlength="100" autocomplete="country-name" placeholder="Where should we ship?" @error('country') aria-invalid="true" aria-describedby="quote-country-error" @enderror>
                    @error('country')<p class="field-error" id="quote-country-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="quote-product">Product <span class="field-optional">(Optional)</span></label>
                    <select id="quote-product" name="product_id" @error('product_id') aria-invalid="true" aria-describedby="quote-product-error" @enderror>
                        <option value="">Select a product</option>
                        {{-- V158: SalesTools er moto normKey count — "Mango" ar " mango "/NBSP variant exact-match e alada porto, #id asto na. --}}
                        @php $dmNameCounts = array_count_values($products->map(fn ($p) => \App\Support\TextGuard::normKey($p->name))->all()); @endphp
                        @foreach ($products as $product)
                            {{-- V134: ek naam er dui product alada bujha jeto na. --}}
                            <option value="{{ $product->id }}" @selected((string) old('product_id', $selectedProductId) === (string) $product->id)>{{ trim($product->name) }}@if (($dmNameCounts[\App\Support\TextGuard::normKey($product->name)] ?? 0) > 1) #{{ $product->id }}@endif</option>
                        @endforeach
                        {{-- V162: validation error er pore inactive product selected-i thakbe. --}}
                        @if (! empty($inactiveProduct))
                            <option value="{{ $inactiveProduct->id }}" selected>{{ trim($inactiveProduct->name) }} (inactive)</option>
                        @endif
                    </select>
                    @error('product_id')<p class="field-error" id="quote-product-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="quote-quantity">Estimated Quantity <span aria-hidden="true">*</span></label>
                    <input id="quote-quantity" type="number" name="quantity" value="{{ old('quantity') }}" min="0.001" step="0.001" required placeholder="e.g. 500" @error('quantity') aria-invalid="true" aria-describedby="quote-quantity-error" @enderror>
                    @error('quantity')<p class="field-error" id="quote-quantity-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="quote-unit">Unit <span aria-hidden="true">*</span></label>
                    <select id="quote-unit" name="unit" required @error('unit') aria-invalid="true" aria-describedby="quote-unit-error" @enderror>
                        @foreach (['kg' => 'Kilograms', 'tonnes' => 'Tonnes', 'cartons' => 'Cartons', 'containers' => 'Containers'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('unit', 'kg') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('unit')<p class="field-error" id="quote-unit-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field form-field--full">
                    <label for="quote-message">Additional Details <span class="field-optional">(Optional)</span></label>
                    <textarea id="quote-message" name="message" rows="4" maxlength="5000" placeholder="Product specifications, timing or other requirements..." @error('message') aria-invalid="true" aria-describedby="quote-message-error" @enderror>{{ old('message') }}</textarea>
                    @error('message')<p class="field-error" id="quote-message-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field--full">
                    <button type="submit" class="button button--primary button--wide">Submit Quote Request <span aria-hidden="true">→</span></button>
                </div>
            </form>
        </div>
    </div>
</section>
@endsection
