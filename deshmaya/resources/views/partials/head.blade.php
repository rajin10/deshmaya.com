<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
@php
    $siteLogo = setting_url('general.logo', asset('images/logo.png'));
    $shareImage = isset($blogPost)
        ? $blogPost->getAvailableMediaUrl()
        : (isset($product) ? $product->getAvailableMediaUrl() : null);
    $shareImage = $shareImage ?: setting_url('seo.og_image', $siteLogo);
    $favicon = setting_url('general.favicon', $siteLogo);
@endphp
<title>@hasSection('title')@yield('title') | {{ setting('general.site_name', 'Deshmaya') }}@else{{ setting('seo.default_title', config('app.name')) }}@endif</title>
<meta name="description" content="@yield('description', setting('seo.default_description', ''))">
<link rel="canonical" href="{{ request()->url() }}">
<link rel="icon" href="{{ url($favicon) }}">
<link rel="apple-touch-icon" href="{{ url($favicon) }}">
<meta property="og:type" content="@yield('og_type', 'website')">
<meta property="og:url" content="{{ request()->url() }}">
<meta property="og:title" content="@hasSection('title')@yield('title') | {{ setting('general.site_name', 'Deshmaya') }}@else{{ setting('seo.default_title', config('app.name')) }}@endif">
<meta property="og:description" content="@yield('description', setting('seo.default_description', ''))">
<meta property="og:image" content="{{ url($shareImage) }}">
<meta property="og:image:alt" content="{{ setting('general.site_name', 'Deshmaya') }} logo">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:image" content="{{ url($shareImage) }}">
<script>
    @if(setting('loader.mode', 'session') === 'session')
    try { if (sessionStorage.getItem('loaderSeen') === '1') document.documentElement.classList.add('no-loader'); } catch (e) {}
    @endif
</script>
@include('partials.brand-style')
@vite(['resources/css/app.css', 'resources/js/app.js'])
@stack('head')
