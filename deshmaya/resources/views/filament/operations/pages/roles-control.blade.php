<x-filament-panels::page><div class="dm-home">
<section class="dm-section"><div class="dm-live-head"><h3>Roles &amp; Control</h3></div>
<div class="dm-grid">@foreach ($roles as $role)
<article class="dm-card"><span class="dm-avatar" style="background:{{ $role['color'] }}">{{ $role['badge'] }}</span>
<h4>{{ $role['label'] }}</h4><p class="dm-note">Scope: {{ str_replace('_', ' ', $role['scope']) }} · {{ $role['members'] }} member(s)</p>
@if (! empty($role['flags']))<p>@foreach ($role['flags'] as $flag)<span class="dm-pill">{{ str_replace('_', ' ', $flag) }}</span> @endforeach</p>
@else<p class="dm-note">No sensitive release control.</p>@endif</article>@endforeach</div>
<p class="dm-note">Payment, salary, delete, export and user-management release stay Operation Manager only. Edit people in Employees; menu visibility in Dashboard Options.</p>
</section></div></x-filament-panels::page>
