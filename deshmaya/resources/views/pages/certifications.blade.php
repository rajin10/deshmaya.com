@extends('layouts.app')
@section('title', 'Licences & Certifications')
@section('description', 'Explore Desh Maya’s exporter registrations, trade licences and industry memberships.')
@section('content')

@php
$documents = [
    [
        'title' => 'Export Registration, EPB',
        'type' => 'Exporter registration',
        'authority' => 'Export Promotion Bureau, Government of Bangladesh',
        'description' => 'Official registration confirming the business’s exporter status and documenting its eligibility to participate in Bangladesh’s formal export trade.',
        'image' => 'epb.png',
        'width' => 200,
        'height' => 202,
    ],
    [
        'title' => 'Jute Trade Licence',
        'type' => 'Trade license',
        'authority' => 'Department of Jute, Government of Bangladesh',
        'description' => 'Government authorization for trading in jute and jute goods, documenting the registered business’s approved scope of commercial activity.',
        'image' => 'dept-of-jute.png',
        'width' => 330,
        'height' => 330,
    ],
    [
        'title' => 'Food Grain Trade Licence',
        'type' => 'Food grain license',
        'authority' => 'Directorate General of Food, Government of Bangladesh',
        'description' => 'Government authorization for food-grain trading, documenting the registered business’s approved commercial activity within Bangladesh’s regulated food supply chain.',
        'image' => 'dgfood.png',
        'width' => 354,
        'height' => 333,
    ],
    [
        'title' => 'BFVAPEA Membership',
        'type' => 'Industry membership',
        'authority' => 'Bangladesh Fruits, Vegetables & Allied Products Exporters’ Association',
        'description' => 'Professional association membership for exporters of fruits, vegetables and allied products, linking the registered business with its industry body.',
        'image' => 'bfvapea.png',
        'width' => 1224,
        'height' => 396,
    ],
    [
        'title' => 'Horticulture Export Registration',
        'type' => 'Exporter registration',
        'authority' => 'Government of Bangladesh',
        'description' => 'Government registration for horticultural-product exports, formally documenting the registered business’s official status within Bangladesh’s regulated produce export sector.',
        'image' => 'horticulture-export.png',
        'width' => 720,
        'height' => 715,
    ],
    [
        'title' => 'DCCI Membership',
        'type' => 'Chamber membership',
        'authority' => 'Dhaka Chamber of Commerce & Industry',
        'description' => 'Chamber membership recording the registered business’s affiliation with Dhaka’s business community, its professional network and wider commercial environment.',
        'image' => 'dcci.png',
        'width' => 1459,
        'height' => 348,
    ],
];
@endphp

<section class="certifications-hero">
    <div class="container-shell">
        <nav class="certifications-hero__breadcrumb" aria-label="Breadcrumb">
            <a href="{{ route('home') }}">Home</a>
            <span aria-hidden="true">/</span>
            <span aria-current="page">Certifications</span>
        </nav>
        <div class="certifications-hero__content">
            <p class="eyebrow">Quality &amp; Compliance</p>
            <h1>Licences &amp; Certifications</h1>
            <p>Our registrations, trade licences and industry memberships support our export operations. Document copies are available to confirmed buyers on request.</p>
        </div>
    </div>
</section>

<section class="certifications-documents">
    <div class="container-shell">
        <div class="certifications-documents__heading">
            <div>
                <p class="eyebrow">Certifying bodies</p>
                <h2>Registrations, Licences &amp; Memberships</h2>
                <p>The organizations and authorities behind Desh Maya’s registrations, licences and memberships.</p>
            </div>
        </div>

        <div class="credential-grid">
            @foreach($documents as $document)
                <article class="credential-card">
                    <div class="credential-card__preview">
                        <img
                            src="{{ asset('images/certifications/' . $document['image']) }}"
                            alt="{{ $document['authority'] }} logo"
                            width="{{ $document['width'] }}"
                            height="{{ $document['height'] }}"
                            loading="lazy"
                            decoding="async"
                        >
                    </div>
                    <div class="credential-card__body">
                        <p class="credential-card__type">{{ $document['type'] }}</p>
                        <h3>{{ $document['title'] }}</h3>
                        <p class="credential-card__authority"><span>Issuing authority</span>{{ $document['authority'] }}</p>
                        <p class="credential-card__description">{{ $document['description'] }}</p>
                    </div>
                </article>
            @endforeach
        </div>

        <p class="certifications-documents__notice">These registrations and memberships are issued in the registered name Desh Maya. Contact our team for further information.</p>
    </div>
</section>
@endsection
