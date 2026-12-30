<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>SOP &amp; Asset Library</h2></div>
@if (session('control_status'))<p class="dm-note" role="status">{{ session('control_status') }}</p>@endif
@if (session('control_error'))<p class="dm-note dm-note-error" role="alert">{{ session('control_error') }}</p>@endif

@if (empty($templates))<div class="dm-empty">No SOP templates yet.</div>
@else<div class="dm-grid">@foreach ($templates as $t)<article class="dm-card">
<strong>{{ $t['name'] }}</strong> @if($t['role'])<span class="dm-pill">{{ $t['role_label'] ?? $t['role'] }}</span>@endif @if($isManager && empty($t['is_active']))<span class="dm-pill dm-pill-late">Inactive</span>@endif
@if($t['brief'])<p>{{ $t['brief'] }}</p>@endif
@if(!empty($t['checklist']))<p class="dm-note">Checklist: {{ implode(' · ', $t['checklist']) }}</p>@endif
@if(!empty($t['assets']))<p class="dm-note">Assets: {{ implode(' · ', $t['assets']) }}</p>@endif
</article>@endforeach</div>@endif
@if ($isManager)<h3>Create template</h3>
<form method="POST" action="{{ route('sop.templates.store') }}" class="dm-form">@csrf
<input name="name" required placeholder="Template name" class="dm-input" maxlength="160" aria-label="Template name" value="{{ old('name') }}">
<select name="role" class="dm-input" aria-label="Role"><option value="">Any role</option>
@foreach ($roleOptions as $value => $label)<option value="{{ $value }}" @selected(old('role') === $value)>{{ $label }}</option>@endforeach</select>
<textarea name="brief" placeholder="Brief" class="dm-textarea" maxlength="5000" aria-label="Brief">{{ old('brief') }}</textarea>
<textarea name="checklist" placeholder="Checklist — one item per line" class="dm-textarea" maxlength="5000" aria-label="Checklist — one item per line">{{ old('checklist') }}</textarea>
<textarea name="assets" placeholder="Source assets — one per line" class="dm-textarea" maxlength="5000" aria-label="Source assets — one per line">{{ old('assets') }}</textarea>
<button type="submit" class="dm-btn dm-btn-primary">Create template</button></form>@endif
<h3>Recent task assets</h3>
@if (empty($assets))<div class="dm-empty">No task assets yet.</div>
@else<div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">Recent task assets</caption><thead><tr><th scope="col">Type</th><th scope="col">Title</th><th scope="col">Link</th><th scope="col">Task</th></tr></thead><tbody>
@foreach ($assets as $a)<tr><td data-label="Type">{{ $a['type'] }}</td><td data-label="Title">{{ $a['title'] }}</td>
<td data-label="Link">@if($a['url'])<a href="{{ $a['url'] }}" target="_blank" rel="noopener" aria-label="Open {{ $a['title'] }} (opens in new tab)">Open</a>@else — @endif</td>
<td data-label="Task">#{{ $a['task_id'] }}</td></tr>@endforeach</tbody></table></div>@endif
</section></div></x-filament-panels::page>
