@extends('layouts.app')
@section('title', 'Licenses & Certifications')
@section('description', 'View Deshmaya’s verified licenses, registrations and certifications. Document details will be published after verification.')
@section('content')

<section class="certifications-hero">
    <div class="container-shell">
        <nav class="certifications-hero__breadcrumb" aria-label="Breadcrumb">
            <a href="{{ route('home') }}">Home</a>
            <span aria-hidden="true">/</span>
            <span aria-current="page">Certifications</span>
        </nav>
        <div class="certifications-hero__content">
            <p class="eyebrow">Quality &amp; Compliance</p>
            <h1>Licenses &amp; Certifications</h1>
            <p>Deshmaya’s verified registrations and credentials will be listed here once the source documents are provided and checked.</p>
        </div>
    </div>
</section>

<section class="certifications-documents">
    <div class="container-shell">
        <div class="certifications-documents__heading">
            <div>
                <p class="eyebrow">Document library</p>
                <h2>Credential Documents</h2>
                <p>Original, verified documents will replace these clearly marked placeholders.</p>
            </div>
        </div>

        <div class="credential-grid">
            @foreach([
                ['title' => 'Business Registration', 'type' => 'Company record'],
                ['title' => 'Export License', 'type' => 'Trade document'],
                ['title' => 'Quality Certification', 'type' => 'Standard or membership'],
            ] as $index => $document)
                <article class="credential-card">
                    <div class="credential-card__preview" aria-label="Placeholder preview for {{ $document['title'] }}">
                        <span class="credential-card__badge">Placeholder only</span>
                        <div class="credential-card__sheet" aria-hidden="true">
                            <span class="credential-card__seal">
                                <svg viewBox="0 0 24 24" fill="none">
                                    <path d="M7 3.75h7l4 4v12.5H7a2 2 0 0 1-2-2v-12.5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" />
                                    <path d="M14 4v4h4M8.5 12h7M8.5 15h7M8.5 18h4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </span>
                            <span class="credential-card__sheet-line"></span>
                            <span class="credential-card__sheet-line credential-card__sheet-line--short"></span>
                        </div>
                    </div>
                    <div class="credential-card__body">
                        <p class="credential-card__type">Document slot {{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }} · {{ $document['type'] }}</p>
                        <h3>{{ $document['title'] }}</h3>
                        <p class="credential-card__status">Verified details to be added</p>
                        <dl>
                            <div><dt>Issuing authority</dt><dd>To be confirmed</dd></div>
                            <div><dt>Validity</dt><dd>To be confirmed</dd></div>
                        </dl>
                    </div>
                </article>
            @endforeach
        </div>

        <p class="certifications-documents__notice">These cards are design placeholders only. They do not represent issued or verified Deshmaya credentials.</p>
    </div>
</section>
@endsection
