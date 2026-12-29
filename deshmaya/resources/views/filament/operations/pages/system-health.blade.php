<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>System Health</h2></div>
<div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">System health checks</caption><thead><tr><th scope="col">Check</th><th scope="col">Status</th><th scope="col">Note</th></tr></thead><tbody>
@foreach ($checks as $check)<tr><td data-label="Check">{{ $check['label'] }}</td>
<td data-label="Status"><span class="dm-pill {{ $check['ok'] ? 'dm-pill-approved' : 'dm-pill-blocked' }}">{{ $check['ok'] ? 'OK' : 'Attention' }}</span></td>
<td data-label="Note">{{ $check['note'] }}</td></tr>@endforeach</tbody></table></div>
<p class="dm-note">No secrets are shown here. Missing tables mean the deploy migration has not run yet.</p>
</section></div></x-filament-panels::page>
