<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

#[Fillable(['blog_category_id', 'title', 'slug', 'excerpt', 'body', 'author_name', 'status', 'is_featured', 'published_at', 'seo_title', 'seo_description'])]
class BlogPost extends Model implements HasMedia
{
    use InteractsWithMedia;
    use SoftDeletes;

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
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BlogCategory::class, 'blog_category_id');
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
