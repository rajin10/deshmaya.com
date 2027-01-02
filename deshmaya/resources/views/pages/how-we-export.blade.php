@extends('layouts.app')
@section('title', 'Agricultural Export Process from Bangladesh')
@section('description', 'Explore the stages of agricultural exports from Bangladesh, from sourcing and product checks to packaging, documentation and shipment.')
@section('content')
<section class="section-shell process-intro">
    <div class="container-shell">
        <h1 class="sr-only">Agricultural Export Process from Bangladesh</h1>
        <x-section-heading eyebrow="Our export process" title="From Bangladesh to your market" description="Seven coordinated stages take your order from trusted sourcing to final delivery, tailored to your product, quantity and destination." center />
        <ol class="process-grid">
            @foreach([
                ['number' => '01', 'title' => 'Sourcing', 'text' => 'We source from trusted farmers, growers and producers across Bangladesh, matched to your product, volume and season. Before we commit, we confirm availability, origin and supplier readiness.', 'check' => 'Supplier, origin and harvest availability verified.', 'image' => '/images/how-we-export/sourcing.jpg', 'image_alt' => 'Farmer holding freshly harvested root vegetables'],
                ['number' => '02', 'title' => 'Quality Inspection', 'text' => 'Every lot is inspected at collection for freshness, appearance, moisture and damage before it moves forward. Anything that does not meet your agreed specification is set aside.', 'check' => 'Sampling done and lot accepted against agreed criteria.', 'image' => '/images/how-we-export/quality-inspection.png', 'image_alt' => 'Desh Maya team inspecting and packing fresh mangoes'],
                ['number' => '03', 'title' => 'Sorting & Grading', 'text' => 'Produce is sorted by size, colour, ripeness and quality grade to match your order specification. Handicraft and jute items are checked for finish, size and consistency.', 'check' => 'Grade, size and defect tolerance confirmed.', 'image' => '/images/how-we-export/sorting-grading.png', 'image_alt' => 'Desh Maya worker sorting potatoes along a processing line'],
                ['number' => '04', 'title' => 'Packaging', 'text' => 'We pack in export-grade cartons, crates or bags suited to the product and the journey, with labelling as your market and buyer require. Good packaging protects quality in transit.', 'check' => 'Packing, labels and net weight checked against the order.', 'image' => '/images/how-we-export/packaging.png?v=e65d40d', 'image_alt' => 'Fresh vegetables packed in lined cardboard export cartons'],
                ['number' => '05', 'title' => 'Documentation', 'text' => 'We prepare the export paperwork for your product and destination, from commercial invoice and packing list to product-specific certificates where required. Documents are cross-checked before dispatch to avoid delays at customs.', 'check' => 'All documents verified for product, buyer and destination.', 'image' => '/images/how-we-export/documentation.jpg', 'image_alt' => 'Export documentation and customs paperwork prepared for shipment'],
                ['number' => '06', 'title' => 'Shipment', 'text' => 'We book air or sea freight depending on product shelf life and your timeline, coordinate dispatch to the port or airport, and keep you updated through the journey.', 'check' => 'Handling, transport and temperature requirements confirmed where applicable.', 'image' => '/images/how-we-export/shipment-card.jpg', 'image_alt' => 'Cartons prepared for export shipment at a warehouse', 'card_class' => 'process-card--shipment'],
                ['number' => '07', 'title' => 'Delivery', 'text' => 'We track the consignment to its destination and support you through arrival and handover. After delivery, we confirm receipt and condition with you.', 'check' => 'Arrival condition and receipt confirmed.', 'image' => '/images/how-we-export/delivery.jpg', 'image_alt' => 'Worker loading packed produce into a delivery truck'],
            ] as $step)
                <li @class(['process-card', 'process-card--shipment' => isset($step['card_class'])]) data-reveal>
                    <div class="process-card__visual">
                        <x-picture class="process-card__image" :src="$step['image']" :alt="$step['image_alt']" />
                        <span class="process-card__number">{{ $step['number'] }}</span>
                    </div>
                    <div class="process-card__body">
                        <h3>{{ $step['title'] }}</h3>
                        <p class="process-card__summary">{{ $step['text'] }}</p>
                        <div class="process-card__checkpoint">
                            <strong>Quality checkpoint</strong>
                            <p>{{ $step['check'] }}</p>
                        </div>
                    </div>
                </li>
            @endforeach
        </ol>
    </div>
</section>

<section class="section-shell section-shell--tint">
    <div class="container-shell">
        <x-section-heading
            eyebrow="Export documentation"
            title="Documents for each shipment"
            description="Required documents vary by product, buyer, route and destination. Here are the main groups we handle for each shipment."
            center
        />
        <div class="export-document-grid">
            @foreach([
                ['title' => 'Product & Origin Records', 'text' => 'Details of the product, its source and origin, prepared for the shipment and certificate of origin where required.'],
                ['title' => 'Commercial & Packing Documents', 'text' => 'Commercial invoice, packing list and order details matched to your purchase order.'],
                ['title' => 'Quality & Compliance Records', 'text' => 'Phytosanitary certificate and inspection records for agricultural products where required by the destination country.'],
                ['title' => 'Shipping & Destination Documents', 'text' => 'Airway bill or bill of lading and the customs paperwork needed for your selected route and destination.'],
            ] as $document)
                <article class="export-document-card" data-reveal>
                    <span class="export-document-card__icon" aria-hidden="true">▤</span>
                    <h3>{{ $document['title'] }}</h3>
                    <p>{{ $document['text'] }}</p>
                </article>
            @endforeach
        </div>
        <p class="export-document-notice">Document requirements differ by product and destination country. Contact our team and we will confirm exactly what your shipment needs.</p>
    </div>
</section>

{{-- V203 SEO: FAQ visible text ar FAQPage schema ek-i array theke,
     jeno duita kokhono mismatch na hoy. Sob answer site e already
     bola fact, notun claim nai. --}}
@php
    $faqs = [
        ['q' => 'How do I get a price for fresh produce from Bangladesh?',
         'a' => 'Send us your product, quantity and destination through the Request a Quote form. Prices are confirmed per order and season, together with current availability, grading and packing.'],
        ['q' => 'Which markets does Desh Maya export to?',
         'a' => 'We focus on the UK and Europe, Malaysia and Saudi Arabia, and welcome inquiries from other diaspora destinations. Route and documentation are confirmed for your destination before an order is agreed.'],
        ['q' => 'What documents are needed for a shipment?',
         'a' => 'Document requirements differ by product and destination country. Shipments typically involve commercial and packing documents, product and origin records, and a phytosanitary certificate for agricultural products where the destination requires one. We confirm exactly what your shipment needs before dispatch.'],
        ['q' => 'Do you ship by air or by sea?',
         'a' => 'We book air or sea freight depending on the product shelf life and your timeline, coordinate dispatch to the port or airport, and keep you updated through the journey.'],
        ['q' => 'How is the produce packed for export?',
         'a' => 'We pack in export-grade cartons, crates or bags suited to the product and the journey, with labelling as your market requires. Packing, labels and net weight are checked against the order before dispatch.'],
    ];
    $faqSchema = [
        '@context' => 'https://schema.org',
        '@type' => 'FAQPage',
        'mainEntity' => collect($faqs)->map(fn (array $faq): array => [
            '@type' => 'Question',
            'name' => $faq['q'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['a']],
        ])->all(),
    ];
@endphp
@push('head')
    <script type="application/ld+json">@json($faqSchema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)</script>
@endpush
<section class="section-shell">
    <div class="container-shell">
        <x-section-heading
            eyebrow="Buyer questions"
            title="Frequently asked questions"
            description="The questions importers ask us most before a first order."
            center
        />
        <div class="faq-list">
            @foreach($faqs as $faq)
                <details class="faq-item">
                    <summary>{{ $faq['q'] }}</summary>
                    <p>{{ $faq['a'] }}</p>
                </details>
            @endforeach
        </div>
        <p class="faq-more">Still deciding? <a class="text-link" href="{{ route('request-quote') }}">Request a Quote</a> or <a class="text-link" href="{{ route('products.index') }}">browse our products</a>.</p>
    </div>
</section>

<section class="export-promise">
    <x-picture class="export-promise__image" src="/images/how-we-export/export-journey.jpg" alt="Fresh produce stored in a temperature-controlled cold room" />
    <div class="export-promise__shade"></div>
    <div class="container-shell export-promise__content">
        <p class="eyebrow text-white/80">Your trust, our priority</p>
        <h2>Every shipment prepared with care.</h2>
        <p>Planning to import agricultural products from Bangladesh? Tell us your product, quantity and destination, and we will guide you through the export process.</p>
        <a class="button button--light" href="{{ route('request-quote') }}">Start an Inquiry <span aria-hidden="true">→</span></a>
    </div>
</section>
@endsection
