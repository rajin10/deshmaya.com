@extends('layouts.app')
@section('title', 'Certifications & Documentation')
@section('description', 'Read practical insights about agricultural exports, quality standards, sourcing and international trade from Deshmaya.')
@section('content')
<x-page-banner title="Certifications" subtitle="Practical stories, export insights and industry knowledge." tone="quality" image="/images/features/home-shipment.jpg" />

@php
    $featured = [
        'category' => 'Export Guide',
        'title' => 'A practical guide to exporting agricultural products',
        'excerpt' => 'From product selection and quality checks to documentation and delivery, here is what importers should consider before placing an international order.',
        'image' => '/images/features/home-shipment.jpg',
        'date' => 'November 20, 2026',
        'read_time' => '8 min read',
    ];

    $posts = [
        ['category' => 'Quality', 'title' => 'How to choose fresh produce that travels well', 'excerpt' => 'The key quality markers buyers can look for to maintain freshness throughout long-distance transport.', 'image' => '/images/Vegetable list/carrot/c74fc84d79457a9fa8fe4d94735bc5f9.jpg', 'date' => 'November 18, 2026', 'read_time' => '5 min read'],
        ['category' => 'Trade', 'title' => 'Understanding origin certificates and export paperwork', 'excerpt' => 'A simple overview of the documents commonly reviewed during agricultural import and export.', 'image' => '/images/features/about-farmers.jpg', 'date' => 'November 14, 2026', 'read_time' => '6 min read'],
        ['category' => 'Sourcing', 'title' => 'Bangladesh’s seasonal produce: what to source and when', 'excerpt' => 'Plan sourcing around local harvest seasons for better availability, value and consistent quality.', 'image' => '/images/Vegetable list/Onion/36700-0w0h0_Organic_Red_Onion_From_Italy.jpg', 'date' => 'November 10, 2026', 'read_time' => '4 min read'],
        ['category' => 'Packaging', 'title' => 'Packaging choices that protect produce in transit', 'excerpt' => 'Learn how ventilation, cushioning and carton selection help reduce damage during shipment.', 'image' => '/images/banners/products.webp', 'date' => 'November 6, 2026', 'read_time' => '7 min read'],
        ['category' => 'Quality', 'title' => 'Traceability matters: from farm to final shipment', 'excerpt' => 'Why clear sourcing records and batch-level information are becoming essential for global buyers.', 'image' => '/images/Vegetable list/cabbage/2416b974b82a8ad589456bdaa37c3b35.jpg', 'date' => 'November 2, 2026', 'read_time' => '5 min read'],
        ['category' => 'Trade', 'title' => 'Preparing for a first international produce shipment', 'excerpt' => 'A buyer’s checklist covering specifications, timelines, inspections, documentation and communication.', 'image' => '/images/banners/export-markets.jpg', 'date' => 'October 28, 2026', 'read_time' => '9 min read'],
    ];
@endphp

<section class="blog-section" x-data="{ category: 'All' }">
    <div class="container-shell">
        <div class="blog-toolbar" data-reveal>
            <div>
                <p class="eyebrow">From our journal</p>
                <h2>Insights for global buyers</h2>
            </div>
            <div class="blog-filters" aria-label="Filter articles">
                @foreach(['All', 'Export Guide', 'Quality', 'Trade', 'Sourcing', 'Packaging'] as $filter)
                    <button type="button" @click="category = '{{ $filter }}'" :class="{ 'is-active': category === '{{ $filter }}' }">{{ $filter }}</button>
                @endforeach
            </div>
        </div>

        <article class="featured-post" data-reveal>
            <a class="featured-post__image" href="#" aria-label="Read {{ $featured['title'] }}">
                <x-picture :src="$featured['image']" :alt="$featured['title']" />
            </a>
            <div class="featured-post__body">
                <span class="post-category">{{ $featured['category'] }}</span>
                <h3><a href="#">{{ $featured['title'] }}</a></h3>
                <p>{{ $featured['excerpt'] }}</p>
                <div class="post-meta">
                    <span>{{ $featured['date'] }}</span>
                    <span aria-hidden="true">•</span>
                    <span>{{ $featured['read_time'] }}</span>
                </div>
                <a class="text-link" href="#">Read article <span aria-hidden="true">→</span></a>
            </div>
        </article>

        <div class="post-grid">
            @foreach($posts as $post)
                <article class="post-card" data-reveal x-show="category === 'All' || category === '{{ $post['category'] }}'" x-transition>
                    <a class="post-card__image" href="#" aria-label="Read {{ $post['title'] }}">
                        <x-picture :src="$post['image']" :alt="$post['title']" />
                    </a>
                    <div class="post-card__body">
                        <span class="post-category">{{ $post['category'] }}</span>
                        <h3><a href="#">{{ $post['title'] }}</a></h3>
                        <p>{{ $post['excerpt'] }}</p>
                        <div class="post-meta">
                            <span>{{ $post['date'] }}</span>
                            <span aria-hidden="true">•</span>
                            <span>{{ $post['read_time'] }}</span>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section class="blog-newsletter">
    <div class="container-shell blog-newsletter__inner">
        <div>
            <p class="eyebrow">Stay informed</p>
            <h2>Export insights in your inbox</h2>
            <p>Receive practical updates on sourcing, seasonal produce and international trade.</p>
        </div>
        <form class="blog-newsletter__form" action="{{ route('contact') }}" method="get">
            <label class="sr-only" for="newsletter-email">Email address</label>
            <input id="newsletter-email" type="email" name="email" placeholder="Your email address" required>
            <button type="submit">Subscribe <span aria-hidden="true">→</span></button>
        </form>
    </div>
</section>

<section class="cta-band">
    <div class="container-shell cta-band__inner">
        <div><p class="eyebrow text-white/75">Need a specific document?</p><h2>Let’s discuss your destination requirements.</h2></div>
        <a class="button button--light" href="{{ route('contact') }}">Contact Us <span aria-hidden="true">→</span></a>
    </div>
</section>
@endsection
