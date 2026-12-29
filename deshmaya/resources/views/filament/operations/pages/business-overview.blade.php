<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>Business Overview</h2></div>
<div class="dm-grid">@foreach ($cards as $card)<article class="dm-card dm-kpi">
<span>{{ $card['label'] }}</span><strong class="dm-num">{{ $card['value'] ?? '—' }}</strong>
<p class="dm-note">{{ $card['note'] }}</p></article>@endforeach</div>
<h3>Product completeness gaps</h3><div class="dm-grid">@foreach ($gaps as $gap)
<article class="dm-card"><strong class="dm-num">{{ $gap['value'] ?? '—' }}</strong>
<p class="dm-note">{{ $gap['label'] }} — assign fixes from Work Intake with source assets.</p></article>@endforeach</div>
<p class="dm-note">Website: <a href="{{ url('/') }}" target="_blank" rel="noopener" aria-label="deshmaya.com website (opens in new tab)">deshmaya.com</a> ·
<a href="{{ route('products.index') }}">Products</a> · <a href="{{ route('request-quote') }}">Request a quote</a>.
Buyer/lead, content, social and shipment work is organised through Work Intake and Tasks so nothing is a dead menu.</p>
</section></div></x-filament-panels::page>
