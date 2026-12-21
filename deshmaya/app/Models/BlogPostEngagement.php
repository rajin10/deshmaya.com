<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['blog_post_id', 'visitor_hash', 'type'])]
class BlogPostEngagement extends Model
{
    public const TYPE_VIEW = 'view';

    public const TYPE_LIKE = 'like';

    public function blogPost(): BelongsTo
    {
        return $this->belongsTo(BlogPost::class);
    }
}
