<x-filament-panels::page><div class="dm-home">
<section class="dm-section"><div class="dm-live-head"><h3>Audit Log</h3>
<a class="dm-btn" href="{{ route('exports.download', 'audit_log') }}">Export CSV</a></div>
<form method="GET" action="{{ url()->current() }}" class="dm-form-inline">
<input name="action" value="{{ $actionFilter }}" placeholder="Action contains…" class="dm-input">
<select name="actor" class="dm-input"><option value="">All actors</option>
@foreach ($actors as $actor)<option value="{{ $actor['id'] }}" @selected((string) $actor['id'] === $actorFilter)>{{ $actor['name'] }}</option>@endforeach</select>
<input type="date" name="date" value="{{ $dateFilter }}" class="dm-input">
<button type="submit" class="dm-btn dm-btn-primary">Filter</button></form>
@if (empty($rows))<div class="dm-empty">No audit entries match.</div>
@else<div class="dm-table-wrap"><table class="dm-table">
<thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Subject</th><th>Reason</th><th>IP</th></tr></thead><tbody>
@foreach ($rows as $row)<tr><td>{{ $row['at'] }}</td><td>{{ $row['actor'] }}</td>
<td><span class="dm-pill">{{ $row['action'] }}</span></td><td>{{ $row['subject'] }}</td>
<td>{{ $row['reason'] ?? '—' }}</td><td>{{ $row['ip'] ?? '—' }}</td></tr>@endforeach
</tbody></table></div>@endif
<p class="dm-note">Append-only: entries cannot be edited or deleted from the dashboard.</p>
</section></div></x-filament-panels::page>
