@php
    $siteName = setting('general.site_name', 'Desh Maya');
    $sameAs = collect(['facebook', 'instagram', 'linkedin', 'youtube', 'x', 'tiktok'])
        ->map(fn (string $network) => setting("social.$network"))
        ->filter()
        ->values();
    $logo = setting_url('general.logo', asset('images/logo.png'));
    $email = setting('contact.email_primary') ?: null;
    $phone = setting('contact.phone_primary') ?: null;
    $organization = array_filter([
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        '@id' => route('home').'#organization',
        'name' => $siteName,
        'url' => route('home'),
        'description' => setting('seo.default_description', ''),
        'logo' => $logo ? [
            '@type' => 'ImageObject',
            'url' => url($logo),
        ] : null,
        'email' => $email,
        'telephone' => $phone,
        'contactPoint' => ($email || $phone) ? array_filter([
            '@type' => 'ContactPoint',
            'contactType' => 'sales',
            'email' => $email,
            'telephone' => $phone,
            'availableLanguage' => 'en',
        ]) : null,
        'address' => [
            '@type' => 'PostalAddress',
            'streetAddress' => setting('contact.address', 'Dhaka, Bangladesh'),
            'addressCountry' => 'BD',
        ],
        'sameAs' => $sameAs->all() ?: null,
    ], fn ($value) => $value !== null && $value !== '');

    $website = [
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        '@id' => route('home').'#website',
        'name' => $siteName,
        'url' => route('home'),
        'inLanguage' => 'en',
        'publisher' => ['@id' => route('home').'#organization'],
        'potentialAction' => [
            '@type' => 'SearchAction',
            'target' => [
                '@type' => 'EntryPoint',
                'urlTemplate' => route('products.index').'?q={search_term_string}',
            ],
            'query-input' => 'required name=search_term_string',
        ],
    ];

    // BreadcrumbList: visible breadcrumb er sathe miliye route onujayi.
    $crumbs = [['name' => 'Home', 'url' => route('home')]];
    $routeName = request()->route()?->getName();
    $staticCrumbs = [
        'about' => 'About Us',
        'certifications' => 'Licences & Certifications',
        'quality-packaging' => 'Quality & Packaging',
        'sustainability' => 'Sustainability',
        'how-we-export' => 'How We Export',
        'export-markets' => 'Export Markets',
        'contact' => 'Contact Us',
        'request-quote' => 'Request a Quote',
        'privacy' => 'Privacy Policy',
        'terms' => 'Terms of Trade',
    ];
    if (isset($staticCrumbs[$routeName])) {
        $crumbs[] = ['name' => $staticCrumbs[$routeName], 'url' => request()->url()];
    } elseif ($routeName === 'products.index') {
        $crumbs[] = ['name' => 'Products', 'url' => route('products.index')];
    } elseif ($routeName === 'products.category') {
        $crumbs[] = ['name' => 'Products', 'url' => route('products.index')];
        $crumbs[] = [
            'name' => $selectedCategoryModel->name ?? 'Category',
            'url' => request()->url(),
        ];
    } elseif ($routeName === 'products.show' && isset($product)) {
        $crumbs[] = ['name' => 'Products', 'url' => route('products.index')];
        if ($product->category) {
            $crumbs[] = [
                'name' => $product->category->name,
                'url' => route('products.category', $product->category->slug),
            ];
        }
        $crumbs[] = ['name' => $product->name, 'url' => request()->url()];
    } elseif ($routeName === 'journal') {
        $crumbs[] = ['name' => 'Journal', 'url' => route('journal')];
    } elseif ($routeName === 'blog.submit') {
        $crumbs[] = ['name' => 'Journal', 'url' => route('journal')];
        $crumbs[] = ['name' => 'Share Your Story', 'url' => request()->url()];
    } elseif ($routeName === 'blog.show' && isset($blogPost)) {
        $crumbs[] = ['name' => 'Journal', 'url' => route('journal')];
        $crumbs[] = [
            'name' => $blogPost->category->name,
            'url' => route('journal', ['category' => $blogPost->category->slug]),
        ];
        $crumbs[] = ['name' => $blogPost->title, 'url' => request()->url()];
    }
    $breadcrumb = count($crumbs) > 1 ? [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => collect($crumbs)
            ->map(fn (array $crumb, int $index): array => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $crumb['name'],
                'item' => $crumb['url'],
            ])
            ->all(),
    ] : null;
@endphp
<script type="application/ld+json">@json($organization, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)</script>
<script type="application/ld+json">@json($website, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)</script>
@if($breadcrumb)
<script type="application/ld+json">@json($breadcrumb, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)</script>
@endif
