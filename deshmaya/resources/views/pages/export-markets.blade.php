@extends('layouts.app')
@section('title', 'Export Markets')
@section('description', 'Fresh Bangladeshi produce for buyers focused on the UK and Europe, Malaysia and Saudi Arabia. Inquiries welcome from other markets.')
@section('content')
@php
$markets = [
    ['name' => 'United Kingdom', 'region' => 'Priority market', 'flag' => null, 'note' => 'Priority market for Bangladeshi fresh produce'],
    ['name' => 'Europe', 'region' => 'Priority market', 'flag' => null, 'note' => 'Importers and wholesalers serving South Asian communities'],
    ['name' => 'Malaysia', 'region' => 'Southeast Asia', 'flag' => 'my.png'],
    ['name' => 'Saudi Arabia', 'region' => 'Gulf region', 'flag' => 'sa.png'],
];
@endphp

<x-page-banner title="Export Markets" subtitle="From Bangladesh to global markets." tone="markets" image="/images/banners/export-markets.png" />

<section class="section-shell">
    <div class="container-shell market-layout">
        <div class="market-copy">
            <p class="eyebrow">Across borders</p>
            <h2>Our Market Reach</h2>
            <p>We focus on markets with strong Bangladeshi and South Asian communities — the UK and Europe, Malaysia and Saudi Arabia — and welcome inquiries from other diaspora destinations.</p>
            <p>Inquiries from other destinations — including the United Arab Emirates, Qatar, Oman and Kuwait — are welcome. Each inquiry is reviewed individually so product availability, documentation and logistics can be aligned with the destination.</p>
            <a class="button button--primary" href="{{ route('request-quote') }}">Discuss Your Market <span aria-hidden="true">→</span></a>
        </div>
        <figure class="market-map">
            <picture>
                <source type="image/webp" srcset="{{ asset('images/market-reach.webp') }}">
                <img class="market-map__image" src="{{ asset('images/market-reach.png') }}"
                    alt="Produce export routes from Bangladesh to global markets"
                    width="1365" height="768"
                    loading="lazy" decoding="async">
            </picture>
        </figure>
    </div>
</section>

<section class="section-shell section-shell--tint">
    <div class="container-shell">
        <x-section-heading eyebrow="Markets of focus" title="Markets we focus on" description="Route and documentation are confirmed for your destination before an order is agreed." center />
        <div class="market-list">
            @foreach($markets as $market)
                <article class="market-card" data-reveal>
                    <div class="market-card__topline">
                        <p class="market-card__region">{{ $market['region'] }}</p>
                        <span class="market-card__index" aria-hidden="true">{{ sprintf('%02d', $loop->iteration) }}</span>
                    </div>
                    <div class="market-card__identity">
                        <figure class="market-card__flag-frame">
                            @if($market['flag'])
                            <img
                                src="{{ asset('images/market-flags/' . $market['flag']) }}"
                                alt="Flag of {{ $market['name'] }}"
                                width="72"
                                height="48"
                                loading="lazy"
                                decoding="async"
                            >
                            @endif
                        </figure>
                        <div>
                            <h3>{{ $market['name'] }}</h3>
                            <p class="market-card__subtitle">{{ $market['note'] ?? 'Priority export destination' }}</p>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>
@endsection
