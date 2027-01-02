<?php

namespace Tests\Feature;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * V203 technical SEO audit fix: category duplicate title, breadcrumb /
 * WebSite / FAQ schema, Twitter card, noindex form+error page,
 * canonical query handling, webp sibling image.
 */
class TechnicalSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_page_has_its_own_title_meta_and_h1(): void
    {
        $parent = Category::create(['name' => 'Produce', 'slug' => 'produce', 'is_active' => true]);
        Category::create([
            'parent_id' => $parent->id,
            'name' => 'Fresh Fruits',
            'slug' => 'fruits',
            'is_active' => true,
        ]);

        $this->get(route('products.category', 'fruits'))
            ->assertOk()
            ->assertSee('<title>Fresh Fruits Exporter from Bangladesh | Desh Maya</title>', false)
            ->assertSee('<h1>Fresh Fruits from Bangladesh</h1>', false)
            ->assertSee('Export-grade Fresh Fruits sourced in Bangladesh', false)
            ->assertSee('"@type":"BreadcrumbList"', false);

        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee('<title>Fresh Produce Products for Export from Bangladesh | Desh Maya</title>', false)
            ->assertSee('<h1>Fresh from Bangladesh</h1>', false);
    }

    public function test_head_has_twitter_og_site_name_robots_and_website_schema(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('property="og:site_name" content="Desh Maya"', false)
            ->assertSee('property="og:locale" content="en_GB"', false)
            ->assertSee('name="twitter:title"', false)
            ->assertSee('name="twitter:description"', false)
            ->assertSee('name="robots" content="index, follow, max-image-preview:large, max-snippet:-1"', false)
            ->assertSee('"@type":"WebSite"', false)
            ->assertSee('"@type":"SearchAction"', false)
            ->assertSee('"@id":"'.route('home').'#organization"', false)
            ->assertSee('"@type":"ContactPoint"', false);
    }

    public function test_canonical_strips_search_query_but_keeps_journal_page(): void
    {
        $this->get(route('products.index', ['q' => 'mango']))
            ->assertOk()
            ->assertSee('<link rel="canonical" href="'.route('products.index').'">', false);

        $this->get(route('journal', ['page' => 2]))
            ->assertOk()
            ->assertSee('<link rel="canonical" href="'.route('journal').'?page=2">', false);
    }

    public function test_journal_and_submit_titles_do_not_repeat_the_brand(): void
    {
        $this->get(route('journal'))
            ->assertOk()
            ->assertSee('<title>Fresh Produce Export Journal | Desh Maya</title>', false);

        $this->get(route('blog.submit'))
            ->assertOk()
            ->assertSee('<title>Share Your Story | Desh Maya</title>', false)
            ->assertSee('name="robots" content="noindex, follow"', false);
    }

    public function test_not_found_page_is_noindex_with_internal_links(): void
    {
        $this->get('/no-such-page-v203')
            ->assertNotFound()
            ->assertSee('name="robots" content="noindex, follow"', false)
            ->assertSee('href="'.route('products.index').'"', false)
            ->assertSee('href="'.route('request-quote').'"', false);
    }

    public function test_how_we_export_faq_visible_text_matches_faq_schema(): void
    {
        $html = $this->get(route('how-we-export'))
            ->assertOk()
            ->assertSee('"@type":"FAQPage"', false)
            ->assertSee('How do I get a price for fresh produce from Bangladesh?')
            ->assertSee('Do you ship by air or by sea?')
            ->getContent();

        // Question visible summary teo ache, schema teo ache: 2 bar.
        $this->assertSame(2, substr_count($html, 'How do I get a price for fresh produce from Bangladesh?'));
    }

    public function test_product_schema_has_url_and_origin_without_fake_price(): void
    {
        $category = Category::create(['name' => 'Fruits', 'slug' => 'fruits', 'is_active' => true]);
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
            ->assertSee('"url":"'.route('products.show', $product->slug).'"', false)
            ->assertSee('"countryOfOrigin":"BD"', false)
            ->assertDontSee('"price"', false)
            ->assertSee('"@type":"BreadcrumbList"', false);
    }

    public function test_blog_post_has_article_meta_and_publisher_logo(): void
    {
        $category = BlogCategory::create(['name' => 'Sourcing', 'slug' => 'sourcing', 'is_active' => true]);
        $post = BlogPost::create([
            'blog_category_id' => $category->id,
            'title' => 'Buying mangoes from Bangladesh',
            'slug' => 'buying-mangoes',
            'excerpt' => 'A buyer guide.',
            'body' => '<p>Guide body.</p>',
            'author_name' => 'Desh Maya Export Team',
            'status' => 'published',
            'published_at' => now()->subDay(),
        ]);

        $this->get(route('blog.show', $post->slug))
            ->assertOk()
            ->assertSee('property="article:published_time"', false)
            ->assertSee('property="article:section" content="Sourcing"', false)
            ->assertSee('"articleSection":"Sourcing"', false)
            ->assertSee('"@type":"BreadcrumbList"', false);
    }

    public function test_robots_disallows_health_and_sitemap_has_cache_header(): void
    {
        $this->get(route('robots'))
            ->assertOk()
            ->assertSee('Disallow: /up')
            ->assertHeader('Cache-Control', 'max-age=3600, public');

        $this->get(route('sitemap'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=3600, public');
    }

    public function test_heavy_banner_serves_webp_sibling_with_dimensions(): void
    {
        $this->get(route('about'))
            ->assertOk()
            ->assertSee('<source type="image/webp" srcset="/images/banners/about-us-hero.webp">', false)
            ->assertSee('width="2117" height="743"', false);

        $this->get(route('export-markets'))
            ->assertOk()
            ->assertSee('images/market-reach.webp', false)
            ->assertSee('width="1365" height="768"', false);
    }
}
