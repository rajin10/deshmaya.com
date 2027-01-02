@extends('layouts.app')
@section('title', 'About Us')
@section('description', 'Desh Maya is a Bangladesh fresh produce export business focused on the UK and Europe, Malaysia and Saudi Arabia. Inquiries welcome elsewhere.')
@section('content')
<section class="about-hero" aria-label="About Desh Maya">
    <h1 class="sr-only">About Us</h1>
    <x-picture
        class="about-hero__image"
        src="/images/banners/about-us-hero.png"
        alt="Desh Maya banner featuring local farmers, Bangladeshi produce and international export shipping."
        sizes="100vw"
        :eager="true"
    />
</section>

<section class="section-shell">
    <div class="container-shell split-feature split-feature--about">
        <div class="split-feature__copy">
            <p class="eyebrow">Who we are</p>
            <h2>Connecting Bangladesh’s farms to your market</h2>
            <p>Desh Maya is a Bangladesh-based fresh produce export business. We prepare vegetables and fruits for importers, wholesalers, ethnic groceries and South Asian restaurants serving Bangladeshi and South Asian communities — with a focus on the UK and Europe, Malaysia and Saudi Arabia, and inquiries welcome from other markets.</p><p>Desh means home. Maya means love. দেশের মাটি, বিশ্বের টেবিলে।</p>
            <p>We source our products from trusted farmers and suppliers, carefully coordinating selection, preparation, and delivery to meet the specific needs of each customer and order.</p>
            <a class="text-link" href="{{ route('products.index') }}">Explore our products <span aria-hidden="true">→</span></a>
        </div>
        <x-picture class="split-feature__image" src="/images/features/about-farmers.jpg" alt="Farmer selecting fresh produce" sizes="(min-width: 1024px) 50vw, 100vw" />
    </div>
</section>

<section class="section-shell section-shell--tint foundation-section">
    <div class="container-shell">
        <x-section-heading
            eyebrow="Our foundation"
            title="What guides every partnership"
            description="Our mission, vision and commitments shape how we source, prepare and deliver for every customer."
            center
        />
        <div class="foundation-grid">
            @foreach([
                ['number' => '01', 'icon' => '◎', 'title' => 'Our Mission', 'text' => 'Connect Bangladesh’s agricultural excellence with global markets through responsible sourcing, dependable quality and reliable export service.'],
                ['number' => '02', 'icon' => '↗', 'title' => 'Our Vision', 'text' => 'Become a trusted global sourcing partner, recognized for the freshness, care and consistency behind every shipment.'],
                ['number' => '03', 'icon' => '✳', 'title' => 'Our Purpose', 'text' => 'Bring trusted producers and overseas buyers together, making Bangladesh’s agricultural products easier to source.'],
                ['number' => '04', 'icon' => '✓', 'title' => 'Our Promise', 'text' => 'Every order receives clear communication, careful preparation and dependable coordination from selection through delivery.'],
            ] as $principle)
                <article class="foundation-card" data-reveal>
                    <div class="foundation-card__header">
                        <span class="foundation-card__icon" aria-hidden="true">{{ $principle['icon'] }}</span>
                        <span class="foundation-card__number" aria-hidden="true">{{ $principle['number'] }}</span>
                    </div>
                    <h3>{{ $principle['title'] }}</h3>
                    <p>{{ $principle['text'] }}</p>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section class="section-shell">
    <div class="container-shell">
        <x-section-heading
            eyebrow="Why Choose Us"
            title="A thoughtful partner for your sourcing needs"
            description="We bring Bangladesh-based sourcing, buyer-led preparation and clear order coordination together."
            center
        />
        <div class="value-grid">
            @foreach([
                ['icon' => '✳', 'title' => 'Trusted Sourcing', 'text' => 'We work with farmers and suppliers to coordinate product selection for each order.'],
                ['icon' => '✓', 'title' => 'Buyer-led Specifications', 'text' => 'Product and preparation details are discussed around your requirements.'],
                ['icon' => '⇄', 'title' => 'Clear Coordination', 'text' => 'We coordinate preparation, packaging and shipment requirements with buyers.'],
                ['icon' => '↗', 'title' => 'Reliable Supply', 'text' => 'We work to keep communication and order coordination clear from planning through delivery.'],
            ] as $reason)
                <article class="value-card" data-reveal>
                    <span class="value-card__icon" aria-hidden="true">{{ $reason['icon'] }}</span>
                    <h3>{{ $reason['title'] }}</h3>
                    <p>{{ $reason['text'] }}</p>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section class="section-shell">
    <div class="container-shell">
        <x-section-heading eyebrow="What guides us" title="Our Values" description="The principles behind the way we source, prepare and deliver." center />
        <div class="trust-strip__grid about-values__grid" role="list">
            @foreach([
                ['icon' => '✳', 'title' => 'Quality Products', 'text' => 'Thoughtful selection and careful handling.'],
                ['icon' => '⇄', 'title' => 'Trusted Partners', 'text' => 'Strong relationships built on clear communication.'],
                ['icon' => '◎', 'title' => 'Market Focus', 'text' => 'Serving diaspora markets with care.'],
                ['icon' => '♧', 'title' => 'Respect for Farmers', 'text' => 'Fair, clear relationships with the people behind every harvest.'],
                ['icon' => '↗', 'title' => 'Reliable Supply', 'text' => 'Consistent coordination.'],
            ] as $value)
                <article class="trust-item" role="listitem" data-reveal>
                    <span class="trust-item__icon" aria-hidden="true">{{ $value['icon'] }}</span>
                    <span>
                        <strong>{{ $value['title'] }}</strong>
                        <small>{{ $value['text'] }}</small>
                    </span>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section class="section-shell section-shell--tint">
    <div class="container-shell packaging-layout">
        <div>
            <p class="eyebrow">Our Commitment to Quality</p>
            <h2>Careful preparation, shaped around your order.</h2>
            <p class="prose-copy">We discuss product, grade, preparation, packaging and shipment requirements with buyers so each order is planned against its agreed specifications.</p>
        </div>
        <ul class="check-list">
            <li>Product selection aligned with buyer specifications</li>
            <li>Careful handling and preparation planned for the product</li>
            <li>Packaging and destination requirements reviewed together</li>
            <li>Export documentation and shipment details coordinated per order</li>
        </ul>
    </div>
</section>

<x-export-routes />
@endsection
