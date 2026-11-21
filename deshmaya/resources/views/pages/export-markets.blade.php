@extends('layouts.app')
@section('title', 'Export Markets')
@section('description', 'Deshmaya connects Bangladesh-sourced agricultural products with buyers across international markets.')
@section('content')
<x-page-banner title="Export Markets" subtitle="From Bangladesh to global markets." tone="markets" image="/images/banners/export-markets.jpg" />

<section class="section-shell">
    <div class="container-shell market-layout">
        <div class="market-copy">
            <p class="eyebrow">Across borders</p>
            <h2>Our Market Reach</h2>
            <p>We work with importers and buyers to coordinate agricultural shipments from Bangladesh to destinations across the region and beyond.</p>
            <p>Each inquiry is reviewed individually so product availability, documentation and logistics can be aligned with the destination.</p>
            <a class="button button--primary" href="{{ route('request-quote') }}">Discuss Your Market <span aria-hidden="true">→</span></a>
        </div>
        <figure class="market-map">
            <img class="market-map__image" src="{{ asset('images/export-world-map-bangladesh.svg') }}"
                alt="World map showing export routes from Bangladesh by air, sea and road"
                loading="lazy" decoding="async">
        </figure>
    </div>
</section>

<section class="section-shell section-shell--tint">
    <div class="container-shell">
        <x-section-heading eyebrow="Markets of focus" title="Expanding across global markets" description="We welcome inquiries from buyers in established and emerging destinations." center />
        <div class="market-list">
            @foreach(['Malaysia', 'United Arab Emirates', 'Saudi Arabia', 'Qatar', 'Oman', 'Kuwait'] as $market)
                <div class="market-list__item" data-reveal><span class="market-list__mark" aria-hidden="true">◎</span><strong>{{ $market }}</strong></div>
            @endforeach
        </div>
    </div>
</section>
@endsection
