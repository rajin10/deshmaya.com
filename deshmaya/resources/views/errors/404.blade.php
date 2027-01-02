@extends('layouts.app')
@section('title', 'Page not found')
@section('description', 'The page you are looking for may have moved. Browse Desh Maya fresh produce exports from Bangladesh or contact our export team.')
@section('robots', 'noindex, follow')
@section('content')
    <section class="section-shell">
        <div class="container-shell">
            <x-section-heading eyebrow="404 error" title="Page not found" description="The page may have moved, or the link may be incorrect." :level="1" />
            <div class="text-center">
                <a class="button button--primary" href="{{ route('home') }}">Return to home</a>
                <a class="button" href="{{ route('products.index') }}">Browse products</a>
                <a class="button" href="{{ route('request-quote') }}">Request a Quote</a>
                <a class="button" href="{{ route('contact') }}">Contact us</a>
            </div>
        </div>
    </section>
@endsection
