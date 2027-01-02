@php
    $navChildActive = fn ($child) => request()->routeIs($child['route'])
        && collect($child['params'] ?? [])->every(fn ($v, $k) => (string) request()->route($k) === (string) $v)
        || ($child['route'] === 'journal' && request()->routeIs('blog.*'))
        || ($child['route'] === 'products.index' && request()->routeIs('products.show'));
    $navGroupActive = fn ($item) => collect($item['children'] ?? [])->contains(fn ($c) => $navChildActive($c));
@endphp
<header class="site-header" x-data="{ open: false }">
    @php($announcementEmail = setting('contact.email_primary', config('site-settings.groups.contact.values.email_primary')))
    @php($announcementPhone = setting('contact.phone_primary', config('site-settings.groups.contact.values.phone_primary')))
    <div class="announcement-bar">
        <div class="container-shell announcement-bar__inner">
            <p class="announcement-bar__left">
                <span>Dhaka, Bangladesh</span>
                <span class="announcement-bar__sep" aria-hidden="true">|</span>
                <span>Direct Export Desk: <a href="mailto:{{ $announcementEmail }}">{{ $announcementEmail }}</a></span>
                <span class="announcement-bar__sep" aria-hidden="true">|</span>
                <a href="tel:{{ preg_replace('/[^\d+]/', '', $announcementPhone) }}">{{ $announcementPhone }}</a>
            </p>
            <p class="announcement-bar__right">
                <span>Exporter Registration &bull; Food Grade License &bull; E-Trade License</span>
                <span class="announcement-bar__sep" aria-hidden="true">|</span>
                <span>Language: EN</span>
            </p>
        </div>
    </div>
    <div class="container-shell site-header__inner">
        <a href="{{ route('home') }}" class="brand-lockup" aria-label="{{ setting('general.site_name', 'Desh Maya') }} home">
            @if($logo = setting_url('general.logo', asset('images/logo.png')))
                <img src="{{ $logo }}" alt="{{ setting('general.site_name', 'Desh Maya') }}" class="brand-lockup__image" width="172" height="57">
            @else
                <span class="brand-lockup__mark" aria-hidden="true">D</span>
                <span class="brand-lockup__text"><strong>{{ setting('general.site_name', 'Desh Maya') }}</strong><small>Global Agri Exporter</small></span>
            @endif
        </a>

        <nav class="site-nav" aria-label="Main navigation">
            @foreach(config('site.menu') as $item)
                @if($item['enabled'])
                    @if(!empty($item['children']))
                        <div class="site-nav__dropdown" x-data="{ dropdownOpen: false }"
                             :class="{ 'is-open': dropdownOpen }"
                             @mouseenter="dropdownOpen = true" @mouseleave="dropdownOpen = false"
                             @keydown.escape="dropdownOpen = false; $refs.toggle.focus()"
                             @click.outside="dropdownOpen = false">
                            <button type="button" x-ref="toggle" class="site-nav__link site-nav__toggle @if($navGroupActive($item)) is-active @endif"
                                @click="dropdownOpen = !dropdownOpen"
                                :aria-expanded="dropdownOpen.toString()" aria-haspopup="true"
                                aria-controls="submenu-{{ \Illuminate\Support\Str::slug($item['label']) }}">
                                {{ $item['label'] }}
                                <svg class="site-nav__chevron" aria-hidden="true" viewBox="0 0 16 16" fill="none"><path d="m3 6 5 5 5-5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" /></svg>
                            </button>
                            <div class="site-nav__submenu" id="submenu-{{ \Illuminate\Support\Str::slug($item['label']) }}" aria-label="{{ $item['label'] }} submenu">
                                @foreach($item['children'] as $child)
                                    <a href="{{ route($child['route'], $child['params'] ?? []) }}"
                                        @class(['site-nav__submenu-link', 'is-active' => $navChildActive($child)])
                                        @if($navChildActive($child)) aria-current="page" @endif>{{ $child['label'] }}</a>
                                @endforeach
                            </div>
                        </div>
                    @elseif($item['route'])
                        <a href="{{ route($item['route']) }}" @class(['site-nav__link', 'is-active' => request()->routeIs($item['route'])]) @if(request()->routeIs($item['route'])) aria-current="page" @endif>{{ $item['label'] }}</a>
                    @endif
                @endif
            @endforeach
        </nav>

        <a href="{{ route('request-quote') }}" class="button button--header">Request a Quote <span aria-hidden="true">→</span></a>
        <button class="site-menu-toggle" type="button" @click="open = !open" :aria-expanded="open.toString()" aria-controls="mobile-navigation" :aria-label="open ? 'Close menu' : 'Open menu'">
            <span></span><span></span><span></span>
        </button>
    </div>

    <nav id="mobile-navigation" class="mobile-nav" x-show="open" x-cloak
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0 translate-y-2 scale-95"
        x-transition:enter-end="opacity-100 translate-y-0 scale-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100 translate-y-0 scale-100"
        x-transition:leave-end="opacity-0 translate-y-2 scale-95"
        @click.outside="open = false" @keydown.escape.window="open = false" aria-label="Mobile navigation">
        <div class="mobile-nav__heading">
            <span class="eyebrow">Explore</span>
            <strong>Discover Desh Maya</strong>
        </div>
        @foreach(config('site.menu') as $item)
            @if($item['enabled'])
                @if(!empty($item['children']))
                    <div class="mobile-nav__group">
                        <p class="mobile-nav__group-heading">{{ $item['label'] }}</p>
                        <div class="mobile-nav__submenu" aria-label="{{ $item['label'] }} submenu">
                            @foreach($item['children'] as $child)
                                <a href="{{ route($child['route'], $child['params'] ?? []) }}" @click="open = false"
                                    @class(['mobile-nav__sublink', 'is-active' => $navChildActive($child)])
                                    @if($navChildActive($child)) aria-current="page" @endif>{{ $child['label'] }}</a>
                            @endforeach
                        </div>
                    </div>
                @elseif($item['route'])
                    <a href="{{ route($item['route']) }}" @click="open = false" @class(['mobile-nav__link', 'is-active' => request()->routeIs($item['route'])]) @if(request()->routeIs($item['route'])) aria-current="page" @endif>
                        <span>{{ $item['label'] }}</span><span class="mobile-nav__arrow" aria-hidden="true">→</span>
                    </a>
                @endif
            @endif
        @endforeach
        <a href="{{ route('request-quote') }}" class="button button--primary mobile-nav__cta" @click="open = false">Request a Quote <span aria-hidden="true">→</span></a>
    </nav>
</header>
