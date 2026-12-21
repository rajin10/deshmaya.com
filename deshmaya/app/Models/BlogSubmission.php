<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

#[Fillable(['blog_category_id', 'blog_post_id', 'reviewed_by', 'title', 'author_name', 'author_email', 'excerpt', 'body', 'journal_image_key', 'cover_image_path', 'status', 'reviewed_at'])]
class BlogSubmission extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_REJECTED = 'rejected';

    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    protected function casts(): array
    {
        return [
            'blog_category_id' => 'integer',
            'blog_post_id' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BlogCategory::class, 'blog_category_id');
    }

    public function blogPost(): BelongsTo
    {
        return $this->belongsTo(BlogPost::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function getJournalImageUrl(): string
    {
        $options = BlogPost::getJournalImageOptions();

        return $options[$this->journal_image_key]['image'] ?? $options['sourcing']['image'];
    }

    public function getCoverPreviewUrl(): string
    {
        if ($this->cover_image_path) {
            return route('admin.blog-submissions.cover', ['submission' => $this]);
        }

        $imageUrl = $this->blogPost?->getJournalImageUrl() ?? $this->getJournalImageUrl();

        return filter_var($imageUrl, FILTER_VALIDATE_URL) ? $imageUrl : asset($imageUrl);
    }

    public function publishToBlog(int $categoryId, int $reviewerId): BlogPost
    {
        [$post, $coverImagePath] = DB::transaction(function () use ($categoryId, $reviewerId): array {
            $submission = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($submission->status !== self::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'submission' => 'This submission has already been reviewed.',
                ]);
            }

            $category = BlogCategory::query()
                ->active()
                ->whereKey($categoryId)
                ->firstOrFail();
            $coverImagePath = $submission->cover_image_path;

            if ($coverImagePath && ! Storage::disk('local')->exists($coverImagePath)) {
                throw new RuntimeException('The submitted cover image is unavailable. Ask the author to send it again before publishing.');
            }

            $paragraphs = preg_split('/\R{2,}/u', trim($submission->body), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $body = collect($paragraphs)
                ->map(fn (string $paragraph): string => '<p>'.nl2br(e(trim($paragraph))).'</p>')
                ->implode("\n");

            $post = BlogPost::query()->create([
                'blog_category_id' => $category->getKey(),
                'title' => $submission->title,
                'excerpt' => $submission->excerpt,
                'body' => $body,
                'author_name' => $submission->author_name,
                'journal_image_key' => $submission->journal_image_key,
                'status' => 'published',
                'is_featured' => false,
                'published_at' => now(),
            ]);

            if ($coverImagePath) {
                $post->addMediaFromDisk($coverImagePath, 'local')
                    ->toMediaCollection('featured', 'public');
            }

            $submission->update([
                'blog_category_id' => $category->getKey(),
                'blog_post_id' => $post->getKey(),
                'cover_image_path' => null,
                'status' => self::STATUS_PUBLISHED,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
            ]);

            return [$post, $coverImagePath];
        });

        if ($coverImagePath && ! Storage::disk('local')->delete($coverImagePath)) {
            Log::warning('A published blog submission cover could not be removed from private storage.', [
                'blog_submission_id' => $this->getKey(),
            ]);
        }

        return $post;
    }

    public function rejectBy(int $reviewerId): void
    {
        DB::transaction(function () use ($reviewerId): void {
            $submission = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($submission->status !== self::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'submission' => 'This submission has already been reviewed.',
                ]);
            }

            $submission->update([
                'status' => self::STATUS_REJECTED,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
            ]);
        });
    }
}
