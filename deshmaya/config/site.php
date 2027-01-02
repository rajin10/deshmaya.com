<?php

// Public navigation. `enabled => false` items are hidden until the open decisions (D-10, D-11) are settled.
return [
    // Fahad 2 Jan 2027: hero buttons hidden for now, flip to true to restore.
    'show_hero_actions' => false,
    // Analytics (2 Jan 2027, rajin.mine account, pore Desh Maya Gmail e transfer hobe).
    // GA4 direct gtag diye load hoy; GTM container e alada GA4 tag bosale duplicate hobe, bosaba na.
    'analytics' => [
        // Public IDs only (visible in page source). `?:` so an empty value in
        // .env (CI copies .env.example, which lists these keys blank) falls
        // back to the real public ID instead of dropping the tags/meta.
        'gtm_container_id' => env('GTM_CONTAINER_ID') ?: 'GTM-KG5JDGSB',
        'ga4_measurement_id' => env('GA4_MEASUREMENT_ID') ?: 'G-24J7MS7M1K',
        'ga4_property_id' => env('GA4_PROPERTY_ID') ?: '572190324',
        'google_site_verification' => env('GOOGLE_SITE_VERIFICATION') ?: 'W7o55bH4dlZMBj-3Bnq6OtzPT-9dp8WsPFwypaBr9cY',
        // Server-side tracking (V201): default OFF. Enable only after
        // secrets are set in the real .env (never commit secret values)
        // and the privacy policy covers GA4/Meta server events.
        'server_tracking_enabled' => env('SERVER_TRACKING_ENABLED', false),
        'ga4_api_secret' => env('GA4_API_SECRET'),
        'meta_pixel_id' => env('META_PIXEL_ID'),
        'meta_capi_access_token' => env('META_CAPI_ACCESS_TOKEN'),
        // Optional future sGTM first-party subdomain, e.g. metrics.deshmaya.com
        'sgtm_server_url' => env('SGTM_SERVER_URL'),
    ],
    // Option A (Fahad approved 2 Jan 2027): Home + 3 dropdown groups + Contact.
    // Group items have no route; children carry their own route/params.
    'menu' => [
        ['label' => 'Home', 'route' => 'home', 'enabled' => true],
        [
            'label' => 'Products', 'route' => null, 'enabled' => true,
            'children' => [
                ['label' => 'Fresh Fruits', 'route' => 'products.category', 'params' => ['slug' => 'fruits']],
                ['label' => 'Fresh Vegetables', 'route' => 'products.category', 'params' => ['slug' => 'vegetables']],
                ['label' => 'Jute & Handicrafts', 'route' => 'products.category', 'params' => ['slug' => 'jute-handicrafts']],
                ['label' => 'All Products', 'route' => 'products.index'],
            ],
        ],
        [
            'label' => 'Quality & Export', 'route' => null, 'enabled' => true,
            'children' => [
                ['label' => 'Quality & Packaging', 'route' => 'quality-packaging'],
                ['label' => 'How We Export', 'route' => 'how-we-export'],
                ['label' => 'Export Markets', 'route' => 'export-markets'],
                ['label' => 'Certifications', 'route' => 'certifications'],
            ],
        ],
        [
            'label' => 'Company', 'route' => null, 'enabled' => true,
            'children' => [
                ['label' => 'About Us', 'route' => 'about'],
                ['label' => 'Sustainability', 'route' => 'sustainability'],
                ['label' => 'Journal', 'route' => 'journal'],
            ],
        ],
        ['label' => 'Contact', 'route' => 'contact', 'enabled' => true],
    ],
];
