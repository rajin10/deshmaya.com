<x-filament-panels::page><div class="dm-home">
<section class="dm-section"><div class="dm-live-head"><h3>System Health</h3></div>
<div class="dm-table-wrap"><table class="dm-table"><thead><tr><th>Check</th><th>Status</th><th>Note</th></tr></thead><tbody>
@foreach ($checks as $check)<tr><td>{{ $check['label'] }}</td>
<td><span class="dm-pill {{ $check['ok'] ? 'dm-pill-approved' : 'dm-pill-blocked' }}">{{ $check['ok'] ? 'OK' : 'Attention' }}</span></td>
<td>{{ $check['note'] }}</td></tr>@endforeach</tbody></table></div>
<p class="dm-note">No secrets are shown here. Missing tables mean the deploy migration has not run yet.</p>
</section></div></x-filament-panels::page>
