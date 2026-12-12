@extends('layouts.app')
@section('title', 'Source the Best of Bangladesh. Reliably With Confidence.')
@section('description', 'Quality fruits, vegetables and agricultural products, carefully sourced from trusted growers and prepared for reliable international supply.')
@section('content')
    <section class="section-shell home-produce-section" id="categories">
        <div class="container-shell">
            @if ($carouselProducts->isNotEmpty())
                <div class="produce-marquee" aria-label="Browse our produce">
                    <div class="produce-marquee__controls" aria-label="Product navigation">
                        <button class="produce-marquee__control" type="button" data-produce-direction="-1"
                            aria-label="Show previous products" disabled>
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                                <path d="m15 18-6-6 6-6" stroke="currentColor" stroke-width="2"
                                    stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </button>
                        <button class="produce-marquee__control" type="button" data-produce-direction="1"
                            aria-label="Show next products">
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                                <path d="m9 18 6-6-6-6" stroke="currentColor" stroke-width="2"
                                    stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </button>
                    </div>
                    <div class="produce-marquee__viewport" role="region"
                        aria-label="Browse produce; scroll horizontally or use the previous and next buttons"
                        tabindex="0">
                        <div class="produce-marquee__track"
                            style="--produce-marquee-duration: {{ max(22, $carouselProducts->count() * 4) }}s">
                            @for ($copy = 0; $copy < 2; $copy++)
                                <div class="produce-marquee__group"
                                    @if ($copy) aria-hidden="true" inert @endif>
                                    @foreach ($carouselProducts as $product)
                                        @php($productImage = $product->getAvailableMediaUrl() ?? $product->getFallbackImageUrl())
                                        <a class="produce-marquee__item" href="{{ route('products.show', $product->slug) }}">
                                            <span class="produce-marquee__media">
                                                @if ($productImage)
                                                    <img class="produce-marquee__image" src="{{ $productImage }}"
                                                        alt="{{ $product->name }}" loading="lazy" decoding="async"
                                                        data-produce-image>
                                                @else
                                                    <x-picture class="produce-marquee__image" :src="'/images/products/' . $product->slug . '.jpg'"
                                                        :alt="$product->name" data-produce-image />
                                                @endif
                                            </span>
                                            <span class="produce-marquee__name">{{ $product->name }}</span>
                                        </a>
                                    @endforeach
                                </div>
                            @endfor
                        </div>
                    </div>
                </div>
            @else
                <p class="empty-state">Our product collection is being prepared. Please check back soon.</p>
            @endif
        </div>
    </section>

    <section class="section-shell home-film" aria-labelledby="home-film-title">
        <div class="container-shell">
            <div class="home-film__intro">
                <p class="eyebrow" data-reveal>Source the Best of Bangladesh</p>
                <h1 id="home-film-title" data-reveal style="--reveal-delay:80ms">Reliably With Confidence</h1>
                <p class="home-film__copy" data-reveal style="--reveal-delay:140ms">
                    Quality fruits, vegetables and agricultural products, carefully sourced from trusted growers and prepared for reliable international supply.
                </p>
                @php($homeWhatsappNumber = preg_replace('/\D+/', '', (string) setting('contact.whatsapp', config('site-settings.groups.contact.values.whatsapp'))))
                <div class="home-film__actions" data-reveal style="--reveal-delay:200ms">
                    <a class="button button--primary home-film__action" href="{{ route('request-quote') }}">
                        Request a Quote <span aria-hidden="true">→</span>
                    </a>
                    @if($homeWhatsappNumber !== '')
                        <a class="button button--whatsapp home-film__action" href="https://wa.me/{{ $homeWhatsappNumber }}"
                            target="_blank" rel="noopener noreferrer">
                            Chat on WhatsApp <span aria-hidden="true">↗</span>
                        </a>
                    @endif
                </div>
            </div>
            <figure class="home-film__media">
                <video class="home-film__video" autoplay muted loop playsinline preload="auto"
                    aria-label="Fresh vegetables arranged in a basket">
                    <source src="{{ asset('videos/homepage.mp4') }}" type="video/mp4">
                    Your browser does not support HTML video.
                </video>
                <figcaption class="home-film__caption">
                    <span>Farm-fresh vegetables</span>
                    <span>Fresh from Bangladesh</span>
                </figcaption>
            </figure>
        </div>
    </section>

    <section class="trust-strip" aria-label="Our commitments">
        <div class="container-shell trust-strip__grid">
            @foreach ([['icon' => '✓', 'title' => 'Quality Assured', 'text' => 'Careful selection'], ['icon' => '◇', 'title' => 'Export Grade', 'text' => 'Buyer-ready produce'], ['icon' => '↗', 'title' => 'Reliable Supply', 'text' => 'Consistent coordination'], ['icon' => '◎', 'title' => 'Global Delivery', 'text' => 'International logistics']] as $item)
                <div class="trust-item">
                    <span class="trust-item__icon" aria-hidden="true">{{ $item['icon'] }}</span>
                    <span><strong>{{ $item['title'] }}</strong><small>{{ $item['text'] }}</small></span>
                </div>
            @endforeach
        </div>
    </section>

    <section class="benefits-band" aria-labelledby="benefits-band-title">
        <div class="container-shell">
            <p class="eyebrow benefits-band__eyebrow">Our export journey</p>
            <h2 class="benefits-band__title" id="benefits-band-title">From the field to shipping</h2>
            <div class="benefit-grid" role="list">
                @foreach ([['icon' => 'harvest', 'title' => 'Harvest', 'text' => 'Picked at the right stage'], ['icon' => 'quality', 'title' => 'Quality check', 'text' => 'Checked against order requirements'], ['icon' => 'packaging', 'title' => 'Packaging', 'text' => 'Prepared to buyer specifications'], ['icon' => 'cold-chain', 'title' => 'Cold chain', 'text' => 'Temperature managed to protect freshness'], ['icon' => 'shipping', 'title' => 'Shipping', 'text' => 'Coordinated from order to delivery']] as $benefit)
                    <article class="benefit-card" role="listitem">
                        <span class="benefit-card__icon" aria-hidden="true">
                            @switch($benefit['icon'])
                                @case('harvest')
                                    <svg viewBox="0 0 48 48" fill="none">
                                        <path d="M24 37V18m0 8c0-8-5-13-13-13 0 8 5 13 13 13Zm0-4c0-7 5-12 13-12 0 8-5 12-13 12Z" />
                                        <path d="M16 38h16" />
                                    </svg>
                                    @break
                                @case('quality')
                                    <svg viewBox="0 0 48 48" fill="none">
                                        <path d="m24 7 15 6v11c0 9-6 14-15 18-9-4-15-9-15-18V13l15-6Z" />
                                        <path d="m17 24 5 5 10-11" />
                                    </svg>
                                    @break
                                @case('packaging')
                                    <svg viewBox="0 0 48 48" fill="none">
                                        <path d="m8 16 16-9 16 9v20l-16 8-16-8V16Z" />
                                        <path d="m8 16 16 9 16-9M24 25v19M16 11l16 9" />
                                    </svg>
                                    @break
                                @case('cold-chain')
                                    <svg viewBox="0 0 48 48" fill="none">
                                        <path d="M24 6v36M8.4 15l31.2 18M8.4 33l31.2-18M20 9l4 4 4-4M20 39l4-4 4 4M10 21l5 1-1-5m24 15-5-1 1 5m-24 0 5-1-1 5m24-15-5 1 1-5" />
                                    </svg>
                                    @break
                                @case('shipping')
                                    <svg viewBox="0 0 48 48" fill="none">
                                        <path d="M7 14h22v21H7zM29 21h7l6 7v7H29z" />
                                        <path d="M12 35a4 4 0 1 0 8 0m13 0a4 4 0 1 0 8 0M33 21v7h9M12 20h12M12 26h8" />
                                    </svg>
                                    @break
                            @endswitch
                        </span>
                        <h3>{{ $benefit['title'] }}</h3>
                        <p>{{ $benefit['text'] }}</p>
                    </article>
                @endforeach
            </div>
        </div>
    </section>

    <section class="section-shell">
        <div class="container-shell split-feature split-feature--reverse">
            <div class="split-feature__copy">
                <p class="eyebrow">A clear, careful journey</p>
                <h2>Our Export Process</h2>
                <p>Every order is coordinated from product selection and quality checks through packing, documentation and
                    delivery.</p>
                <a class="button button--primary" href="{{ route('how-we-export') }}">Learn More <span
                        aria-hidden="true">→</span></a>
            </div>
            <x-picture class="split-feature__image" src="/images/features/home-shipment.jpg"
                alt="Export-ready produce shipment" sizes="(min-width: 1024px) 50vw, 100vw" />
        </div>
    </section>

    <x-export-routes />

@endsection
