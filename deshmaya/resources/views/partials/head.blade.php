<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="facebook-domain-verification" content="86cykd5c7lshwp64vm9bcdmcqyxhvs">
<link rel="preconnect" href="https://www.googletagmanager.com">
@include('partials.analytics-head')
@php
    $siteName = setting('general.site_name', 'Desh Maya');
    $siteLogo = setting_url('general.logo', asset('images/logo.png'));
    $shareImage = isset($blogPost)
        ? $blogPost->getAvailableMediaUrl()
        : (isset($product) ? $product->getAvailableMediaUrl() : null);
    $shareImage = $shareImage ?: setting_url('seo.og_image', $siteLogo);
    $shareImageAlt = isset($blogPost)
        ? $blogPost->title
        : (isset($product) ? $product->name.' from Bangladesh' : $siteName.' logo');
    $customFavicon = setting_url('general.favicon');
    $faviconUrl = site_favicon_url();
    // V203 technical SEO: title/description ek jaygay compute, jeno
    // <title>, OG ar Twitter kokhono alada na hoy.
    $sectionTitle = trim($__env->yieldContent('title'));
    $pageTitle = $sectionTitle !== ''
        ? $sectionTitle.' | '.$siteName
        : setting('seo.default_title', config('app.name'));
    $pageDescription = trim($__env->yieldContent('description'))
        ?: setting('seo.default_description', '');
    // Canonical: query string (search/filter/tracking) bad, kintu
    // journal pagination page 2+ nijer canonical pabe.
    $canonicalUrl = request()->url();
    $canonicalParams = [];
    // Journal category filter is a real, indexable view of the list,
    // so its canonical keeps the (slug-shaped) category param.
    $categoryParam = request()->query('category');
    if (request()->routeIs('journal') && is_string($categoryParam)
        && preg_match('/^[a-z0-9][a-z0-9-]*$/', $categoryParam) === 1) {
        $canonicalParams['category'] = $categoryParam;
    }
    $pageParam = request()->query('page');
    if (is_numeric($pageParam) && (int) $pageParam > 1) {
        $canonicalParams['page'] = (int) $pageParam;
    }
    if ($canonicalParams !== []) {
        $canonicalUrl .= '?'.http_build_query($canonicalParams);
    }
    // OG image dimensions/type when the share image is a local file.
    $shareImageMeta = null;
    $shareImagePath = parse_url((string) $shareImage, PHP_URL_PATH);
    if (is_string($shareImagePath) && $shareImagePath !== '') {
        $localShareImage = public_path(ltrim(urldecode($shareImagePath), '/'));
        if (is_file($localShareImage)) {
            $size = @getimagesize($localShareImage);
            if ($size !== false) {
                $shareImageMeta = ['width' => $size[0], 'height' => $size[1], 'type' => $size['mime']];
            }
        }
    }
    // Single-language (English) site: hreflang nai, karon onno
    // language version nei. Bangla version hole tokhon add hobe.
@endphp
<title>{{ $pageTitle }}</title>
<meta name="description" content="{{ $pageDescription }}">
<meta name="robots" content="@yield('robots', 'index, follow, max-image-preview:large, max-snippet:-1')">
<link rel="canonical" href="{{ $canonicalUrl }}">
{{-- Admin dashboard favicon instant: custom upload thakle setai primary, version auto hash. --}}
@if($customFavicon)
<link rel="icon" href="{{ $faviconUrl }}" sizes="any">
<link rel="shortcut icon" href="{{ $faviconUrl }}">
<link rel="apple-touch-icon" href="{{ $faviconUrl }}">
@else
<link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}?v=20270102b">
<link rel="icon" href="{{ asset('favicon.ico') }}?v=20270102b" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="{{ asset('images/favicon-32.png') }}?v=20270102b">
<link rel="icon" type="image/png" sizes="16x16" href="{{ asset('images/favicon-16.png') }}?v=20270102b">
<link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/apple-touch-icon.png') }}?v=20270102b">
@endif
<link rel="manifest" href="{{ asset('site.webmanifest') }}?v=20270102b">
<meta name="theme-color" content="#000000">
<meta property="og:type" content="@yield('og_type', 'website')">
<meta property="og:site_name" content="{{ $siteName }}">
<meta property="og:locale" content="en_GB">
<meta property="og:url" content="{{ $canonicalUrl }}">
<meta property="og:title" content="{{ $pageTitle }}">
<meta property="og:description" content="{{ $pageDescription }}">
<meta property="og:image" content="{{ url($shareImage) }}">
<meta property="og:image:alt" content="{{ $shareImageAlt }}">
@if($shareImageMeta)
<meta property="og:image:width" content="{{ $shareImageMeta['width'] }}">
<meta property="og:image:height" content="{{ $shareImageMeta['height'] }}">
<meta property="og:image:type" content="{{ $shareImageMeta['type'] }}">
@endif
@if(isset($blogPost))
<meta property="article:published_time" content="{{ $blogPost->published_at->toAtomString() }}">
<meta property="article:modified_time" content="{{ $blogPost->updated_at->toAtomString() }}">
<meta property="article:section" content="{{ $blogPost->category->name }}">
@endif
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $pageTitle }}">
<meta name="twitter:description" content="{{ $pageDescription }}">
<meta name="twitter:image" content="{{ url($shareImage) }}">
<meta name="twitter:image:alt" content="{{ $shareImageAlt }}">
<script>
    @if(setting('loader.mode', 'session') === 'session')
    try { if (sessionStorage.getItem('loaderSeen') === '1') document.documentElement.classList.add('no-loader'); } catch (e) {}
    @endif
</script>
@include('partials.brand-style')
@vite(['resources/css/app.css', 'resources/js/app.js'])
@stack('head')
