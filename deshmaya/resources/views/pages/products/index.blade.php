@extends('layouts.app')
{{-- V203 SEO: category page er nijer title/meta/H1, na hole
     /products er duplicate title Google e jeto. --}}
@section('title', $selectedCategoryModel ? $selectedCategoryModel->name.' Exporter from Bangladesh' : 'Fresh Produce Products for Export from Bangladesh')
@section('description', $selectedCategoryModel
    ? 'Export-grade '.$selectedCategoryModel->name.' sourced in Bangladesh by Desh Maya for importers, wholesalers and South Asian restaurants. Availability, grading and packing confirmed per order.'
    : 'Explore fresh fruits, vegetables and agricultural products sourced in Bangladesh for export.')
@section('content')
<section class="section-shell">
    <div class="container-shell">
        <div class="section-heading section-heading--center" data-reveal>
            <nav class="breadcrumbs" aria-label="Breadcrumb">
                <a href="{{ route('home') }}">Home</a><span aria-hidden="true">/</span>
                @if($selectedCategoryModel)
                    <a href="{{ route('products.index') }}">Products</a><span aria-hidden="true">/</span>
                    <span aria-current="page">{{ $selectedCategoryModel->name }}</span>
                @else
                    <span aria-current="page">Products</span>
                @endif
            </nav>
            <p class="eyebrow">From our sourcing network</p>
            <h1>{{ $selectedCategoryModel ? $selectedCategoryModel->name.' from Bangladesh' : 'Fresh from Bangladesh' }}</h1>
            <p class="section-heading__description">Our export range is listed below, with our confirmed fresh produce range first. Availability is seasonal — send us your product, quantity and destination and we will confirm current availability, grading and packing.</p>
        </div>
        @php($searchAction = $selectedCategory ? route('products.category', ['slug' => $selectedCategory]) : route('products.index'))
        <div class="product-catalog-tools">
            <form class="product-search" action="{{ $searchAction }}" method="GET" role="search">
                <label class="sr-only" for="product-search">Search products by name or details</label>
                <div class="product-search__field">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                        <circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="1.7" />
                        <path d="m16 16 4.2 4.2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
                    </svg>
                    <input id="product-search" type="search" name="q" value="{{ $searchQuery }}" maxlength="100" placeholder="Search products...">
                </div>
                <button class="button button--primary" type="submit">Search</button>
                @if($searchQuery !== null)
                    <a class="product-search__clear" href="{{ $searchAction }}">Clear</a>
                @endif
            </form>
            <p class="product-results-count" aria-live="polite">
                <strong>{{ $products->count() }}</strong>
                {{ $products->count() === 1 ? 'product' : 'products' }}
                {{ $searchQuery !== null ? 'found' : 'available' }}
                @if($searchQuery !== null) for “{{ $searchQuery }}” @endif
            </p>
        </div>
        <nav class="category-pills" aria-label="Filter products by category">
            <a @class(['category-pill', 'is-active' => ! $selectedCategory]) href="{{ route('products.index', $searchQuery !== null ? ['q' => $searchQuery] : []) }}" @if(! $selectedCategory) aria-current="page" @endif>All Products</a>
            @foreach($categories as $category)
                <a @class(['category-pill', 'is-active' => $selectedCategory === $category->slug])
                    href="{{ route('products.category', ['slug' => $category->slug, 'q' => $searchQuery]) }}"
                    @if($selectedCategory === $category->slug) aria-current="page" @endif>
                    {{ ['fruits' => 'Fresh Fruits', 'vegetables' => 'Fresh Vegetables'][$category->slug] ?? $category->name }}
                </a>
            @endforeach
        </nav>

        @if($products->isNotEmpty())
            <div
                class="product-catalog"
                x-data="{
                    quickView: null,
                    previousFocus: null,
                    openQuickView(product, event) {
                        this.previousFocus = event.currentTarget;
                        this.quickView = product;
                        document.body.classList.add('quick-view-open');
                        this.$nextTick(() => this.$refs.quickViewClose.focus());
                    },
                    closeQuickView() {
                        if (! this.quickView) return;
                        this.quickView = null;
                        document.body.classList.remove('quick-view-open');
                        this.$nextTick(() => this.previousFocus?.focus());
                    },
                    trapQuickViewFocus(event) {
                        if (event.key !== 'Tab') return;
                        const focusable = this.$refs.quickViewDialog.querySelectorAll('a[href], button:not([disabled])');
                        const first = focusable[0];
                        const last = focusable[focusable.length - 1];
                        if (event.shiftKey && document.activeElement === first) {
                            event.preventDefault();
                            last.focus();
                        } else if (! event.shiftKey && document.activeElement === last) {
                            event.preventDefault();
                            first.focus();
                        }
                    }
                }"
                @keydown.escape.window="closeQuickView()"
            >
                <div class="product-grid">
                    @foreach($products as $product)
                        <x-product-card :product="$product" :quick-view="true" />
                    @endforeach
                </div>

                <div
                    class="quick-view"
                    x-cloak
                    x-show="quickView"
                    x-transition.opacity.duration.200ms
                    @click.self="closeQuickView()"
                >
                    <section
                        class="quick-view__dialog"
                        x-ref="quickViewDialog"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="quick-view-title"
                        @keydown="trapQuickViewFocus($event)"
                    >
                        <button class="quick-view__close" type="button" aria-label="Close quick view" x-ref="quickViewClose" @click="closeQuickView()">×</button>
                        <div class="quick-view__visual">
                            <template x-if="quickView?.image">
                                <img class="quick-view__image" :src="quickView.image" :alt="quickView.name">
                            </template>
                            <template x-if="! quickView?.image">
                                <div class="picture-placeholder quick-view__placeholder" role="img" :aria-label="quickView?.name"></div>
                            </template>
                        </div>
                        <div class="quick-view__content">
                            <p class="eyebrow" x-text="quickView?.category"></p>
                            <h2 id="quick-view-title" x-text="quickView?.name"></h2>
                            <p class="quick-view__intro" x-show="quickView?.shortDescription" x-text="quickView?.shortDescription"></p>
                            <p class="quick-view__description" x-show="quickView?.description" x-text="quickView?.description"></p>
                            <section class="quick-view__specs" x-show="Object.keys(quickView?.specs ?? {}).length">
                                <h3>Product details</h3>
                                <dl>
                                    <template x-for="(value, label) in (quickView?.specs ?? {})" :key="label">
                                        <div>
                                            <dt x-text="label"></dt>
                                            <dd x-text="Array.isArray(value) ? value.join(', ') : value"></dd>
                                        </div>
                                    </template>
                                </dl>
                            </section>
                            <p class="quick-view__category">Category: <span x-text="quickView?.category"></span></p>
                            <div class="quick-view__actions">
                                <a class="quick-view__details-link" :href="quickView?.productUrl">View full details</a>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        @else
            <div class="empty-state empty-state--large">
                <span class="empty-state__icon" aria-hidden="true">✳</span>
                @if($searchQuery !== null)
                    <h2>No matching products found</h2>
                    <p>Try another search or clear the search to browse this collection.</p>
                    <a class="text-link" href="{{ $searchAction }}">Clear search <span aria-hidden="true">→</span></a>
                @else
                    <h2>{{ $selectedCategory ? 'More products coming soon' : 'Our collection is being prepared' }}</h2>
                    <p>Please contact our team to discuss your sourcing requirements.</p>
                    <a class="button button--primary" href="{{ route('contact') }}">Talk to our team</a>
                @endif
            </div>
        @endif
    </div>
</section>

<section class="cta-band">
    <div class="container-shell cta-band__inner">
        <div>
            <p class="eyebrow text-white/75">Sourcing something specific?</p>
            <h2>Tell us what your market needs.</h2>
        </div>
        <a class="button button--light" href="{{ route('request-quote') }}">Request a Quote <span aria-hidden="true">→</span></a>
    </div>
</section>
@endsection
