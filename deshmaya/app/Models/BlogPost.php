<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

#[Fillable(['blog_category_id', 'title', 'slug', 'excerpt', 'body', 'author_name', 'journal_image_key', 'status', 'is_featured', 'published_at', 'seo_title', 'seo_description', 'views_count', 'likes_count', 'shares_count'])]
class BlogPost extends Model implements HasMedia
{
    use InteractsWithMedia;
    use SoftDeletes;

    public static function getJournalImageOptions(): array
    {
        return [
            'sourcing' => ['label' => 'Sourcing', 'image' => '/images/how-we-export/sourcing.jpg'],
            'quality-inspection' => ['label' => 'Quality inspection', 'image' => '/images/how-we-export/quality-inspection.png'],
            'sorting-grading' => ['label' => 'Sorting & grading', 'image' => '/images/how-we-export/sorting-grading.png'],
            'packaging' => ['label' => 'Packaging', 'image' => '/images/how-we-export/packaging.png'],
            'documentation' => ['label' => 'Documentation', 'image' => '/images/how-we-export/documentation.jpg'],
            'shipment' => ['label' => 'Shipment', 'image' => '/images/how-we-export/shipment.png'],
            'delivery' => ['label' => 'Delivery', 'image' => '/images/how-we-export/delivery.jpg'],
        ];
    }

    public function getJournalImageUrl(): string
    {
        if ($mediaUrl = $this->getAvailableMediaUrl()) {
            return $mediaUrl;
        }

        $options = self::getJournalImageOptions();
        $selectedImage = $options[$this->journal_image_key ?? ''] ?? null;

        if ($selectedImage) {
            return $selectedImage['image'];
        }

        $images = array_column($options, 'image');

        return $images[max(0, ((int) $this->getKey()) - 1) % count($images)];
    }

    protected static function booted(): void
    {
        static::saving(function (self $post): void {
            $baseSlug = Str::slug($post->slug ?: $post->title) ?: 'article';
            $slug = $baseSlug;
            $suffix = 2;

            while (static::withTrashed()
                ->where('slug', $slug)
                ->when($post->exists, fn (Builder $query): Builder => $query->whereKeyNot($post->getKey()))
                ->exists()) {
                $slug = "{$baseSlug}-{$suffix}";
                $suffix++;
            }

            $post->slug = $slug;
        });
    }

    protected function casts(): array
    {
        return [
            'blog_category_id' => 'integer',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
            'views_count' => 'integer',
            'likes_count' => 'integer',
            'shares_count' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BlogCategory::class, 'blog_category_id');
    }

    public function engagements(): HasMany
    {
        return $this->hasMany(BlogPostEngagement::class);
    }

    public function recordViewForVisitor(string $visitorHash): bool
    {
        $now = now();
        $inserted = DB::table('blog_post_engagements')->insertOrIgnore([
            'blog_post_id' => $this->getKey(),
            'visitor_hash' => $visitorHash,
            'type' => BlogPostEngagement::TYPE_VIEW,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted > 0) {
            $this->increment('views_count');
        }

        return $inserted > 0;
    }

    public function toggleLikeForVisitor(string $visitorHash): bool
    {
        return DB::transaction(function () use ($visitorHash): bool {
            $post = self::query()->lockForUpdate()->findOrFail($this->getKey());
            $like = $post->engagements()
                ->where('visitor_hash', $visitorHash)
                ->where('type', BlogPostEngagement::TYPE_LIKE)
                ->first();

            if ($like) {
                $like->delete();

                if ($post->likes_count > 0) {
                    $post->decrement('likes_count');
                }

                $this->likes_count = $post->likes_count;

                return false;
            }

            $post->engagements()->create([
                'visitor_hash' => $visitorHash,
                'type' => BlogPostEngagement::TYPE_LIKE,
            ]);
            $post->increment('likes_count');
            $this->likes_count = $post->likes_count;

            return true;
        });
    }

    public function recordShare(): void
    {
        $this->increment('shares_count');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    public function getReadingTimeAttribute(): int
    {
        $wordCount = str_word_count(strip_tags($this->body));

        return max(1, (int) ceil($wordCount / 220));
    }

    public function getAvailableMediaUrl(): ?string
    {
        $media = $this->getFirstMedia('featured');

        if (! $media) {
            return null;
        }

        $conversionDisk = Storage::disk($media->conversions_disk ?: $media->disk);

        if ($media->hasGeneratedConversion('preview')
            && $conversionDisk->exists($media->getPathRelativeToRoot('preview'))) {
            return $media->getUrl('preview');
        }

        return Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())
            ? $media->getUrl()
            : null;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('featured')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/avif']);
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('preview')
            ->fit(Fit::Crop, 1200, 800)
            ->performOnCollections('featured');
    }
}
