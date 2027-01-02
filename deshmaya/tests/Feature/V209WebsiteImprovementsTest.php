<?php

namespace Tests\Feature;

use App\Models\BlogCategory;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\StaffUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * V209 website improvements: staff credential safety, missing/heavy
 * images, caching headers, redirects, canonical, contrast, loader,
 * market wording, meta length, form error association.
 */
class V209WebsiteImprovementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_config_has_no_hardcoded_temporary_password_hashes(): void
    {
        $config = file_get_contents(config_path('staff.php'));

        $this->assertStringNotContainsString('temporary_', $config);
        $this->assertDoesNotMatchRegularExpression('/\$2y\$\d+\$/', $config);
        $this->assertNull(config('staff.temporary_operation_manager_password_hash'));
    }

    public function test_staff_seeder_never_overwrites_existing_password_or_active_state(): void
    {
        config()->set('staff.passwords.operation_manager', 'Initial!Pass2026');
        $this->seed(StaffUsersSeeder::class);

        $user = User::query()->where('email', 'fahad@deshmaya.com')->firstOrFail();
        $this->assertTrue(Hash::check('Initial!Pass2026', $user->password));

        // Person changes password and is later deactivated.
        $user->forceFill(['password' => 'Changed!Pass2027', 'is_active' => false])->save();
        $hashAfterChange = $user->fresh()->password;

        config()->set('staff.passwords.operation_manager', 'Reset!Pass2027');
        $this->seed(StaffUsersSeeder::class);

        $user->refresh();
        $this->assertSame($hashAfterChange, $user->password);
        $this->assertTrue(Hash::check('Changed!Pass2027', $user->password));
        $this->assertFalse((bool) $user->is_active);
    }

    public function test_deploy_script_does_not_seed_staff_users(): void
    {
        $deploy = file_get_contents(base_path('scripts/deploy.sh'));

        $this->assertStringNotContainsString('db:seed --class=StaffUsersSeeder', $deploy);
        $this->assertStringContainsString('migrate --force', $deploy);
    }

    public function test_previously_missing_images_now_point_to_existing_files(): void
    {
        foreach (['quality-packaging', 'sustainability', 'privacy', 'terms', 'request-quote'] as $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            foreach (['images/banners/quality-packaging.jpg', 'images/banners/request-quote.jpg',
                'images/features/quote-produce.jpg', 'images/quality/'] as $missing) {
                $this->assertStringNotContainsString($missing, $html, $route);
            }
        }

        foreach (['how-we-export/packaging.jpg', 'how-we-export/sorting-grading.jpg',
            'how-we-export/quality-inspection.jpg', 'how-we-export/sourcing.jpg',
            'features/home-shipment.jpg', 'homepage-banner.jpg'] as $image) {
            $this->assertFileExists(public_path('images/'.$image));
        }
    }

    public function test_heavy_images_have_webp_siblings_and_video_is_small(): void
    {
        $heavy = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(public_path('images'))
        );
        foreach ($iterator as $file) {
            if ($file->isFile()
                && preg_match('/\.(png|jpe?g)$/i', $file->getFilename()) === 1
                && $file->getSize() > 500 * 1024) {
                $heavy[] = $file->getPathname();
            }
        }

        $this->assertNotEmpty($heavy);
        foreach ($heavy as $path) {
            $webp = preg_replace('/\.(png|jpe?g)$/i', '.webp', $path);
            $this->assertFileExists($webp, $path);
            $this->assertLessThan(filesize($path), filesize($webp), $webp);
        }

        $video = public_path('videos/homepage.mp4');
        $this->assertLessThanOrEqual(2_500_000, filesize($video));
        $this->assertFileExists(public_path('videos/homepage-poster.webp'));
    }

    public function test_htaccess_has_cache_and_compression_rules(): void
    {
        $htaccess = file_get_contents(public_path('.htaccess'));

        $this->assertStringContainsString('mod_deflate', $htaccess);
        $this->assertStringContainsString('immutable', $htaccess);
        $this->assertStringContainsString('max-age=2592000', $htaccess);
        $this->assertStringContainsString('ExpiresByType text/html', $htaccess);
        $this->assertStringContainsString('RewriteRule ^ index.php [L]', $htaccess);
    }

    public function test_product_detail_main_image_has_src_fallback_and_dimensions(): void
    {
        $category = Category::create(['name' => 'Vegetables', 'slug' => 'vegetables', 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Okra', 'slug' => 'okra', 'is_active' => true,
        ]);

        $this->get(route('products.show', $product->slug))
            ->assertOk()
            ->assertSee('product-detail__main-image', false);

        $blade = file_get_contents(resource_path('views/pages/products/show.blade.php'));
        $this->assertStringContainsString('src="{{ $productImages->first()[\'url\'] }}" :src="activeImage"', $blade);
        $this->assertStringContainsString('width="1200" height="900"', $blade);

        $card = file_get_contents(resource_path('views/components/product-card.blade.php'));
        $this->assertStringContainsString('width="800" height="600"', $card);
    }

    public function test_short_about_and_contact_urls_redirect_permanently(): void
    {
        $this->get('/about')->assertRedirect('/about-us')->assertStatus(301);
        $this->get('/contact')->assertRedirect('/contact-us')->assertStatus(301);
    }

    public function test_certification_submit_post_is_not_shadowed_by_redirect(): void
    {
        $this->get('/certification/submit')->assertRedirect('/journal/submit')->assertStatus(301);

        // POST reaches the controller (validation redirect back), it is
        // not swallowed by a 301 to /journal/submit.
        $response = $this->from('/journal/submit')->post('/certification/submit', []);
        $response->assertStatus(302);
        $response->assertSessionHasErrors();
    }

    public function test_journal_canonical_preserves_category_and_page(): void
    {
        BlogCategory::create(['name' => 'Sourcing', 'slug' => 'sourcing', 'is_active' => true]);

        $this->get(route('journal', ['category' => 'sourcing']))
            ->assertOk()
            ->assertSee('<link rel="canonical" href="'.route('journal').'?category=sourcing">', false);

        $this->get(route('journal', ['category' => 'sourcing', 'page' => 2]))
            ->assertOk()
            ->assertSee('<link rel="canonical" href="'.route('journal').'?category=sourcing&amp;page=2">', false);
    }

    public function test_whatsapp_and_focus_contrast_meet_aa(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('linear-gradient(135deg, #0e7a3d, #0a5c2e)', $css);
        $this->assertStringContainsString(':focus-visible { outline: 3px solid var(--brand-primary);', $css);

        // White text on both gradient stops must be >= 4.5:1.
        foreach (['#0e7a3d', '#0a5c2e'] as $hex) {
            $this->assertGreaterThanOrEqual(4.5, $this->contrastWithWhite($hex), $hex);
        }
        // Focus outline colour vs white >= 3:1.
        $this->assertGreaterThanOrEqual(3.0, $this->contrastWithWhite('#145a32'));
    }

    public function test_loader_has_noscript_fallback_and_video_respects_reduced_motion(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('<noscript><style>#site-loader{display:none!important}</style></noscript>', false);

        $js = file_get_contents(resource_path('js/app.js'));
        $this->assertStringContainsString("video[autoplay]", $js);
        $this->assertStringContainsString('video.pause()', $js);
    }

    public function test_market_wording_is_focus_based_and_meta_descriptions_fit(): void
    {
        foreach (['home', 'about', 'export-markets', 'sustainability'] as $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/<meta name="description" content="([^"]+)">/', $html);
            preg_match('/<meta name="description" content="([^"]+)">/', $html, $m);
            $this->assertLessThanOrEqual(160, mb_strlen(html_entity_decode($m[1])), $route);
        }

        $this->get(route('export-markets'))
            ->assertSee('Markets we focus on')
            ->assertDontSee('Markets we serve')
            ->assertSee('Inquiries from other destinations');

        $this->get(route('home'))->assertDontSee('Desh Maya supplies importers');
        $this->get(route('home'))->assertDontSee('Desh Maya exports fresh');
    }

    public function test_og_image_has_dimensions_and_type(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('property="og:image:width"', false)
            ->assertSee('property="og:image:height"', false)
            ->assertSee('property="og:image:type" content="image/png"', false);
    }

    public function test_form_errors_are_associated_and_submit_has_loading_state(): void
    {
        $page = $this->followingRedirects()
            ->from(route('contact'))
            ->post(route('contact.submit'), [])
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('aria-describedby="contact-name-error"', $page);
        $this->assertStringContainsString('id="contact-name-error"', $page);
        $this->assertStringContainsString('aria-describedby="contact-email-error"', $page);

        $js = file_get_contents(resource_path('js/app.js'));
        $this->assertStringContainsString('is-submitting', $js);
        $this->assertStringContainsString('button.disabled = true', $js);
    }

    private function contrastWithWhite(string $hex): float
    {
        $channels = array_map(
            fn (int $i) => hexdec(substr($hex, $i, 2)) / 255,
            [1, 3, 5]
        );
        $linear = array_map(
            fn (float $c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4,
            $channels
        );
        $luminance = 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];

        return 1.05 / ($luminance + 0.05);
    }
}
