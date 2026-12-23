@props(['post'])

<div {{ $attributes->class(['blog-metrics']) }} aria-label="Article engagement totals">
    <span class="blog-metrics__item" aria-label="{{ number_format($post->views_count) }} views">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
        <span class="blog-metrics__value" data-blog-metric="views">{{ number_format($post->views_count) }}</span>
        <span>{{ $post->views_count === 1 ? 'view' : 'views' }}</span>
    </span>
    <span class="blog-metrics__item" aria-label="{{ number_format($post->likes_count) }} likes">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8l1.1 1.1L12 21l7.8-7.5 1.1-1.1a5.5 5.5 0 0 0-.1-7.8Z"/></svg>
        <span class="blog-metrics__value" data-blog-metric="likes" data-blog-metric-value="{{ $post->likes_count }}">{{ number_format($post->likes_count) }}</span>
        <span>{{ $post->likes_count === 1 ? 'like' : 'likes' }}</span>
    </span>
    <span class="blog-metrics__item" aria-label="{{ number_format($post->shares_count) }} shares">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.7 10.7 6.6-4.4m-6.6 7 6.6 4.4"/></svg>
        <span class="blog-metrics__value" data-blog-metric="shares" data-blog-metric-value="{{ $post->shares_count }}">{{ number_format($post->shares_count) }}</span>
        <span>{{ $post->shares_count === 1 ? 'share' : 'shares' }}</span>
    </span>
</div>
