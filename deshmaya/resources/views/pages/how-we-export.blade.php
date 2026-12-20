@extends('layouts.app')
@section('title', 'Agricultural Export Process from Bangladesh')
@section('description', 'Explore the stages of agricultural exports from Bangladesh, from sourcing and product checks to packaging, documentation and shipment.')
@section('content')
<section class="section-shell process-intro">
    <div class="container-shell">
        <x-section-heading eyebrow="Our export process" title="From Bangladesh to your market" description="Seven coordinated stages take your order from trusted sourcing to final delivery, tailored to your product, quantity and destination." center />
        <ol class="process-grid">
            @foreach([
                ['number' => '01', 'icon' => '⌂', 'title' => 'Sourcing', 'text' => 'We source from trusted farmers, growers and producers across Bangladesh, matched to your product, volume and season. Before we commit, we confirm availability, origin and supplier readiness.', 'check' => 'Supplier, origin and harvest availability verified.'],
                ['number' => '02', 'icon' => '◎', 'title' => 'Quality Inspection', 'text' => 'Every lot is inspected at collection for freshness, appearance, moisture and damage before it moves forward. Anything that does not meet your agreed specification is set aside.', 'check' => 'Sampling done and lot accepted against agreed criteria.'],
                ['number' => '03', 'icon' => '↕', 'title' => 'Sorting & Grading', 'text' => 'Produce is sorted by size, colour, ripeness and quality grade to match your order specification. Handicraft and jute items are checked for finish, size and consistency.', 'check' => 'Grade, size and defect tolerance confirmed.'],
                ['number' => '04', 'icon' => '▣', 'title' => 'Packaging', 'text' => 'We pack in export-grade cartons, crates or bags suited to the product and the journey, with labelling as your market and buyer require. Good packaging protects quality in transit.', 'check' => 'Packing, labels and net weight checked against the order.'],
                ['number' => '05', 'icon' => '▤', 'title' => 'Documentation', 'text' => 'We prepare the export paperwork for your product and destination, from commercial invoice and packing list to product-specific certificates where required. Documents are cross-checked before dispatch to avoid delays at customs.', 'check' => 'All documents verified for product, buyer and destination.'],
                ['number' => '06', 'icon' => '▱', 'title' => 'Shipment', 'text' => 'We book air or sea freight depending on product shelf life and your timeline, coordinate dispatch to the port or airport, and keep you updated through the journey.', 'check' => 'Handling, transport and temperature requirements confirmed where applicable.'],
                ['number' => '07', 'icon' => '↗', 'title' => 'Delivery', 'text' => 'We track the consignment to its destination and support you through arrival and handover. After delivery, we confirm receipt and condition with you.', 'check' => 'Arrival condition and receipt confirmed.'],
            ] as $step)
                <li class="process-card" data-reveal>
                    <div class="process-card__visual picture-placeholder" role="img" aria-label="{{ $step['title'] }} stage in the export process">
                        <span class="process-card__visual-icon" aria-hidden="true">{{ $step['icon'] }}</span>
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

<section class="export-promise">
    <x-picture class="export-promise__image" src="/images/features/export-shipment.jpg" alt="Bangladesh export shipment" />
    <div class="export-promise__shade"></div>
    <div class="container-shell export-promise__content">
        <p class="eyebrow text-white/80">Your trust, our priority</p>
        <h2>Every shipment prepared with care.</h2>
        <p>Planning to import agricultural products from Bangladesh? Tell us your product, quantity and destination, and we will guide you through the export process.</p>
        <a class="button button--light" href="{{ route('request-quote') }}">Start an Inquiry <span aria-hidden="true">→</span></a>
    </div>
</section>
@endsection
