@php
    $gtmId = config('site.analytics.gtm_container_id');
    $gscToken = config('site.analytics.google_site_verification');
@endphp
@if($gscToken)
<meta name="google-site-verification" content="{{ $gscToken }}">
@endif
@if($gtmId)
<!-- Google Tag Manager -->
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer','{{ $gtmId }}');</script>
<!-- End Google Tag Manager -->
@endif
{{-- GA4 ekhon GTM diye cholbe: GTM container GTM-KG5JDGSB te GA4 Configuration tag (Measurement ID G-24J7MS7M1K) publish korte hobe.
     Direct gtag sorano hoyeche jeno duplicate page_view na hoy. GTM tag publish na hole GA4 data asbe na. --}}
