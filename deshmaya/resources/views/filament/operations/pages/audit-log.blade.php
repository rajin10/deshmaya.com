<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>Audit Log</h2>
{{-- V116: date filter export eo jabe; actor/action filter export e nai — label e clear. --}}
<a class="dm-btn" href="{{ route('exports.download', array_filter(['type' => 'audit_log', 'from' => $dateFilter ?: null, 'to' => $dateFilter ?: null])) }}">Export CSV{{ $dateFilter ? ' ('.$dateFilter.')' : ' (this month)' }}</a></div>
@if ($actionFilter !== '' || $actorFilter !== '')<p class="dm-note">Export includes all actors/actions{{ $dateFilter ? ' for '.$dateFilter : ' this month' }} — actor/action filters apply to this list only.</p>@endif
<form method="GET" action="{{ url()->current() }}" class="dm-form-inline" aria-label="Audit filters">
<input name="action" value="{{ $actionFilter }}" placeholder="Action contains…" class="dm-input" aria-label="Action contains" maxlength="80">
<select name="actor" class="dm-input" aria-label="Actor"><option value="">All actors</option>
@foreach ($actors as $actor)<option value="{{ $actor['id'] }}" @selected((string) $actor['id'] === $actorFilter)>{{ $actor['name'] }}</option>@endforeach</select>
<input type="date" name="date" value="{{ $dateFilter }}" class="dm-input" aria-label="Date">
<button type="submit" class="dm-btn dm-btn-primary">Filter</button></form>
@if (($actorsTotal ?? 0) > 100)<p class="dm-note">Showing first 100 of {{ $actorsTotal }} actors (A–Z).</p>@endif
@if (empty($rows))<div class="dm-empty">No audit entries match.</div>
@else<div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">Audit log entries</caption>
<thead><tr><th scope="col">When</th><th scope="col">Actor</th><th scope="col">Action</th><th scope="col">Subject</th><th scope="col">Reason</th><th scope="col">IP</th></tr></thead><tbody>
@foreach ($rows as $row)<tr><td data-label="When">{{ $row['at'] }}</td><td data-label="Actor">{{ $row['actor'] }}</td>
<td data-label="Action"><span class="dm-pill">{{ $row['action'] }}</span></td><td data-label="Subject">{{ $row['subject'] }}</td>
<td data-label="Reason">{{ $row['reason'] ?? '—' }}</td><td data-label="IP">{{ $row['ip'] ?? '—' }}</td></tr>@endforeach
</tbody></table></div>@endif
<p class="dm-note">{{ $total }} entries · page {{ $page }} of {{ $lastPage }}. Append-only: entries cannot be edited or deleted.</p>
@if ($lastPage > 1)<nav class="dm-chip-row" aria-label="Audit pages">
@if ($page > 1)<a class="dm-chip" rel="prev" aria-label="Previous page, page {{ $page - 1 }} of {{ $lastPage }}" href="{{ request()->fullUrlWithQuery(['page' => $page - 1]) }}">← Prev</a>@endif
@if ($page < $lastPage)<a class="dm-chip" rel="next" aria-label="Next page, page {{ $page + 1 }} of {{ $lastPage }}" href="{{ request()->fullUrlWithQuery(['page' => $page + 1]) }}">Next →</a>@endif
</nav>@endif
</section></div></x-filament-panels::page>
