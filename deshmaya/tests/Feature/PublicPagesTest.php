<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_and_all_static_public_pages_render(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Fresh Produce Exporter — Bangladesh')
            ->assertSee('Fresh Bangladeshi vegetables and fruits, prepared for your market.')
            ->assertSee('Desh Maya prepares fresh produce for importers, wholesalers, ethnic groceries and South Asian restaurants, with a focus on the UK and Europe, Malaysia and Saudi Arabia')
            ->assertSeeInOrder(['Harvest', 'Quality check', 'Packaging', 'Cold chain', 'Shipping']);
        $this->get(route('about'))->assertOk()->assertSee('Connecting Bangladesh');
        $certificationsPage = $this->get(route('certifications'));
        $certificationsPage
            ->assertOk()
            ->assertSee('Registrations, Licences & Memberships')
            ->assertSee('Certifying bodies')
            ->assertSeeInOrder([
                'Export Registration, EPB',
                'Jute Trade Licence',
                'Food Grain Trade Licence',
                'BFVAPEA Membership',
                'Horticulture Export Registration',
                'DCCI Membership',
            ])
            ->assertDontSee('Placeholder only')
            ->assertDontSee('To be confirmed')
            ->assertDontSee('Document slot')
            ->assertDontSee('View document')
            ->assertDontSee('credential-card__open', false)
            ->assertSee('issued in the registered name Desh Maya')
            ->assertDontSee('Zayin Trade International')
            ->assertDontSee('Zyan Group');
        foreach ([
            'epb.png',
            'dept-of-jute.png',
            'dgfood.png',
            'bfvapea.png',
            'horticulture-export.png',
            'dcci.png',
        ] as $image) {
            $certificationsPage->assertSee(asset('images/certifications/'.$image), false);
        }
        $certificationsPage
            ->assertDontSee('From our journal')
            ->assertDontSee('certifications-hero__actions', false)
            ->assertDontSee('https://wa.me/8801577775921', false)
            ->assertDontSee('class="whatsapp-float"', false)
            ->assertDontSee('class="blog-section"', false);
        $this->get(route('journal'))
            ->assertOk()
            ->assertSee('page-banner--journal', false)
            ->assertSee('The Desh Maya Journal')
            ->assertSee('Fresh insights. Stronger trade.')
            ->assertSee('Explore the journal')
            ->assertSee('href="#journal-articles"', false)
            ->assertSee('id="journal-articles"', false)
            ->assertSee('Ideas for your next order');
        $this->get(route('how-we-export'))->assertOk()->assertSee('From Bangladesh to your market');
        $this->get(route('export-markets'))->assertOk()->assertSee('Our Market Reach');
        $this->get(route('quality-packaging'))->assertOk()->assertSeeText('Quality & Packaging');
    }

    public function test_export_markets_page_uses_shipment_banner_and_custom_map_image(): void
    {
        $response = $this->get(route('export-markets'));
        $response
            ->assertOk()
            ->assertSee('export-markets.png', false)
            ->assertSee('market-reach.png', false)
            ->assertSee('Produce export routes from Bangladesh to global markets', false)
            ->assertSee('Markets we focus on')
            ->assertSee('Inquiries from other destinations')
            ->assertSeeInOrder([
                'United Kingdom',
                'Europe',
                'Malaysia',
                'Saudi Arabia',
            ])
            ->assertDontSee('Map artwork pending');
        foreach (['my.png', 'sa.png'] as $flag) {
            $response->assertSee(asset('images/market-flags/'.$flag), false);
        }
    }

    public function test_home_displays_active_products_in_a_looping_produce_marquee(): void
    {
        $category = Category::create([
            'name' => 'Fruits',
            'slug' => 'fruits',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Fresh Kiwi',
            'slug' => 'fresh-kiwi',
            'is_active' => true,
        ]);

        $html = $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('data-produce-marquee-toggle', false)
            ->assertSee('Fresh Kiwi')
            ->assertSee(route('products.show', $product->slug), false)
            ->assertSee('picture-placeholder', false)
            ->assertSeeInOrder([
                'class="produce-marquee"',
                'aria-label="Show previous products"',
                'aria-label="Show next products"',
                'class="produce-marquee__viewport"',
                'class="produce-marquee__group"',
            ], false)
            ->getContent();

        $this->assertSame(2, preg_match_all('/class="produce-marquee__group"/', $html));
    }

    public function test_about_page_displays_the_supplied_farmer_image(): void
    {
        $this->get(route('about'))
            ->assertOk()
            ->assertSee('<img src="/images/features/about-farmers.jpg"', false)
            ->assertSee('alt="Farmer selecting fresh produce"', false);
    }

    public function test_about_page_uses_the_supplied_banner_without_text_overlay(): void
    {
        $this->get(route('about'))
            ->assertOk()
            ->assertSee('<section class="about-hero" aria-label="About Desh Maya">', false)
            ->assertSee('<img src="/images/banners/about-us-hero.png"', false)
            ->assertSee('alt="Desh Maya banner featuring local farmers, Bangladeshi produce and international export shipping."', false)
            ->assertDontSee('class="page-banner"', false)
            ->assertDontSee('Our story, our commitment, our vision.')
            ->assertDontSee('Desh Maya Global Agri Exporter');
    }

    public function test_about_page_explains_why_buyers_choose_deshmaya_and_its_quality_commitment(): void
    {
        $this->get(route('about'))
            ->assertOk()
            ->assertSee('Why Choose Us')
            ->assertSee('A thoughtful partner for your sourcing needs')
            ->assertSee('Trusted Sourcing')
            ->assertSee('Buyer-led Specifications')
            ->assertSee('Our Commitment to Quality')
            ->assertSee('Careful preparation, shaped around your order.')
            ->assertSee('Export documentation and shipment details coordinated per order');
    }

    public function test_static_pages_have_single_main_heading_and_seo_metadata(): void
    {
        foreach (['home', 'about', 'products.index', 'certifications', 'journal', 'quality-packaging', 'how-we-export', 'export-markets', 'contact', 'request-quote'] as $routeName) {
            $response = $this->get(route($routeName))->assertOk();
            $html = $response->getContent();

            $this->assertSame(1, preg_match_all('/<h1(?:\s|>)/i', $html));
            $this->assertStringContainsString('rel="canonical"', $html);
            $this->assertStringContainsString('property="og:url"', $html);
            $this->assertStringContainsString('name="description"', $html);
            $this->assertStringContainsString('"@type":"Organization"', $html);
        }
    }

    public function test_public_pages_use_the_site_logo_for_favicon_and_social_sharing_by_default(): void
    {
        $logoUrl = asset('images/logo.png');

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('<link rel="icon" href="'.asset('favicon.ico').'?v=20270102b" sizes="any">', false)
            ->assertSee('apple-touch-icon.png?v=20270102b', false)
            ->assertSee('<meta property="og:image" content="'.$logoUrl.'">', false)
            ->assertSee('<meta name="twitter:image" content="'.$logoUrl.'">', false);
    }

    public function test_admin_set_favicon_reflects_instantly_on_website_and_dashboard(): void
    {
        Setting::create(['group' => 'general', 'key' => 'favicon', 'value' => 'site/custom-favicon.png', 'type' => 'text']);

        $expected = site_favicon_url();
        $this->assertStringContainsString('/storage/site/custom-favicon.png?v=', $expected);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('<link rel="icon" href="'.$expected.'" sizes="any">', false)
            ->assertDontSee('favicon.ico?v=20270102b', false);

        // Dashboard panel favicon same helper theke ashe.
        $panel = \Filament\Facades\Filament::getPanel('admin');
        $this->assertSame($expected, $panel->getFavicon());

        // Notun upload = notun version URL, cache atke na.
        Setting::where('group', 'general')->where('key', 'favicon')
            ->update(['value' => 'site/custom-favicon-v2.png']);
        app(\App\Services\SettingService::class)->flush();
        $this->assertNotSame($expected, site_favicon_url());
    }

    public function test_admin_dark_logo_reflects_instantly_in_footer(): void
    {
        // Default: static footer logo.
        $this->get(route('home'))->assertOk()
            ->assertSee('src="'.asset('images/deshmaya-footer-logo.jpeg').'"', false);

        Setting::create(['group' => 'general', 'key' => 'logo_dark', 'value' => 'site/custom-dark-logo.png', 'type' => 'text']);
        $expected = site_dark_logo_url();
        $this->assertStringContainsString('/storage/site/custom-dark-logo.png?v=', $expected);

        $this->get(route('home'))->assertOk()
            ->assertSee('src="'.$expected.'"', false)
            ->assertDontSee('deshmaya-footer-logo.jpeg', false);

        // Notun upload = notun version URL, cache atke na.
        Setting::where('group', 'general')->where('key', 'logo_dark')
            ->update(['value' => 'site/custom-dark-logo-v2.png']);
        app(\App\Services\SettingService::class)->flush();
        $this->assertNotSame($expected, site_dark_logo_url());
    }

    public function test_public_pages_show_a_prominent_whatsapp_button_for_the_configured_number(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('class="whatsapp-float"', false)
            ->assertSee('href="https://wa.me/8801577775921"', false)
            ->assertSee('aria-label="Chat with Desh Maya on WhatsApp"', false)
            ->assertSee('Chat on WhatsApp')
            ->assertSee('whatsapp-float__icon', false);
    }

    public function test_home_prominently_offers_quote_and_whatsapp_actions(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('class="home-film__actions"', false)
            ->assertSee('Chat on WhatsApp')
            ->assertSee('href="https://wa.me/8801577775921"', false);
    }

    public function test_contact_page_shows_phone_email_and_whatsapp_channels(): void
    {
        $this->get(route('contact'))
            ->assertOk()
            ->assertSee('href="tel:+8801577775921"', false)
            ->assertSee('href="mailto:info@deshmaya.com"', false)
            ->assertSee('href="https://wa.me/8801577775921"', false)
            ->assertDontSee('class="whatsapp-float"', false);
    }

    public function test_about_values_use_trust_strip_cards_and_include_reliable_supply(): void
    {
        $html = $this->get(route('about'))
            ->assertOk()
            ->assertSee('about-values__grid', false)
            ->assertSee('Reliable Supply')
            ->assertSee('Consistent coordination.')
            ->getContent();

        $this->assertSame(5, preg_match_all('/class="trust-item" role="listitem"/', $html));
    }

    public function test_about_page_shows_the_shared_export_routes_map_after_its_values(): void
    {
        $this->get(route('about'))
            ->assertOk()
            ->assertSeeInOrder([
                'Our Values',
                'Where we export',
                'Connecting Bangladesh’s farms to global markets by air, sea and road.',
                'export-world-map-bangladesh.svg',
                'Animated world map centered on Bangladesh, with air, sea and road shipping routes from Bangladesh',
            ], false);
    }

    public function test_products_navigation_has_category_submenu_links(): void
    {
        $html = $this->get(route('home'))
            ->assertOk()
            ->getContent();

        foreach (['fruits', 'vegetables', 'jute-handicrafts'] as $slug) {
            $href = 'href="'.route('products.category', ['slug' => $slug]).'"';
            // Desktop dropdown + mobile submenu + footer explore links.
            $this->assertSame(3, preg_match_all('/'.preg_quote($href, '/').'/', $html));
        }

        $this->assertStringContainsString('Jute &amp; Handicrafts', $html);
    }

public function test_main_navigation_uses_option_a_dropdown_groups(): void
    {
        $html = $this->get(route('home'))->assertOk()->getContent();

        foreach (['Products', 'Quality &amp; Export', 'Company', 'Contact', 'All Products', 'Quality &amp; Packaging', 'How We Export', 'Export Markets', 'Certifications', 'About Us', 'Sustainability', 'Journal'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringContainsString('aria-haspopup="true"', $html);
        $this->assertStringContainsString('mobile-nav__group-heading', $html);
        // Fahad 2 Jan 2027: Home back as first nav item (desktop + mobile).
        // Desktop nav + mobile nav + footer Explore.
        $this->assertSame(3, preg_match_all('/>Home</', $html));
        $this->assertLessThan(strpos($html, '>Products<'), strpos($html, '>Home<'));
    }

    public function test_jute_and_handicrafts_category_route_is_available(): void
    {
        $this->seed(\Database\Seeders\CategorySeeder::class);

        $this->get(route('products.category', ['slug' => 'jute-handicrafts']))
            ->assertOk()
            ->assertSee('Jute &amp; Handicrafts', false);
    }

    public function test_products_page_has_no_top_banner_and_keeps_a_page_heading(): void
    {
        $this->get(route('products.index'))
            ->assertOk()
            ->assertDontSee('page-banner', false)
            ->assertSee('<h1>Fresh from Bangladesh</h1>', false);
    }

    public function test_how_we_export_page_shows_process_steps_and_documentation(): void
    {
        $html = $this->get(route('how-we-export'))
            ->assertOk()
            ->assertSee('Agricultural Export Process from Bangladesh')
            ->assertSee('From Bangladesh to your market')
            ->assertSee('Supplier, origin and harvest availability verified.')
            ->assertSee('Sampling done and lot accepted against agreed criteria.')
            ->assertSee('Documents for each shipment')
            ->assertSee('Phytosanitary certificate')
            ->assertSee('Document requirements differ by product and destination country.')
            ->assertSee('/images/how-we-export/packaging.png')
            ->assertSee('/images/how-we-export/sorting-grading.png')
            ->assertSee('/images/how-we-export/quality-inspection.png')
            ->assertSee('/images/how-we-export/shipment-card.jpg')
            ->assertSee('class="process-card process-card--shipment"', false)
            ->getContent();

        $this->assertSame(7, preg_match_all('/class="process-card(?: process-card--shipment)?"/', $html));
        $this->assertSame(7, preg_match_all('/class="process-card__visual"/', $html));
        $this->assertSame(7, preg_match_all('/Quality checkpoint/', $html));
        $this->assertSame(4, preg_match_all('/class="export-document-card"/', $html));
    }

    public function test_products_page_shows_the_three_requested_categories_and_search_control(): void
    {
        $this->seed(\Database\Seeders\CategorySeeder::class);

        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee('Fresh Fruits')
            ->assertSee('Fresh Vegetables')
            ->assertSee('Jute &amp; Handicrafts', false)
            ->assertSee('<form class="product-search"', false)
            ->assertSee('name="q"', false);
    }

    public function test_product_search_respects_the_selected_category(): void
    {
        $produce = Category::create([
            'name' => 'Fresh Produce',
            'slug' => 'fresh-produce',
            'is_active' => true,
        ]);
        $fruitCategory = Category::create([
            'parent_id' => $produce->id,
            'name' => 'Fruits',
            'slug' => 'fruits',
            'is_active' => true,
        ]);
        $vegetableCategory = Category::create([
            'parent_id' => $produce->id,
            'name' => 'Vegetables',
            'slug' => 'vegetables',
            'is_active' => true,
        ]);
        Product::create([
            'category_id' => $fruitCategory->id,
            'name' => 'Bangladesh Mango',
            'slug' => 'bangladesh-mango',
            'short_description' => 'Sweet seasonal fruit for export.',
            'is_active' => true,
        ]);
        Product::create([
            'category_id' => $vegetableCategory->id,
            'name' => 'Green Chili',
            'slug' => 'green-chili',
            'short_description' => 'Fresh spicy vegetable.',
            'is_active' => true,
        ]);

        $this->get(route('products.index', ['q' => 'seasonal fruit']))
            ->assertOk()
            ->assertSee('Bangladesh Mango')
            ->assertDontSee('Green Chili')
            ->assertSee('value="seasonal fruit"', false);

        $this->get(route('products.category', ['slug' => 'vegetables', 'q' => 'seasonal fruit']))
            ->assertOk()
            ->assertSee('No matching products found')
            ->assertDontSee('Bangladesh Mango')
            ->assertDontSee('Green Chili')
            ->assertSee('value="seasonal fruit"', false);
    }

    public function test_robots_and_sitemap_include_public_routes_and_active_catalog_items(): void
    {
        $category = Category::create([
            'name' => 'Fruits',
            'slug' => 'fruits',
            'parent_id' => Category::create([
                'name' => 'Produce',
                'slug' => 'produce',
                'is_active' => true,
            ])->id,
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Fresh Mango',
            'slug' => 'fresh-mango',
            'is_active' => true,
        ]);
        Product::create([
            'category_id' => $category->id,
            'name' => 'Hidden Mango',
            'slug' => 'hidden-mango',
            'is_active' => false,
        ]);

        $this->get(route('robots'))
            ->assertOk()
            ->assertSee('Disallow: /admin')
            ->assertSee('Disallow: /operations')
            ->assertSee('Disallow: /sync')
            ->assertSee(route('sitemap'));

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('name="facebook-domain-verification" content="86cykd5c7lshwp64vm9bcdmcqyxhvs"', false)
            ->assertSee('name="google-site-verification" content="W7o55bH4dlZMBj-3Bnq6OtzPT-9dp8WsPFwypaBr9cY"', false)
            ->assertSee('googletagmanager.com/gtm.js?id=', false)
            ->assertSee('GTM-KG5JDGSB', false)
            ->assertSee('googletagmanager.com/ns.html?id=GTM-KG5JDGSB', false)
            ->assertDontSee('googletagmanager.com/gtag/js', false)
            ->assertSee('whatsapp_click', false)
            ->assertSee('phone_click', false)
            ->assertSee('email_click', false)
            ->assertSee('quote_click', false)
            ->assertSee('quote_submit', false)
            ->assertSee('contact_submit', false)
            ->assertSee('product_view', false)
            ->assertSee('application/ld+json', false);

        $this->get(route('sitemap'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->assertSee(route('home'), false)
            ->assertSee(route('certifications'), false)
            ->assertSee(route('products.category', $category->slug), false)
            ->assertSee(route('products.show', $product->slug), false)
            ->assertDontSee('hidden-mango');
    }

    public function test_public_product_page_includes_product_structured_data(): void
    {
        $category = Category::create([
            'name' => 'Fruits',
            'slug' => 'fruits',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Fresh Mango',
            'slug' => 'fresh-mango',
            'short_description' => 'Export quality mango.',
            'is_active' => true,
        ]);

        $this->get(route('products.show', $product->slug))
            ->assertOk()
            ->assertSee('"@type":"Product"', false)
            ->assertSee('"name":"Fresh Mango"', false);
    }

    public function test_public_pages_have_security_headers_and_https_hsts(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_uploaded_site_logo_is_used_across_public_pages(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('src="/images/logo.png"', false)
            // V203: logo ekhon ImageObject, url absolute.
            ->assertSee('"logo":{"@type":"ImageObject","url":"'.url('/images/logo.png').'"}', false);
    }

    public function test_custom_not_found_and_server_error_views_render(): void
    {
        $notFound = $this->get('/page-that-does-not-exist')
            ->assertNotFound()
            ->assertSee('Page not found');
        $this->assertSame(1, preg_match_all('/<h1(?:\s|>)/i', $notFound->getContent()));

        $serverError = view('errors.500')->render();
        $this->assertStringContainsString('Something went wrong', $serverError);
        $this->assertSame(1, preg_match_all('/<h1(?:\s|>)/i', $serverError));
    }

    public function test_products_list_and_single_product_details_are_dynamic(): void
    {
        $parentCategory = Category::create([
            'name' => 'Fresh Produce',
            'slug' => 'fresh-produce',
            'is_active' => true,
        ]);
        $category = Category::create([
            'parent_id' => $parentCategory->id,
            'name' => 'Fruits',
            'slug' => 'fruits',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Fresh Mango',
            'slug' => 'fresh-mango',
            'short_description' => 'Premium seasonal mangoes for export.',
            'description' => 'Selected and packed to buyer requirements.',
            'specs' => ['Origin' => 'Bangladesh'],
            'sku' => 'MANGO-001',
            'packaging_options' => [
                ['name' => 'Carton Box', 'dimensions' => '60 x 40 x 15 cm'],
            ],
            'season_months' => [(string) now()->month],
            'supplier_guide_title' => 'Mango Supplier Guide',
            'supplier_guide_url' => 'https://example.com/mango-guide',
            'is_active' => true,
            'is_featured' => true,
        ]);
        $inSeasonProduct = Product::create([
            'category_id' => $category->id,
            'name' => 'Seasonal Mango Variety',
            'slug' => 'seasonal-mango-variety',
            'season_months' => [(string) now()->month],
            'is_active' => true,
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Fresh Mango')
            ->assertSee(route('products.show', $product->slug), false);

        $this->get(route('products.category', $category->slug))
            ->assertOk()
            ->assertSee('Fresh Mango')
            ->assertSee('Premium seasonal mangoes for export.');

        $productResponse = $this->get(route('products.show', $product->slug))
            ->assertOk()
            ->assertSee('Selected and packed to buyer requirements.')
            ->assertSee('Bangladesh')
            ->assertSee('MANGO-001')
            ->assertSee('Packaging Options')
            ->assertSee('Carton Box')
            ->assertSee('60 x 40 x 15 cm')
            ->assertSee('Season Calendar')
            ->assertSee('Get a tailored quote')
            ->assertSee('name="product_id" value="'.$product->id.'"', false)
            ->assertSee('Request a quote')
            ->assertSee('Off season')
            ->assertSee('Current month')
            ->assertSee('Mango Supplier Guide')
            ->assertSee('https://example.com/mango-guide', false)
            ->assertDontSee(route('request-quote', ['product' => $product->slug]), false);

        $productResponse->assertDontSee('Fresh product details')
            ->assertDontSee('Sample availability')
            ->assertDontSee('In season now');
        $this->assertSame(12, preg_match_all('/class="season-month(?:\s|")/', $productResponse->getContent()));
        $this->assertSame(1, preg_match_all('/<h1(?:\s|>)/i', $productResponse->getContent()));
    }

    public function test_products_without_detail_data_render_fresh_labels(): void
    {
        $parentCategory = Category::create([
            'name' => 'Fresh Produce',
            'slug' => 'fresh-produce',
            'is_active' => true,
        ]);
        $category = Category::create([
            'parent_id' => $parentCategory->id,
            'name' => 'Vegetables',
            'slug' => 'vegetables',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Bottle Gourd',
            'slug' => 'bottle-gourd',
            'is_active' => true,
        ]);
        $otherProduct = Product::create([
            'category_id' => $category->id,
            'name' => 'Sample Pumpkin',
            'slug' => 'sample-pumpkin',
            'is_active' => true,
        ]);

        $this->get(route('products.show', $product->slug))
            ->assertOk()
            ->assertDontSee('Product admin')
            ->assertDontSee('Carton Box (Sample)')
            ->assertDontSee('Supplier Guide (Sample)')
            ->assertDontSee('layout preview')
            ->assertSee('Packing is arranged to suit the product, journey and your requirements')
            ->assertSee('Availability is seasonal. Contact us for current availability of Bottle Gourd.')
            ->assertSee($otherProduct->name);
    }

    public function test_product_listing_provides_admin_product_data_to_quick_view(): void
    {
        $parentCategory = Category::create([
            'name' => 'Fresh Produce',
            'slug' => 'fresh-produce',
            'is_active' => true,
        ]);
        $category = Category::create([
            'parent_id' => $parentCategory->id,
            'name' => 'Vegetables',
            'slug' => 'vegetables',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Bottle Gourd',
            'slug' => 'bottle-gourd',
            'short_description' => 'Fresh bottle gourd for export.',
            'description' => 'Selected and packed to buyer requirements.',
            'specs' => ['Packaging' => 'Carton boxes', 'Origin' => 'Bangladesh'],
            'is_active' => true,
        ]);

        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee('product-card--minimal', false)
            ->assertSee('Quick View', false)
            ->assertSee('openQuickView(', false)
            ->assertSee('activeImage = (activeImage + 1) % images.length', false)
            ->assertSee($product->name)
            ->assertSee($product->description)
            ->assertSee('Packaging')
            ->assertSee('Carton boxes')
            ->assertDontSee(route('request-quote', ['product' => $product->slug]), false)
            ->assertDontSee('quoteUrl')
            ->assertSee(route('products.show', $product->slug), false);
    }

    public function test_inactive_products_are_not_publicly_visible(): void
    {
        $category = Category::create([
            'name' => 'Vegetables',
            'slug' => 'vegetables',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Hidden Product',
            'slug' => 'hidden-product',
            'is_active' => false,
        ]);

        $this->get(route('products.index'))->assertOk()->assertDontSee('Hidden Product');
        $this->get(route('products.show', $product->slug))->assertNotFound();
    }

    public function test_malformed_product_filter_falls_back_to_all_products(): void
    {
        $this->get(route('products.index').'?category[]=invalid')->assertOk();
    }
}
