@extends('layouts.app')
@section('title', 'Deshmaya Journal')
@section('description', 'Fresh guidance for global buyers on sourcing, quality, packaging and shipping agricultural products from Bangladesh.')
@section('content')
<x-page-banner
    class="page-banner--journal"
    eyebrow="The Deshmaya Journal"
    breadcrumbTitle="Deshmaya Journal"
    title="Fresh insights. Stronger trade."
    subtitle="Buyer-focused guidance on sourcing, quality and export logistics—grounded in Bangladesh and built for global trade."
    ctaText="Explore the journal"
    ctaUrl="#journal-articles"
    tone="quality"
    image="/images/how-we-export/shipment.png"
/>

<section id="journal-articles" class="blog-section">
    <div class="container-shell">
        <div class="blog-toolbar" data-reveal>
            <div class="blog-toolbar__intro">
                <p class="eyebrow">The latest from Deshmaya</p>
                <h2>Ideas for your next order</h2>
                <p>Practical perspectives on sourcing, quality and export, curated for global buyers.</p>
            </div>
            <a class="blog-contribute-card" href="{{ route('blog.submit') }}">
                <span class="blog-contribute-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none">
                        <path d="M12 20h9" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
                        <path d="m16.5 3.5 4 4L8 20l-5 1 1-5L16.5 3.5Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                </span>
                <span class="blog-contribute-card__copy">
                    <span>Contribute to the journal</span>
                    <strong>Share your story</strong>
                </span>
                <span class="blog-contribute-card__arrow" aria-hidden="true">↗</span>
            </a>
        </div>

        <div class="blog-topic-panel" data-reveal>
            <div class="blog-topic-panel__intro">
                <div>
                    <p class="eyebrow">Explore the journal</p>
                    <h3>Browse by topic</h3>
                    <p class="blog-topic-panel__description">Find the guidance you need, one subject at a time.</p>
                </div>
                <div class="blog-topic-panel__summary">
                    <strong>{{ $categories->count() }}</strong>
                    <span>{{ $categories->count() === 1 ? 'topic' : 'topics' }}</span>
                    <i aria-hidden="true"></i>
                    <strong>{{ $categories->sum('posts_count') }}</strong>
                    <span>articles</span>
                </div>
            </div>
            <nav class="blog-filters" aria-label="Filter articles by category">
                <a href="{{ route('certification') }}" @class(['is-active' => ! $activeCategory]) @if(! $activeCategory) aria-current="page" @endif aria-label="Show all {{ $categories->sum('posts_count') }} articles">
                    <span class="blog-filter__index" aria-hidden="true">ALL</span>
                    <span class="blog-filter__name">All articles</span>
                    <span class="blog-filter__count">{{ $categories->sum('posts_count') }}</span>
                </a>
                @foreach($categories as $category)
                    <a href="{{ route('certification', ['category' => $category->slug]) }}"
                        @class(['is-active' => $activeCategory?->is($category)])
                        @if($activeCategory?->is($category)) aria-current="page" @endif
                        aria-label="Filter by {{ $category->name }}, {{ $category->posts_count }} {{ $category->posts_count === 1 ? 'article' : 'articles' }}">
                        <span class="blog-filter__index" aria-hidden="true">{{ sprintf('%02d', $loop->iteration) }}</span>
                        <span class="blog-filter__name">{{ $category->name }}</span>
                        <span class="blog-filter__count">{{ $category->posts_count }}</span>
                    </a>
                @endforeach
            </nav>
        </div>

        @if($featuredPost)
            <article class="featured-post" data-reveal>
                <a class="featured-post__image" href="{{ route('blog.show', $featuredPost->slug) }}" aria-label="Read {{ $featuredPost->title }}">
                    <x-picture :src="$featuredPost->getJournalImageUrl()" :alt="$featuredPost->title" />
                </a>
                <div class="featured-post__body">
                    <a class="post-category" href="{{ route('certification', ['category' => $featuredPost->category->slug]) }}">{{ $featuredPost->category->name }}</a>
                    <h3><a href="{{ route('blog.show', $featuredPost->slug) }}">{{ $featuredPost->title }}</a></h3>
                    <p>{{ $featuredPost->excerpt }}</p>
                    <div class="post-meta">
                        <span>{{ $featuredPost->author_name }}</span>
                        <span aria-hidden="true">•</span>
                        <time datetime="{{ $featuredPost->published_at->toAtomString() }}">{{ $featuredPost->published_at->format('M j, Y') }}</time>
                        <span aria-hidden="true">•</span>
                        <span>{{ $featuredPost->reading_time }} min read</span>
                    </div>
                    <x-blog-engagement :post="$featuredPost" :liked="$featuredPost->liked_by_visitor" compact />
                    <a class="text-link" href="{{ route('blog.show', $featuredPost->slug) }}">Read article <span aria-hidden="true">→</span></a>
                </div>
            </article>
        @endif

        @if($posts->count())
            <div class="post-grid">
                @foreach($posts as $post)
                    <article class="post-card" data-reveal>
                        <a class="post-card__image" href="{{ route('blog.show', $post->slug) }}" aria-label="Read {{ $post->title }}">
                            <x-picture :src="$post->getJournalImageUrl()" :alt="$post->title" />
                        </a>
                        <div class="post-card__body">
                            <a class="post-category" href="{{ route('certification', ['category' => $post->category->slug]) }}">{{ $post->category->name }}</a>
                            <h3><a href="{{ route('blog.show', $post->slug) }}">{{ $post->title }}</a></h3>
                            <p>{{ $post->excerpt }}</p>
                            <div class="post-meta">
                                <time datetime="{{ $post->published_at->toAtomString() }}">{{ $post->published_at->format('M j, Y') }}</time>
                                <span aria-hidden="true">•</span>
                                <span>{{ $post->reading_time }} min read</span>
                            </div>
                            <x-blog-engagement :post="$post" :liked="$post->liked_by_visitor" compact />
                        </div>
                    </article>
                @endforeach
            </div>
            @if($posts->hasPages())
                <div class="blog-pagination">{{ $posts->links() }}</div>
            @endif
        @elseif(! $featuredPost)
            <div class="blog-empty" data-reveal>
                <span aria-hidden="true">✦</span>
                <h3>{{ $activeCategory ? 'No articles in this category yet' : 'New insights are on the way' }}</h3>
                <p>Check back soon for practical updates from the Deshmaya team.</p>
                @if($activeCategory)
                    <a class="text-link" href="{{ route('certification') }}">Browse all articles <span aria-hidden="true">→</span></a>
                @endif
            </div>
        @endif
    </div>
</section>

<section class="blog-newsletter">
    <div class="container-shell blog-newsletter__inner">
        <div>
            <p class="eyebrow">Need help planning an order?</p>
            <h2>Let’s talk about your sourcing needs.</h2>
            <p>Our team can help you discuss products, specifications and export requirements.</p>
        </div>
        <a class="button button--primary" href="{{ route('contact') }}">Talk to our team <span aria-hidden="true">→</span></a>
    </div>
</section>
@endsection
