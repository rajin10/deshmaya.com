<x-filament-panels::page><div class="dm-home">
<section class="dm-section"><div class="dm-live-head"><h3>SOP &amp; Asset Library</h3></div>
@if (session('control_status'))<p class="dm-note">{{ session('control_status') }}</p>@endif
@if (session('control_error'))<p class="dm-note dm-note-error">{{ session('control_error') }}</p>@endif

@if (empty($templates))<div class="dm-empty">No SOP templates yet.</div>
@else<div class="dm-grid">@foreach ($templates as $t)<article class="dm-card">
<strong>{{ $t['name'] }}</strong> @if($t['role'])<span class="dm-pill">{{ $t['role'] }}</span>@endif
@if($t['brief'])<p>{{ $t['brief'] }}</p>@endif
@if(!empty($t['checklist']))<p class="dm-note">Checklist: {{ implode(' · ', $t['checklist']) }}</p>@endif
@if(!empty($t['assets']))<p class="dm-note">Assets: {{ implode(' · ', $t['assets']) }}</p>@endif
</article>@endforeach</div>@endif
@if ($isManager)<h4>Create template</h4>
<form method="POST" action="{{ route('sop.templates.store') }}" class="dm-form">@csrf
<input name="name" required placeholder="Template name" class="dm-input">
<select name="role" class="dm-input"><option value="">Any role</option>
@foreach ($roleOptions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>
<textarea name="brief" placeholder="Brief" class="dm-textarea"></textarea>
<textarea name="checklist" placeholder="Checklist — one item per line" class="dm-textarea"></textarea>
<textarea name="assets" placeholder="Source assets — one per line" class="dm-textarea"></textarea>
<button type="submit" class="dm-btn dm-btn-primary">Create template</button></form>@endif
<h4>Recent task assets</h4>
@if (empty($assets))<div class="dm-empty">No task assets yet.</div>
@else<div class="dm-table-wrap"><table class="dm-table"><thead><tr><th>Type</th><th>Title</th><th>Link</th><th>Task</th></tr></thead><tbody>
@foreach ($assets as $a)<tr><td>{{ $a['type'] }}</td><td>{{ $a['title'] }}</td>
<td>@if($a['url'])<a href="{{ $a['url'] }}" target="_blank" rel="noopener">Open</a>@else — @endif</td>
<td>#{{ $a['task_id'] }}</td></tr>@endforeach</tbody></table></div>@endif
</section></div></x-filament-panels::page>
