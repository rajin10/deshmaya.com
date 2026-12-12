@extends('layouts.app')
@section('title', 'Agricultural Export Process from Bangladesh')
@section('description', 'Explore the stages of agricultural exports from Bangladesh, from sourcing and product checks to packaging, documentation and shipment.')
@section('content')
<x-page-banner title="How We Export" subtitle="From farm to global market." tone="shipping" image="/images/banners/how-we-export.jpg" />

<section class="section-shell">
    <div class="container-shell">
        <x-section-heading eyebrow="Export process from Bangladesh" title="From farm to global market" description="A seven-stage process outline for agricultural exports, ready to be updated with Deshmaya's confirmed workflow." center />
        <p class="process-placeholder-notice" role="note">
            <strong>Placeholder content:</strong> The steps, quality checkpoints and photo slots below are illustrative. Confirm them with Deshmaya's operations team before treating them as the actual export process.
        </p>
        <ol class="process-grid">
            @foreach([
                ['number' => '01', 'icon' => '⌂', 'title' => 'Sourcing', 'text' => 'Placeholder: describe how product, supplier and availability are confirmed.', 'check' => 'Placeholder: add supplier, origin and availability checks.'],
                ['number' => '02', 'icon' => '◎', 'title' => 'Quality Inspection', 'text' => 'Placeholder: describe the agreed inspection process for the product.', 'check' => 'Placeholder: add actual sampling, inspection criteria and acceptance limits.'],
                ['number' => '03', 'icon' => '↕', 'title' => 'Sorting & Grading', 'text' => 'Placeholder: explain how product is selected and prepared to specification.', 'check' => 'Placeholder: confirm size, grade and defect tolerances.'],
                ['number' => '04', 'icon' => '▣', 'title' => 'Packaging', 'text' => 'Placeholder: outline packaging and labeling choices for each order.', 'check' => 'Placeholder: add buyer-approved packing, label and weight checks.'],
                ['number' => '05', 'icon' => '▤', 'title' => 'Documentation', 'text' => 'Placeholder: describe how order and destination paperwork is confirmed.', 'check' => 'Placeholder: verify documents for the product, buyer and destination.'],
                ['number' => '06', 'icon' => '▱', 'title' => 'Shipment', 'text' => 'Placeholder: explain booking, dispatch and shipment updates.', 'check' => 'Placeholder: add handling, transport and temperature checks where applicable.'],
                ['number' => '07', 'icon' => '↗', 'title' => 'Delivery', 'text' => 'Placeholder: describe destination tracking and delivery handover.', 'check' => 'Placeholder: add arrival-condition and receipt confirmation steps.'],
            ] as $step)
                <li class="process-card" data-reveal>
                    <div class="process-card__visual picture-placeholder" role="img" aria-label="Photo placeholder for {{ $step['title'] }}">
                        <span class="process-card__visual-icon" aria-hidden="true">{{ $step['icon'] }}</span>
                        <span class="process-card__visual-label">Photo placeholder</span>
                        <span class="process-card__number">{{ $step['number'] }}</span>
                    </div>
                    <div class="process-card__body">
                        <h3>{{ $step['title'] }}</h3>
                        <p class="process-card__summary">{{ $step['text'] }}</p>
                        <div class="process-card__checkpoint">
                            <strong>Quality checkpoint placeholder</strong>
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
            description="Placeholder document groups. Actual paperwork depends on the product, buyer, route and destination requirements."
            center
        />
        <div class="export-document-grid">
            @foreach([
                ['title' => 'Product & Origin Records', 'text' => 'Placeholder: add verified product and origin records when applicable to the shipment.'],
                ['title' => 'Commercial & Packing Documents', 'text' => 'Placeholder: confirm invoice, packing details and buyer order information.'],
                ['title' => 'Quality & Compliance Records', 'text' => 'Placeholder: add product-specific certificates or inspection records only when verified and required.'],
                ['title' => 'Shipping & Destination Documents', 'text' => 'Placeholder: confirm transport and destination paperwork for the selected route.'],
            ] as $document)
                <article class="export-document-card" data-reveal>
                    <span class="export-document-card__icon" aria-hidden="true">▤</span>
                    <span class="export-document-card__label">Placeholder only</span>
                    <h3>{{ $document['title'] }}</h3>
                    <p>{{ $document['text'] }}</p>
                </article>
            @endforeach
        </div>
        <p class="export-document-notice">These slots are not a confirmed or exhaustive document list. Check the applicable requirements for every product and destination before shipment.</p>
    </div>
</section>

<section class="export-promise">
    <x-picture class="export-promise__image" src="/images/features/export-shipment.jpg" alt="Bangladesh export shipment" />
    <div class="export-promise__shade"></div>
    <div class="container-shell export-promise__content">
        <p class="eyebrow text-white/80">Your trust, our priority</p>
        <h2>Every shipment prepared with care.</h2>
        <p>From the first product discussion to final dispatch, our team keeps your requirements at the center of the process.</p>
        <a class="button button--light" href="{{ route('request-quote') }}">Start an Inquiry <span aria-hidden="true">→</span></a>
    </div>
</section>
@endsection
