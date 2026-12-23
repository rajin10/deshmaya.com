@extends('layouts.app')
@section('title', 'Export Markets')
@section('description', 'Deshmaya connects Bangladesh-sourced agricultural products with buyers across international markets.')
@section('content')
@php
$markets = [
    ['name' => 'Malaysia', 'region' => 'Southeast Asia', 'flag' => 'my.png'],
    ['name' => 'United Arab Emirates', 'region' => 'Gulf region', 'flag' => 'ae.png'],
    ['name' => 'Saudi Arabia', 'region' => 'Gulf region', 'flag' => 'sa.png'],
    ['name' => 'Qatar', 'region' => 'Gulf region', 'flag' => 'qa.png'],
    ['name' => 'Oman', 'region' => 'Gulf region', 'flag' => 'om.png'],
    ['name' => 'Kuwait', 'region' => 'Gulf region', 'flag' => 'kw.png'],
];
@endphp

<x-page-banner title="Export Markets" subtitle="From Bangladesh to global markets." tone="markets" image="/images/banners/export-markets.png" />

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
            <img class="market-map__image" src="{{ asset('images/market-reach.png') }}"
                alt="Produce export routes from Bangladesh to global markets"
                loading="lazy" decoding="async">
        </figure>
    </div>
</section>

<section class="section-shell section-shell--tint">
    <div class="container-shell">
        <x-section-heading eyebrow="Markets of focus" title="Expanding across global markets" description="We welcome inquiries from buyers in established and emerging destinations." center />
        <div class="market-list">
            @foreach($markets as $market)
                <article class="market-card" data-reveal>
                    <div class="market-card__topline">
                        <p class="market-card__region">{{ $market['region'] }}</p>
                        <span class="market-card__index" aria-hidden="true">{{ sprintf('%02d', $loop->iteration) }}</span>
                    </div>
                    <div class="market-card__identity">
                        <figure class="market-card__flag-frame">
                            <img
                                src="{{ asset('images/market-flags/' . $market['flag']) }}"
                                alt="Flag of {{ $market['name'] }}"
                                width="72"
                                height="48"
                                loading="lazy"
                                decoding="async"
                            >
                        </figure>
                        <div>
                            <h3>{{ $market['name'] }}</h3>
                            <p class="market-card__subtitle">Priority export destination</p>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>
@endsection
