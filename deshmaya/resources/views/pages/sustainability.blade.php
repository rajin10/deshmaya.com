@extends('layouts.app')
@section('title', 'Sustainable Fresh Produce Exporter from Bangladesh')
@section('description', 'Sustainable fresh produce export from Bangladesh: cold-chain handling, seasonal sourcing, jute packing and farmer-first relationships.')
@section('content')
<x-page-banner title="Sustainable Fresh Produce Export" subtitle="Fresh produce, exported with care for farmers, food and the future." tone="quality" image="/images/banners/about-us-hero.png" />

<section class="section-shell">
    <div class="container-shell">
        <x-section-heading eyebrow="Sustainable fresh produce export" title="Less waste. More freshness. Fairer sourcing." description="As an eco-friendly vegetable and fruit exporter from Bangladesh, we build sustainability into every shipment — from how produce is sourced and cooled to how it is packed and delivered to your market." center />
        <div class="quality-grid">
            @foreach([
                ['title' => 'Less Waste, More Freshness', 'text' => 'Cold-chain fresh produce export handling protects quality from sorting to shipment, so more of every harvest reaches your shelf in saleable condition.', 'image' => '/images/how-we-export/sourcing.jpg', 'alt' => 'Cold chain handling for sustainable fresh produce export from Bangladesh'],
                ['title' => 'Seasonal Sourcing', 'text' => 'We source with the Bangladeshi season — including seasonal mango — so produce travels at its natural best instead of being forced out of season.', 'image' => '/images/how-we-export/sorting-grading.jpg', 'alt' => 'Seasonal sourcing of fresh vegetables and fruits in Bangladesh'],
                ['title' => 'Jute & Responsible Packing', 'text' => 'Bangladesh is the home of jute. Where it suits the product and journey, we use jute and responsible packing choices agreed with each buyer.', 'image' => '/images/how-we-export/packaging.jpg', 'alt' => 'Jute packaging and responsible packing for produce export from Bangladesh'],
                ['title' => 'Farmer First', 'text' => 'Long-term relationships and fair value for growers keep quality consistent season after season. দেশের মাটি, বিশ্বের টেবিলে।', 'image' => '/images/how-we-export/quality-inspection.jpg', 'alt' => 'Farmer-first grading of export vegetables and fruits in Bangladesh'],
            ] as $pillar)
                <article class="quality-card hover-lift" data-reveal>
                    <x-picture class="quality-card__image" :src="$pillar['image']" :alt="$pillar['alt']" />
                    <div class="quality-card__body"><h3>{{ $pillar['title'] }}</h3><p>{{ $pillar['text'] }}</p></div>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section class="section-shell section-shell--tint">
    <div class="container-shell packaging-layout">
        <div>
            <p class="eyebrow">What buyers can expect</p>
            <h2>Responsible export, without empty claims.</h2>
            <p class="prose-copy">We do not hide behind labels we cannot prove. Instead, we share how each order is sourced, cooled, packed and documented — and our <a href="{{ route('products.index') }}">fresh vegetables and fruits</a> and <a href="{{ route('certifications') }}">export certifications and memberships</a> are available to confirmed buyers on request.</p>
        </div>
        <ul class="check-list">
            <li>Cold-chain handling to cut spoilage and waste</li>
            <li>Seasonal sourcing, including seasonal mango</li>
            <li>Jute and responsible packing options per order</li>
            <li>Farmer-first, long-term sourcing relationships</li>
            <li>Clear documentation for UK, Europe, Malaysia and Saudi Arabia</li>
        </ul>
    </div>
</section>

<section class="cta-band">
    <div class="container-shell cta-band__inner">
        <div><p class="eyebrow text-white/75">Sourcing sustainably from Bangladesh?</p><h2>Let’s plan your next shipment.</h2></div>
        <div>
            <a class="button button--light" href="{{ route('request-quote') }}">Request a Quote <span aria-hidden="true">→</span></a>
            <a class="button button--light" href="https://wa.me/8801577775921" target="_blank" rel="noopener noreferrer">WhatsApp +880 1577-775921</a>
        </div>
    </div>
</section>
@endsection
