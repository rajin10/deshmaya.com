@extends('layouts.app')
@section('title', $blogPost->seo_title ?: $blogPost->title)
@section('description', $blogPost->seo_description ?: $blogPost->excerpt)
@section('og_type', 'article')
@section('content')
@php
    $articleImage = $blogPost->getJournalImageUrl();
    $articleSchema = [
        '@context' => 'https://schema.org',
        '@type' => 'BlogPosting',
        'headline' => $blogPost->title,
        'description' => $blogPost->excerpt,
        'datePublished' => $blogPost->published_at->toAtomString(),
        'dateModified' => $blogPost->updated_at->toAtomString(),
        'author' => ['@type' => 'Organization', 'name' => $blogPost->author_name],
        'publisher' => ['@type' => 'Organization', 'name' => setting('general.site_name', 'Deshmaya')],
        'mainEntityOfPage' => route('blog.show', $blogPost->slug),
        'image' => $articleImage ? url($articleImage) : null,
    ];
@endphp
@push('head')
    <script type="application/ld+json">@json($articleSchema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)</script>
@endpush
<section class="blog-article-section">
    <div class="container-shell">
        <nav class="blog-article__breadcrumb" aria-label="Breadcrumb">
            <a href="{{ route('home') }}">Home</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('certification') }}">Blog</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('certification', ['category' => $blogPost->category->slug]) }}">{{ $blogPost->category->name }}</a>
        </nav>

        <article class="blog-article">
            <header class="blog-article__header">
                <a class="post-category" href="{{ route('certification', ['category' => $blogPost->category->slug]) }}">{{ $blogPost->category->name }}</a>
                <h1>{{ $blogPost->title }}</h1>
                <p class="blog-article__excerpt">{{ $blogPost->excerpt }}</p>
                <div class="post-meta">
                    <span>By {{ $blogPost->author_name }}</span>
                    <span aria-hidden="true">•</span>
                    <time datetime="{{ $blogPost->published_at->toAtomString() }}">{{ $blogPost->published_at->format('F j, Y') }}</time>
                    <span aria-hidden="true">•</span>
                    <span>{{ $blogPost->reading_time }} min read</span>
                </div>
                <x-blog-engagement :post="$blogPost" :liked="$likedByVisitor" />
            </header>

            @if($articleImage)
                <figure class="blog-article__cover">
                    <x-picture :src="$articleImage" :alt="$blogPost->title" :eager="true" />
                </figure>
            @endif

            <div class="blog-article__layout">
                <div class="blog-article__content">
                    {!! str($blogPost->body)->sanitizeHtml() !!}
                </div>
                <aside class="blog-article__aside">
                    <span class="eyebrow">Deshmaya buyer resources</span>
                    <h2>Planning an order?</h2>
                    <p>Talk with our team about sourcing, specifications and export requirements.</p>
                    <a class="text-link" href="{{ route('contact') }}">Talk to our team <span aria-hidden="true">→</span></a>
                </aside>
            </div>

            <footer class="blog-article__footer">
                <span>Filed under</span>
                <a class="post-category" href="{{ route('certification', ['category' => $blogPost->category->slug]) }}">{{ $blogPost->category->name }}</a>
                <a class="text-link" href="{{ route('certification') }}">Back to all articles <span aria-hidden="true">→</span></a>
            </footer>
        </article>

        @if($relatedPosts->isNotEmpty())
            <section class="blog-related" aria-labelledby="related-articles-heading">
                <div class="blog-related__heading">
                    <div><p class="eyebrow">Keep exploring</p><h2 id="related-articles-heading">More in {{ $blogPost->category->name }}</h2></div>
                    <a class="text-link" href="{{ route('certification', ['category' => $blogPost->category->slug]) }}">View category <span aria-hidden="true">→</span></a>
                </div>
                <div class="post-grid">
                    @foreach($relatedPosts as $post)
                        <article class="post-card" data-reveal>
                            <a class="post-card__image" href="{{ route('blog.show', $post->slug) }}" aria-label="Read {{ $post->title }}">
                                <x-picture :src="$post->getJournalImageUrl()" :alt="$post->title" />
                            </a>
                            <div class="post-card__body">
                                <span class="post-category">{{ $post->category->name }}</span>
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
            </section>
        @endif
    </div>
</section>
@endsection
