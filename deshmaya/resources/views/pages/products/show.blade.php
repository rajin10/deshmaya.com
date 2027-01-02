@extends('layouts.app')
@section('title', $product->seo_title ?: $product->name.' Exporter from Bangladesh')
@section('description', $product->seo_description ?: $product->short_description ?: "Fresh {$product->name} prepared for export buyers.")
@push('head')
    @php
        $productImages = $product->getMedia('featured')->merge($product->getMedia('gallery'))
            ->map(fn ($media) => $product->getMediaUrlIfAvailable($media))
            ->filter()
            ->map(fn (string $url) => ['url' => $url, 'alt' => $product->name])
            ->values();
        $productSchema = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $product->name,
            'sku' => $product->sku,
            'description' => $product->seo_description ?: $product->short_description,
            'category' => $product->category?->name,
            'image' => $productImages->pluck('url')->all() ?: null,
            'brand' => [
                '@type' => 'Brand',
                'name' => setting('general.site_name', 'Desh Maya'),
            ],
            'url' => route('products.show', $product->slug),
            'countryOfOrigin' => 'BD',
            // Offers nai: price quote-based, season onujayi bodlay.
            // Fake price schema te bosano jabe na (V203 SEO held).
        ], fn ($value) => $value !== null && $value !== '');
        $months = [
            1 => 'January',
            2 => 'February',
            3 => 'March',
            4 => 'April',
            5 => 'May',
            6 => 'June',
            7 => 'July',
            8 => 'August',
            9 => 'September',
            10 => 'October',
            11 => 'November',
            12 => 'December',
        ];
        $packagingOptions = $product->packaging_options ?: [];
        $seasonMonths = filled($product->season_months)
            ? array_map('intval', $product->season_months)
            : [];
        $isInSeason = $seasonMonths !== [] && in_array($currentMonth, $seasonMonths, true);
        $categoryTags = collect([$product->category?->parent, $product->category])
            ->filter()
            ->unique('id')
            ->values();
        $socialIcons = ['facebook' => 'f', 'instagram' => '◎', 'x' => 'X', 'linkedin' => 'in'];
        $socialLabels = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X', 'linkedin' => 'LinkedIn'];
        $socialNetworks = collect(['facebook', 'instagram', 'x', 'linkedin'])
            ->map(fn (string $network) => [
                'name' => $network,
                'label' => $socialLabels[$network],
                'icon' => $socialIcons[$network],
                'url' => setting("social.$network"),
            ])
            ->filter(fn (array $network) => filled($network['url']));
    @endphp
    <script type="application/ld+json">@json($productSchema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)</script>
@endpush
@section('content')
<section class="section-shell section-shell--compact product-page">
    <div class="container-shell">
        <div class="product-showcase">
            <div class="product-detail__visual" @if($productImages->isNotEmpty()) x-data="{ images: @js($productImages), activeImage: @js($productImages->first()['url']) }" @endif>
                @if($productImages->isNotEmpty())
                    <div class="product-detail__main-image-wrap">
                        <img class="product-detail__main-image" src="{{ $productImages->first()['url'] }}" :src="activeImage" alt="{{ $product->name }} from Bangladesh" width="1200" height="900" fetchpriority="high" decoding="async">
                        <a class="product-detail__zoom" :href="activeImage" target="_blank" rel="noopener noreferrer" aria-label="Open full-size {{ $product->name }} image">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5M10.8 7.5v6.6M7.5 10.8h6.6"></path></svg>
                        </a>
                    </div>
                    @if($productImages->count() > 1)
                        <div class="product-gallery" aria-label="{{ $product->name }} image gallery">
                            @foreach($productImages as $image)
                                <button
                                    class="product-gallery__thumb"
                                    type="button"
                                    aria-label="Show {{ $product->name }} image {{ $loop->iteration }}"
                                    :aria-pressed="activeImage === @js($image['url'])"
                                    @click="activeImage = @js($image['url'])"
                                >
                                    <img src="{{ $image['url'] }}" alt="" width="160" height="160" loading="lazy" decoding="async">
                                </button>
                            @endforeach
                        </div>
                    @endif
                @else
                    <div class="product-detail__main-image-wrap">
                        <x-picture class="product-detail__main-image" :src="'/images/products/'.$product->slug.'.jpg'" :alt="$product->name" :eager="true" />
                    </div>
                @endif
            </div>

            <div class="product-detail__copy">
                <nav class="breadcrumbs product-detail__breadcrumbs" aria-label="Breadcrumb">
                    <a href="{{ route('home') }}">Home</a><span aria-hidden="true">/</span>
                    @if($product->category)
                        <a href="{{ route('products.category', $product->category->slug) }}">{{ $product->category->name }}</a><span aria-hidden="true">/</span>
                    @endif
                    <span aria-current="page">{{ $product->name }}</span>
                </nav>
                <h1>{{ $product->name }}</h1>
                <div class="product-detail__description">
                    @if(filled($product->short_description))
                        <p>{{ $product->short_description }}</p>
                    @else
                        <p>Fresh {{ $product->name }} from Bangladesh, selected and prepared to your specification.</p>
                    @endif
                    @if(filled($product->description))
                        <p>{{ $product->description }}</p>
                    @else
                        <p>Availability, grading and packing are confirmed per order — send us your quantity and destination for a quotation.</p>
                    @endif
                </div>

                <section class="packaging-options" aria-labelledby="packaging-options-title">
                    <div class="packaging-options__heading">
                        <h2 id="packaging-options-title">Packaging Options</h2>
                        @if($packagingOptions !== [])<span>Dimensions (cm)</span>@endif
                    </div>
                    @if($packagingOptions === [])
                        <p>Packing is arranged to suit the product, journey and your requirements, and is confirmed with you before an order is agreed.</p>
                    @endif
                    @foreach($packagingOptions as $option)
                        <div class="packaging-option">
                            <span class="packaging-option__text">
                                <strong>{{ $option['name'] ?? 'Export packing' }}</strong>
                                @if(filled($option['dimensions'] ?? null))
                                    <span>{{ $option['dimensions'] }}</span>
                                @endif
                            </span>
                        </div>
                    @endforeach
                </section>

                @if(filled($product->sku))<p class="product-detail__sku"><strong>SKU:</strong> {{ $product->sku }}</p>@endif
                @if($product->category)
                    <p class="product-detail__category-line">
                        <strong>Category:</strong>
                        <a href="{{ route('products.category', $product->category->slug) }}">{{ $product->category->name }}</a>
                    </p>
                @endif

                @if(filled($product->supplier_guide_title) && filled($product->supplier_guide_url))
                    <a class="supplier-guide" href="{{ $product->supplier_guide_url }}" target="_blank" rel="noopener noreferrer">
                        <span class="supplier-guide__label">Supplier Guide</span>
                        <strong>{{ $product->supplier_guide_title }} <span aria-hidden="true">→</span></strong>
                    </a>
                @endif

                <div class="product-tags" aria-label="Product categories and season">
                    @foreach($categoryTags as $tag)
                        @if($tag->parent_id)
                            <a href="{{ route('products.category', $tag->slug) }}">{{ $tag->name }}</a>
                        @else
                            <span>{{ $tag->name }}</span>
                        @endif
                    @endforeach
                    @if($isInSeason)
                        <span>In Season Now</span>
                    @endif
                </div>

                @if($socialNetworks->isNotEmpty())
                    <div class="product-follow">
                        <span>Follow us</span>
                        <div class="product-follow__links">
                            @foreach($socialNetworks as $network)
                                <a href="{{ $network['url'] }}" data-network="{{ $network['name'] }}" target="_blank" rel="noopener noreferrer" aria-label="Follow Desh Maya on {{ $network['label'] }}" title="{{ $network['label'] }}">
                                    <span aria-hidden="true">{{ $network['icon'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif

            </div>

            <aside class="product-quote-card" aria-labelledby="product-quote-title">
                <x-quote-success-modal />
                @if (session('status'))
                    <p role="status" class="form-alert form-alert--success">{{ session('status') }}</p>
                @endif
                <p class="product-quote-card__eyebrow">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7.5 12 3l8 4.5v9L12 21l-8-4.5zM4 7.5l8 4.5 8-4.5M12 12v9"></path></svg>
                    Buyer inquiry
                </p>
                <h2 id="product-quote-title">Get a tailored quote</h2>
                <p class="product-quote-card__intro">Tell us what you need. Our export team will follow up with availability and packing details.</p>

                <div class="product-quote-card__product">
                    <span>Selected product</span>
                    <strong>{{ $product->name }}</strong>
                </div>

                <form method="POST" action="{{ route('request-quote.submit') }}" class="product-quote-form">
                    @csrf
                    <div class="honeypot-field" aria-hidden="true">
                        <label for="product-quote-website">Leave this field empty</label>
                        <input id="product-quote-website" type="text" name="website" tabindex="-1" autocomplete="off">
                    </div>
                    <input type="hidden" name="product_id" value="{{ $product->id }}">

                    <div class="form-field">
                        <label for="product-quote-name">Full name <span aria-hidden="true">*</span></label>
                        <input id="product-quote-name" name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name" placeholder="Your full name" @error('name') aria-invalid="true" aria-describedby="product-quote-name-error" @enderror>
                        @error('name')<p class="field-error" id="product-quote-name-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="form-field">
                        <label for="product-quote-email">Work email <span aria-hidden="true">*</span></label>
                        <input id="product-quote-email" type="email" name="email" value="{{ old('email') }}" required maxlength="254" autocomplete="email" placeholder="you@company.com" @error('email') aria-invalid="true" aria-describedby="product-quote-email-error" @enderror>
                        @error('email')<p class="field-error" id="product-quote-email-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="form-field">
                        <label for="product-quote-country">Destination country <span aria-hidden="true">*</span></label>
                        <input id="product-quote-country" name="country" value="{{ old('country') }}" required maxlength="100" autocomplete="country-name" placeholder="Where should we ship?" @error('country') aria-invalid="true" aria-describedby="product-quote-country-error" @enderror>
                        @error('country')<p class="field-error" id="product-quote-country-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="product-quote-form__quantity">
                        <div class="form-field">
                            <label for="product-quote-quantity">Quantity <span aria-hidden="true">*</span></label>
                            <input id="product-quote-quantity" type="number" name="quantity" value="{{ old('quantity') }}" min="0.001" step="0.001" required placeholder="e.g. 500" @error('quantity') aria-invalid="true" aria-describedby="product-quote-quantity-error" @enderror>
                            @error('quantity')<p class="field-error" id="product-quote-quantity-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="form-field">
                            <label for="product-quote-unit">Unit <span aria-hidden="true">*</span></label>
                            <select id="product-quote-unit" name="unit" required @error('unit') aria-invalid="true" aria-describedby="product-quote-unit-error" @enderror>
                                @foreach (['kg' => 'Kilograms', 'tonnes' => 'Tonnes', 'cartons' => 'Cartons', 'containers' => 'Containers'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('unit', 'kg') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('unit')<p class="field-error" id="product-quote-unit-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    @error('product_id')<p class="field-error" id="product-quote-product-error">{{ $message }}</p>@enderror
                    <div class="product-quote-form__submit">
                        <button type="submit" class="button button--primary button--wide">Request a quote <span aria-hidden="true">→</span></button>
                        <p>Tell us the quantity you need — we will confirm availability, packing and price for your destination. We use your details only to prepare your quotation.</p>
                    </div>
                </form>
            </aside>
        </div>
    </div>
</section>

@if($seasonMonths !== [])
<section class="season-calendar-section" aria-labelledby="season-calendar-title">
    <div class="container-shell">
        <div class="season-calendar__heading">
            <div>
                <p class="eyebrow">Season Calendar</p>
                <h2 id="season-calendar-title">{{ $product->name }}</h2>
            </div>
            <div class="season-calendar__legend" aria-label="Season calendar legend">
                <span><i class="is-available"></i>In season</span>
                <span><i></i>Out of season</span>
                <span><i class="is-current"></i>Current month</span>
            </div>
        </div>
        <ol class="season-months">
            @foreach($months as $monthNumber => $monthName)
                @php($available = in_array($monthNumber, $seasonMonths, true))
                <li class="season-month{{ $available ? ' is-available' : '' }}{{ $monthNumber === $currentMonth ? ' is-current' : '' }}" aria-label="{{ $monthName }}: {{ $available ? 'fresh' : 'out of season' }}">
                    <span class="season-month__name">{{ substr($monthName, 0, 3) }}</span>
                    <span class="season-month__dot" aria-hidden="true"></span>
                    <span class="season-month__status">{{ $available ? 'Fresh' : 'Off season' }}</span>
                </li>
            @endforeach
        </ol>
    </div>
</section>
@else
<section class="section-shell section-shell--compact"><div class="container-shell"><p>Availability is seasonal. Contact us for current availability of {{ $product->name }}.</p></div></section>
@endif

@if($relatedProducts->isNotEmpty())
    <section class="section-shell related-products-section">
        <div class="container-shell">
            <div class="related-products-heading">
                <div>
                    <p class="eyebrow">From the same category</p>
                    <h2>More {{ $product->category?->name ?? 'Fresh Produce' }}</h2>
                </div>
                @if($product->category)
                    <a class="text-link" href="{{ route('products.category', $product->category->slug) }}">See the whole category <span aria-hidden="true">→</span></a>
                @endif
            </div>
            <div class="related-product-grid">
                @foreach($relatedProducts as $relatedProduct)
                    <a class="related-product" href="{{ route('products.show', $relatedProduct->slug) }}">
                        @if($relatedImage = $relatedProduct->getAvailableMediaUrl())
                            <img src="{{ $relatedImage }}" alt="{{ $relatedProduct->name }}" loading="lazy" decoding="async">
                        @else
                            <x-picture :src="'/images/products/'.$relatedProduct->slug.'.jpg'" :alt="$relatedProduct->name" />
                        @endif
                        <span>{{ $relatedProduct->name }}</span>
                    </a>
                @endforeach
            </div>
        </div>
    </section>
@endif
@endsection
