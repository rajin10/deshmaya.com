<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\BlogSubmissions\Pages\ViewBlogSubmission;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\BlogSubmission;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BlogSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_readers_can_submit_stories_for_review_without_publishing_them(): void
    {
        $category = BlogCategory::query()->create(['name' => 'Quality']);

        $formResponse = $this->get(route('blog.submit'));
        $formResponse
            ->assertOk()
            ->assertSee('Send for editorial review')
            ->assertSee('/images/how-we-export/quality-inspection.png', false);

        foreach (BlogPost::getJournalImageOptions() as $option) {
            $this->assertStringContainsString($option['image'], $formResponse->getContent());
        }

        $this->post(route('blog.submit.store'), $this->submissionData($category))
            ->assertRedirect(route('blog.submit'))
            ->assertSessionHas('status');

        $submission = BlogSubmission::query()->firstOrFail();

        $this->assertSame(BlogSubmission::STATUS_PENDING, $submission->status);
        $this->assertSame(0, BlogPost::query()->count());
        $this->get(route('certification'))->assertDontSee($submission->title);
    }

    public function test_submission_requires_original_work_confirmation_and_a_curated_cover(): void
    {
        $category = BlogCategory::query()->create(['name' => 'Quality']);

        $this->from(route('blog.submit'))
            ->post(route('blog.submit.store'), $this->submissionData($category, [
                'journal_image_key' => 'external-image',
                'rights_confirmation' => false,
            ]))
            ->assertRedirect(route('blog.submit'))
            ->assertSessionHasErrors(['journal_image_key', 'rights_confirmation']);

        $this->assertSame(0, BlogSubmission::query()->count());
    }

    public function test_admin_can_publish_a_submission_after_review(): void
    {
        $admin = $this->createAdmin();
        $category = BlogCategory::query()->create(['name' => 'Quality']);
        $data = $this->submissionData($category, [
            'body' => "A careful quality process protects each shipment.\n\n<script>alert('unsafe')</script> Keep records for every lot.",
        ]);
        $this->post(route('blog.submit.store'), $data);
        $submission = BlogSubmission::query()->firstOrFail();
        Filament::setCurrentPanel('admin');

        Livewire::actingAs($admin)
            ->test(ViewBlogSubmission::class, ['record' => $submission->getKey()])
            ->callAction('publish', data: ['blog_category_id' => $category->getKey()])
            ->assertHasNoActionErrors();

        $submission->refresh();
        $post = BlogPost::query()->findOrFail($submission->blog_post_id);

        $this->assertSame(BlogSubmission::STATUS_PUBLISHED, $submission->status);
        $this->assertSame($admin->getKey(), $submission->reviewed_by);
        $this->assertSame('quality-inspection', $post->journal_image_key);
        $this->assertStringContainsString('&lt;script&gt;', $post->body);
        $this->get(route('blog.show', $post->slug))
            ->assertOk()
            ->assertSee($post->title)
            ->assertSee('/images/how-we-export/quality-inspection.png', false)
            ->assertDontSee($submission->author_email)
            ->assertSee('&lt;script&gt;alert', false)
            ->assertDontSee('<script>alert', false);
    }

    public function test_readers_can_upload_a_private_4k_cover_that_is_published_with_approval(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $category = BlogCategory::query()->create(['name' => 'Quality']);

        $this->post(route('blog.submit.store'), $this->submissionData($category, [
            'cover_image' => UploadedFile::fake()->image('field-notes.jpg', 3840, 2160),
        ]))
            ->assertRedirect(route('blog.submit'));

        $submission = BlogSubmission::query()->firstOrFail();
        $privatePath = $submission->cover_image_path;
        Storage::disk('local')->assertExists($privatePath);
        $this->get(route('admin.blog-submissions.cover', ['submission' => $submission]))
            ->assertForbidden();

        $admin = $this->createAdmin();
        $coverResponse = $this->actingAs($admin)
            ->get(route('admin.blog-submissions.cover', ['submission' => $submission]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('private', $coverResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $coverResponse->headers->get('Cache-Control'));

        Filament::setCurrentPanel('admin');
        Livewire::actingAs($admin)
            ->test(ViewBlogSubmission::class, ['record' => $submission->getKey()])
            ->callAction('publish', data: ['blog_category_id' => $category->getKey()])
            ->assertHasNoActionErrors();

        $submission->refresh();
        $post = BlogPost::query()->findOrFail($submission->blog_post_id);
        Storage::disk('local')->assertMissing($privatePath);
        $this->assertNull($submission->cover_image_path);
        $this->assertNotNull($post->getAvailableMediaUrl());
        $this->assertSame($post->getAvailableMediaUrl(), $post->getJournalImageUrl());
        $this->get(route('blog.show', $post->slug))
            ->assertOk()
            ->assertSee($post->getJournalImageUrl(), false);
    }

    public function test_honeypot_submissions_receive_a_generic_success_without_being_saved(): void
    {
        $category = BlogCategory::query()->create(['name' => 'Quality']);

        $this->post(route('blog.submit.store'), $this->submissionData($category, [
            'website' => 'automated-spam',
        ]))
            ->assertRedirect(route('blog.submit'))
            ->assertSessionHas('status');

        $this->assertSame(0, BlogSubmission::query()->count());
    }

    public function test_admin_can_reject_a_submission_without_creating_a_blog_post(): void
    {
        $admin = $this->createAdmin();
        $category = BlogCategory::query()->create(['name' => 'Quality']);
        $this->post(route('blog.submit.store'), $this->submissionData($category));
        $submission = BlogSubmission::query()->firstOrFail();
        Filament::setCurrentPanel('admin');

        Livewire::actingAs($admin)
            ->test(ViewBlogSubmission::class, ['record' => $submission->getKey()])
            ->callAction('reject')
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('blog_submissions', [
            'id' => $submission->getKey(),
            'status' => BlogSubmission::STATUS_REJECTED,
            'reviewed_by' => $admin->getKey(),
        ]);
        $this->assertSame(0, BlogPost::query()->count());
    }

    private function submissionData(BlogCategory $category, array $overrides = []): array
    {
        return array_merge([
            'author_name' => 'Guest Writer',
            'author_email' => 'writer@example.com',
            'title' => 'A practical lesson in quality',
            'blog_category_id' => $category->getKey(),
            'excerpt' => 'A practical guide to improving product quality for export buyers.',
            'body' => str_repeat('Careful inspection and clear product specifications help every team prepare a better shipment. ', 2),
            'journal_image_key' => 'quality-inspection',
            'rights_confirmation' => true,
        ], $overrides);
    }

    private function createAdmin(): User
    {
        $admin = User::query()->create([
            'name' => 'Editorial Admin',
            'email' => 'editor@example.com',
            'password' => 'test-password',
        ]);
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }
}
