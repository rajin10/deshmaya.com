<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\BlogCategories\Pages\CreateBlogCategory;
use App\Filament\Admin\Resources\BlogCategories\Pages\ListBlogCategories;
use App\Filament\Admin\Resources\BlogPosts\Pages\CreateBlogPost;
use App\Filament\Admin\Resources\BlogPosts\Pages\ListBlogPosts;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\User;
use Database\Seeders\BlogContentSeeder;
use Database\Seeders\BlogPostMetricsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BlogTest extends TestCase
{
    use RefreshDatabase;

    public function test_blog_index_filters_published_articles_by_active_category(): void
    {
        $quality = BlogCategory::query()->create(['name' => 'Quality']);
        $trade = BlogCategory::query()->create(['name' => 'Trade']);
        $inactive = BlogCategory::query()->create(['name' => 'Hidden', 'is_active' => false]);

        $featured = $this->createPost($quality, 'Quality feature', ['is_featured' => true]);
        $this->createPost($quality, 'Quality article');
        $this->createPost($trade, 'Trade article');
        $this->createPost($inactive, 'Hidden category article');
        $this->createPost($trade, 'Draft article', ['status' => 'draft']);
        $this->createPost($trade, 'Scheduled article', ['published_at' => now()->addDay()]);

        $this->get(route('certification'))
            ->assertOk()
            ->assertSee('Quality feature')
            ->assertSee('Quality article')
            ->assertSee('Trade article')
            ->assertSee('Browse by topic')
            ->assertSee('class="blog-topic-panel__summary"', false)
            ->assertSee('class="blog-filter__count">2</span>', false)
            ->assertSee('Show all 3 articles', false)
            ->assertSee('Filter by Quality, 2 articles', false)
            ->assertSee('0 views')
            ->assertSee('data-blog-like-form', false)
            ->assertSee('data-blog-share-dialog', false)
            ->assertSee($featured->getJournalImageUrl(), false)
            ->assertSee('/images/how-we-export/quality-inspection.png', false)
            ->assertDontSee('Hidden category article')
            ->assertDontSee('Draft article')
            ->assertDontSee('Scheduled article');

        $this->get(route('certification', ['category' => $quality->slug]))
            ->assertOk()
            ->assertSee('Quality feature')
            ->assertSee('Quality article')
            ->assertDontSee('Trade article');

        $this->get(route('certification', ['category' => $inactive->slug]))
            ->assertNotFound();
    }

    public function test_published_article_has_a_sanitized_reading_page_and_related_posts(): void
    {
        $category = BlogCategory::query()->create(['name' => 'Export Guide']);
        $post = $this->createPost($category, 'First export guide', [
            'body' => '<p>Useful <strong>export guidance</strong>.</p><script>window.alert("unsafe")</script>',
        ]);
        $related = $this->createPost($category, 'Another export guide');
        $draft = $this->createPost($category, 'Private draft', ['status' => 'draft']);

        $html = $this->get(route('blog.show', $post->slug))
            ->assertOk()
            ->assertSee('First export guide')
            ->assertSee('Useful')
            ->assertSee('export guidance')
            ->assertSee('Another export guide')
            ->assertSee('1 view')
            ->assertSee('data-blog-like-form', false)
            ->assertSee('data-blog-share-dialog', false)
            ->assertSee('WhatsApp')
            ->assertSee('Copy link')
            ->assertSee('<meta property="og:type" content="article">', false)
            ->assertSee('"@type":"BlogPosting"', false)
            ->assertSee($post->getJournalImageUrl(), false)
            ->assertDontSee('window.alert')
            ->assertDontSee($draft->title)
            ->getContent();

        $this->assertSame(1, preg_match_all('/<h1(?:\s|>)/i', $html));

        $this->assertDatabaseHas('blog_posts', [
            'id' => $post->id,
            'views_count' => 1,
        ]);

        $this->get(route('blog.show', $draft->slug))->assertNotFound();
        $this->get(route('blog.show', 'missing-article'))->assertNotFound();

        $this->get(route('sitemap'))
            ->assertOk()
            ->assertSee(route('blog.show', $post->slug), false)
            ->assertSee(route('blog.show', $related->slug), false)
            ->assertDontSee($draft->slug);
    }

    public function test_article_views_are_counted_once_per_session_and_likes_can_be_toggled(): void
    {
        $category = BlogCategory::query()->create(['name' => 'Export Guide']);
        $post = $this->createPost($category, 'Real engagement guide');

        $this->get(route('blog.show', $post->slug))->assertOk();
        $sessionCookie = config('session.cookie');
        $visitorSessionId = $this->app['session']->getId();
        $this->withCookie($sessionCookie, $visitorSessionId);
        $this->get(route('blog.show', $post->slug))->assertOk();
        $this->assertDatabaseHas('blog_posts', ['id' => $post->id, 'views_count' => 1]);

        $this->withCredentials()->postJson(route('blog.like', $post->slug))
            ->assertOk()
            ->assertJson(['liked' => true, 'likes_count' => 1]);

        $this->get(route('certification'))
            ->assertOk()
            ->assertSee(route('blog.like', $post->slug), false)
            ->assertSee('class="blog-engagement__controls"', false)
            ->assertSee('aria-pressed="true"', false);

        $this->withCredentials()->postJson(route('blog.like', $post->slug))
            ->assertOk()
            ->assertJson(['liked' => false, 'likes_count' => 0]);

        $this->assertDatabaseHas('blog_posts', ['id' => $post->id, 'likes_count' => 0]);
    }

    public function test_successful_share_actions_increment_the_real_share_total(): void
    {
        $category = BlogCategory::query()->create(['name' => 'Export Guide']);
        $post = $this->createPost($category, 'Shareable export guide');

        $this->postJson(route('blog.share', $post->slug))
            ->assertOk()
            ->assertJson(['shares_count' => 1]);

        $this->postJson(route('blog.share', $post->slug))
            ->assertOk()
            ->assertJson(['shares_count' => 2]);

        $this->assertDatabaseHas('blog_posts', ['id' => $post->id, 'shares_count' => 2]);
    }

    public function test_admin_can_create_blog_categories_and_publish_articles(): void
    {
        Storage::fake('public');

        $admin = User::query()->create([
            'name' => 'Blog Admin',
            'email' => 'blog-admin@example.com',
            'password' => 'test-password',
        ]);
        $admin->forceFill(['is_admin' => true])->save();
        Filament::setCurrentPanel('admin');

        Livewire::actingAs($admin)
            ->test(CreateBlogCategory::class)
            ->fillForm([
                'name' => 'Buyer Resources',
                'slug' => '',
                'description' => 'Guides for international buyers.',
                'sort_order' => 1,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoErrors();

        $category = BlogCategory::query()->where('slug', 'buyer-resources')->firstOrFail();

        Livewire::actingAs($admin)
            ->test(CreateBlogPost::class)
            ->fillForm([
                'title' => 'Planning a produce order',
                'slug' => '',
                'blog_category_id' => $category->id,
                'author_name' => 'Deshmaya Team',
                'excerpt' => 'A practical order planning guide.',
                'body' => '<p>Confirm the order requirements before sourcing.</p>',
                'status' => 'published',
                'published_at' => now()->toDateTimeString(),
                'is_featured' => true,
                'journal_image_key' => 'sourcing',
                'views_count' => 2534,
                'likes_count' => 18,
                'shares_count' => 150,
            ])
            ->call('create')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('blog_posts', [
            'slug' => 'planning-a-produce-order',
            'blog_category_id' => $category->id,
            'status' => 'published',
            'is_featured' => true,
            'views_count' => 2534,
            'likes_count' => 18,
            'shares_count' => 150,
        ]);
        $this->get(route('blog.show', 'planning-a-produce-order'))->assertOk();

        Livewire::actingAs($admin)
            ->test(ListBlogPosts::class)
            ->assertSee('Planning a produce order');

        Livewire::actingAs($admin)
            ->test(ListBlogCategories::class)
            ->assertSee('Buyer Resources');
    }

    public function test_starter_blog_content_seeder_is_repeatable(): void
    {
        Storage::fake('public');

        $this->seed(BlogContentSeeder::class);
        $this->seed(BlogContentSeeder::class);

        $this->assertSame(5, BlogCategory::query()->count());
        $this->assertSame(10, BlogPost::query()->count());
        $this->assertSame(10, BlogPost::query()->published()->count());
        $this->assertDatabaseHas('blog_posts', ['slug' => 'cold-chain-planning-for-fresh-produce-exports']);
        $this->assertDatabaseHas('blog_posts', ['slug' => 'air-or-sea-freight-for-fresh-produce']);
        $this->assertDatabaseHas('blog_posts', ['slug' => 'write-a-clear-produce-product-specification']);
        $this->assertSame(1, BlogPost::query()->where('is_featured', true)->count());
    }

    public function test_seeded_articles_use_export_process_images_and_clear_legacy_covers(): void
    {
        Storage::fake('public');
        $this->seed(BlogContentSeeder::class);

        $legacyCoverPost = BlogPost::query()
            ->where('slug', 'guide-to-exporting-agricultural-products')
            ->firstOrFail();
        $legacyCoverPost->addMedia(UploadedFile::fake()->image('legacy-cover.jpg', 100, 100))
            ->toMediaCollection('featured', 'public');

        $this->seed(BlogContentSeeder::class);

        $expectedImages = [
            'guide-to-exporting-agricultural-products' => 'sourcing',
            'choose-fresh-produce-that-travels-well' => 'sorting-grading',
            'origin-certificates-and-export-paperwork' => 'documentation',
            'bangladesh-seasonal-produce-sourcing-guide' => 'sourcing',
            'packaging-that-protects-produce-in-transit' => 'packaging',
            'traceability-from-farm-to-final-shipment' => 'documentation',
            'first-international-produce-shipment-checklist' => 'delivery',
            'cold-chain-planning-for-fresh-produce-exports' => 'quality-inspection',
            'air-or-sea-freight-for-fresh-produce' => 'shipment',
            'write-a-clear-produce-product-specification' => 'quality-inspection',
        ];

        foreach ($expectedImages as $slug => $imageKey) {
            $post = BlogPost::query()->where('slug', $slug)->firstOrFail();

            $this->assertSame($imageKey, $post->journal_image_key);
            $this->assertSame(
                BlogPost::getJournalImageOptions()[$imageKey]['image'],
                $post->getJournalImageUrl(),
            );
        }

        $this->assertFalse($legacyCoverPost->fresh()->hasMedia('featured'));
    }

    public function test_historical_metrics_seed_once_without_overwriting_live_counts(): void
    {
        Storage::fake('public');
        $this->seed(BlogContentSeeder::class);

        $this->seed(BlogPostMetricsSeeder::class);

        $post = BlogPost::query()->where('slug', 'guide-to-exporting-agricultural-products')->firstOrFail();
        $this->assertSame(8452, $post->views_count);
        $this->assertSame(3184, $post->likes_count);
        $this->assertSame(428, $post->shares_count);

        $post->increment('views_count');
        $this->seed(BlogPostMetricsSeeder::class);

        $this->assertSame(8453, $post->fresh()->views_count);
    }

    private function createPost(BlogCategory $category, string $title, array $overrides = []): BlogPost
    {
        return BlogPost::query()->create(array_merge([
            'blog_category_id' => $category->id,
            'title' => $title,
            'excerpt' => "{$title} summary.",
            'body' => '<p>Helpful article content for readers.</p>',
            'author_name' => 'Deshmaya Team',
            'status' => 'published',
            'published_at' => now()->subDay(),
        ], $overrides));
    }
}
