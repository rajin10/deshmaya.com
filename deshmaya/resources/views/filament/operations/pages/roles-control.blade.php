<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>Roles &amp; Control</h2></div>
<div class="dm-grid">@foreach ($roles as $role)
<article class="dm-card"><span class="dm-avatar" style="background:{{ $role['color'] }}">{{ $role['badge'] }}</span>
<h3>{{ $role['label'] }}</h3><p class="dm-note">Scope: {{ str_replace('_', ' ', $role['scope']) }} · {{ $role['members'] ?? '—' }} member(s)</p>
@if (! empty($role['flags']))<p>@foreach ($role['flags'] as $flag)<span class="dm-pill">{{ str_replace('_', ' ', $flag) }}</span> @endforeach</p>
@else<p class="dm-note">No sensitive release control.</p>@endif</article>@endforeach</div>
<p class="dm-note">Payment, salary, delete, export and user-management release stay Operation Manager only. Edit people in Employees; menu visibility in Dashboard Options.</p>
</section></div></x-filament-panels::page>
