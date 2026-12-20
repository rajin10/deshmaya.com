<footer class="site-footer">
    <div class="container-shell site-footer__main">
        <div class="site-footer__brand">
            <a href="{{ route('home') }}" class="brand-lockup brand-lockup--footer">
                <img src="{{ asset('images/deshmaya-footer-logo.jpeg') }}"
                    alt="{{ setting('general.site_name', 'Deshmaya') }}" class="brand-lockup__image brand-lockup__image--footer"
                    width="200" height="67" loading="lazy">
            </a>
            @if($tagline = setting('general.tagline'))<p class="site-footer__tagline">{{ $tagline }}</p>@endif
            @if($footerText = setting('general.footer_text'))<p class="site-footer__copy">{{ $footerText }}</p>@else<p class="site-footer__copy">Fresh agricultural products, sourced in Bangladesh and prepared for global markets.</p>@endif
        </div>

        <div class="site-footer__column">
            <h2>Explore</h2>
            <nav aria-label="Footer navigation">
                @foreach(config('site.menu') as $item)
                    @if($item['enabled'] && $item['route'])
                        <a href="{{ route($item['route']) }}">{{ $item['label'] }}</a>
                    @endif
                @endforeach
            </nav>
        </div>

        <div class="site-footer__column">
            <h2>Get in touch</h2>
            <div class="site-footer__contact">
                @if($address = setting('contact.address'))<p>{{ $address }}</p>@endif
                @if($phone = setting('contact.phone_primary', config('site-settings.groups.contact.values.phone_primary')))<a href="tel:{{ preg_replace('/[^\d+]/', '', $phone) }}">{{ $phone }}</a>@endif
                @if($email = setting('contact.email_primary', config('site-settings.groups.contact.values.email_primary')))<a href="mailto:{{ $email }}">{{ $email }}</a>@endif
                <a class="site-footer__quote" href="{{ route('request-quote') }}">Request a Quote <span aria-hidden="true">→</span></a>
            </div>
            @php
                $footerSocialNetworks = [
                    'facebook' => ['label' => 'Facebook', 'icon' => 'f'],
                    'instagram' => ['label' => 'Instagram', 'icon' => '◎'],
                    'linkedin' => ['label' => 'LinkedIn', 'icon' => 'in'],
                    'youtube' => ['label' => 'YouTube', 'icon' => '▶'],
                    'x' => ['label' => 'X', 'icon' => 'X'],
                    'tiktok' => ['label' => 'TikTok', 'icon' => '♪'],
                ];
            @endphp
            <div class="social-links social-links--footer">
                @foreach($footerSocialNetworks as $network => $social)
                    @if($url = setting("social.$network"))
                        <a href="{{ $url }}" data-network="{{ $network }}" target="_blank" rel="noopener noreferrer" aria-label="Follow Deshmaya on {{ $social['label'] }}" title="{{ $social['label'] }}">
                            <span aria-hidden="true">{{ $social['icon'] }}</span>
                        </a>
                    @endif
                @endforeach
            </div>
        </div>
    </div>
    <div class="site-footer__bottom">
        <div class="container-shell">
            <p>{{ setting('general.copyright_text') ?: '© '.date('Y').' '.setting('general.site_name', 'Deshmaya').'. All rights reserved.' }}</p>
            <a href="{{ route('contact') }}">Contact our team</a>
        </div>
    </div>
</footer>
@php($whatsappNumber = preg_replace('/\D+/', '', (string) setting('contact.whatsapp', config('site-settings.groups.contact.values.whatsapp'))))
@if($whatsappNumber !== '' && !request()->routeIs('contact', 'certifications'))
    <a class="whatsapp-float" href="https://wa.me/{{ $whatsappNumber }}" target="_blank" rel="noopener noreferrer"
        aria-label="Chat with Deshmaya on WhatsApp">
        <svg class="whatsapp-float__icon" aria-hidden="true" viewBox="0 0 24 24" fill="currentColor">
            <path d="M20.52 3.48A11.82 11.82 0 0 0 12.1 0C5.55 0 .22 5.33.22 11.9c0 2.1.55 4.14 1.59 5.95L.08 24l6.34-1.66a11.87 11.87 0 0 0 5.68 1.45h.01c6.56 0 11.89-5.33 11.9-11.89a11.82 11.82 0 0 0-3.49-8.42ZM12.1 21.77h-.01a9.87 9.87 0 0 1-5.03-1.38l-.36-.21-3.74.98 1-3.65-.24-.37a9.86 9.86 0 0 1-1.51-5.26c0-5.45 4.44-9.89 9.9-9.89a9.83 9.83 0 0 1 6.99 2.9 9.83 9.83 0 0 1 2.89 6.99c0 5.45-4.44 9.89-9.89 9.89Zm5.43-7.4c-.3-.15-1.76-.87-2.03-.97-.28-.1-.48-.15-.67.15-.2.3-.77.97-.94 1.16-.17.2-.35.23-.65.08-.3-.15-1.25-.46-2.39-1.48-.88-.79-1.48-1.76-1.65-2.06-.18-.3-.02-.46.13-.61.13-.13.3-.35.45-.52.15-.18.2-.3.3-.5.1-.2.05-.37-.03-.52-.07-.15-.67-1.61-.91-2.21-.24-.58-.49-.5-.67-.51l-.57-.01c-.2 0-.52.07-.79.37-.27.3-1.04 1.02-1.04 2.48s1.06 2.88 1.21 3.08c.15.2 2.1 3.2 5.08 4.49.71.3 1.26.49 1.69.62.71.23 1.36.2 1.87.12.57-.08 1.76-.72 2.01-1.41.25-.7.25-1.29.17-1.42-.07-.12-.27-.2-.57-.35Z"/>
        </svg>
        <span>Chat on WhatsApp</span>
    </a>
@endif
