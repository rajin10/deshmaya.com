@extends('layouts.app')
@section('title', 'Contact Us')
@section('description', 'Contact Deshmaya to discuss agricultural sourcing, export requirements and business inquiries.')
@section('content')
@php($officeAddress = setting('contact.address', config('site-settings.groups.contact.values.address')))
@php($whatsapp = setting('contact.whatsapp', config('site-settings.groups.contact.values.whatsapp')))
<section class="contact-map-section">
    <div class="container-shell">
        <div class="contact-map-frame">
            <img class="contact-map-hero" src="{{ asset('images/export-world-map-bangladesh.svg') }}" alt="World map showing Deshmaya export routes from Bangladesh" fetchpriority="high">
            <div class="contact-channel-panel">
                <h1>Get in touch</h1>
                @if(setting('contact.phone_primary') || $whatsapp || setting('contact.email_primary'))
                    <div class="contact-channel-list">
                        @if($phone = setting('contact.phone_primary'))
                            <a class="contact-channel" href="tel:{{ preg_replace('/[^\d+]/', '', $phone) }}">
                                <span class="contact-channel__icon" aria-hidden="true">☎</span>
                                <span><small>Phone</small>{{ $phone }}</span>
                            </a>
                        @endif
                        @if($whatsapp)
                            <a class="contact-channel" href="https://wa.me/{{ preg_replace('/\D/', '', $whatsapp) }}" target="_blank" rel="noopener noreferrer">
                                <span class="contact-channel__icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="currentColor">
                                        <path d="M20.52 3.48A11.82 11.82 0 0 0 12.1 0C5.55 0 .22 5.33.22 11.9c0 2.1.55 4.14 1.59 5.95L.08 24l6.34-1.66a11.87 11.87 0 0 0 5.68 1.45h.01c6.56 0 11.89-5.33 11.9-11.89a11.82 11.82 0 0 0-3.49-8.42ZM12.1 21.77h-.01a9.87 9.87 0 0 1-5.03-1.38l-.36-.21-3.74.98 1-3.65-.24-.37a9.86 9.86 0 0 1-1.51-5.26c0-5.45 4.44-9.89 9.9-9.89a9.83 9.83 0 0 1 6.99 2.9 9.83 9.83 0 0 1 2.89 6.99c0 5.45-4.44 9.89-9.89 9.89Zm5.43-7.4c-.3-.15-1.76-.87-2.03-.97-.28-.1-.48-.15-.67.15-.2.3-.77.97-.94 1.16-.17.2-.35.23-.65.08-.3-.15-1.25-.46-2.39-1.48-.88-.79-1.48-1.76-1.65-2.06-.18-.3-.02-.46.13-.61.13-.13.3-.35.45-.52.15-.18.2-.3.3-.5.1-.2.05-.37-.03-.52-.07-.15-.67-1.61-.91-2.21-.24-.58-.49-.5-.67-.51l-.57-.01c-.2 0-.52.07-.79.37-.27.3-1.04 1.02-1.04 2.48s1.06 2.88 1.21 3.08c.15.2 2.1 3.2 5.08 4.49.71.3 1.26.49 1.69.62.71.23 1.36.2 1.87.12.57-.08 1.76-.72 2.01-1.41.25-.7.25-1.29.17-1.42-.07-.12-.27-.2-.57-.35Z"/>
                                    </svg>
                                </span>
                                <span><small>WhatsApp</small>Message us now</span>
                            </a>
                        @endif
                        @if($email = setting('contact.email_primary'))
                            <a class="contact-channel" href="mailto:{{ $email }}">
                                <span class="contact-channel__icon" aria-hidden="true">✉</span>
                                <span><small>E-mail</small>{{ $email }}</span>
                            </a>
                        @endif
                    </div>
                @else
                    <p class="contact-channel-empty">Send us your questions and requests using the form below.</p>
                @endif
            </div>
        </div>
    </div>
</section>

<section class="section-shell contact-section">
    <div class="container-shell contact-page-layout{{ $officeAddress ? '' : ' contact-page-layout--single' }}">
        <div class="form-panel contact-form-panel">
            <div class="form-panel__heading">
                <p class="eyebrow">Contact form</p>
                <h2>Write to us</h2>
                <p>Fill in the form with your questions and requests; we will get back to you shortly.</p>
            </div>
            @if (session('status'))
                <p role="status" class="form-alert form-alert--success">{{ session('status') }}</p>
            @endif
            @if ($errors->any())
                <div role="alert" class="form-alert form-alert--error">Please review the highlighted fields and try again.</div>
            @endif

            <form method="POST" action="{{ route('contact.submit') }}" class="form-grid">
                @csrf
                <div class="honeypot-field" aria-hidden="true">
                    <label for="contact-website">Leave this field empty</label>
                    <input id="contact-website" type="text" name="website" tabindex="-1" autocomplete="off">
                </div>
                <div class="form-field form-field--full">
                    <label for="contact-name">Your name <span aria-hidden="true">*</span></label>
                    <input id="contact-name" name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name" placeholder="John Smith" @error('name') aria-invalid="true" @enderror>
                    @error('name')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="contact-company">Company <span aria-hidden="true">*</span></label>
                    <input id="contact-company" name="company" value="{{ old('company') }}" required maxlength="180" autocomplete="organization" placeholder="Company Ltd." @error('company') aria-invalid="true" @enderror>
                    @error('company')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="contact-country">Country <span aria-hidden="true">*</span></label>
                    <input id="contact-country" name="country" value="{{ old('country') }}" required maxlength="100" autocomplete="country-name" placeholder="Bangladesh" @error('country') aria-invalid="true" @enderror>
                    @error('country')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="contact-email">E-mail <span aria-hidden="true">*</span></label>
                    <input id="contact-email" type="email" name="email" value="{{ old('email') }}" required maxlength="254" autocomplete="email" placeholder="you@company.com" @error('email') aria-invalid="true" @enderror>
                    @error('email')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field">
                    <label for="contact-phone">Phone / WhatsApp</label>
                    <input id="contact-phone" type="tel" name="phone" value="{{ old('phone') }}" maxlength="50" autocomplete="tel" placeholder="+880 1XXX XXXXXX" @error('phone') aria-invalid="true" @enderror>
                    @error('phone')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field form-field--full">
                    <label for="contact-products">Products you are interested in</label>
                    <input id="contact-products" name="products" value="{{ old('products') }}" maxlength="500" placeholder="Mango, ginger, turmeric ..." @error('products') aria-invalid="true" @enderror>
                    @error('products')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="form-field form-field--full">
                    <label for="contact-message">Message</label>
                    <textarea id="contact-message" name="message" rows="5" maxlength="5000" placeholder="Quantity, packaging, delivery terms, requested shipping date ..." @error('message') aria-invalid="true" @enderror>{{ old('message') }}</textarea>
                    @error('message')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                @if ($turnstileSiteKey)
                    <div class="form-field form-field--full">
                        <div class="cf-turnstile" data-sitekey="{{ $turnstileSiteKey }}"></div>
                        @error('cf-turnstile-response')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                @elseif (app()->isProduction())
                    <p role="alert" class="field-error form-field--full">Online form security is not configured. Please contact us using the details above.</p>
                @endif
                <div class="form-field--full">
                    <button type="submit" class="button button--primary">Send inquiry <span aria-hidden="true">→</span></button>
                </div>
            </form>
        </div>

        @if($officeAddress)
            <aside class="contact-office-card">
                <p class="eyebrow">Our location</p>
                <h2>Head office</h2>
                <p>{{ $officeAddress }}</p>
                <a href="https://maps.google.com/?q={{ urlencode($officeAddress) }}" target="_blank" rel="noopener noreferrer">Show on map <span aria-hidden="true">↗</span></a>
            </aside>
        @endif
    </div>
</section>
@endsection

@if ($turnstileSiteKey)
    @push('head')
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endpush
@endif
