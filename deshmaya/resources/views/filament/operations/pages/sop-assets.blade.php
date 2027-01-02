<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>SOP &amp; Asset Library</h2></div>
@if (session('control_status'))<p class="dm-note" role="status">{{ session('control_status') }}</p>@endif
@if (session('control_error'))<p class="dm-note dm-note-error" role="alert">{{ session('control_error') }}</p>@endif

@if (empty($templates))<div class="dm-empty">No SOP templates yet.</div>
@else @if (($templatesTotal ?? 0) > count($templates))<p class="dm-note">Showing {{ count($templates) }} of {{ $templatesTotal }} templates.</p>@endif
<div class="dm-grid">@foreach ($templates as $t)<article class="dm-card">
<strong>{{ $t['name'] }}</strong> @if($t['role'])<span class="dm-pill">{{ $t['role_label'] ?? $t['role'] }}</span>@endif @if($isManager && empty($t['is_active']))<span class="dm-pill dm-pill-late">Inactive</span>@endif
@if($t['brief'])<p>{{ $t['brief'] }}</p>@endif
@if(!empty($t['checklist']))<p class="dm-note">Checklist: {{ implode(' · ', $t['checklist']) }}</p>@endif
@if(!empty($t['assets']))<p class="dm-note">Assets: {{ implode(' · ', $t['assets']) }}</p>@endif
@if($isManager)
{{-- V181: _form gate — edit error e sudhu oi template er form e old() firbe, create/other edit e na. --}}
@php $dmOldSopEdit = old('_form') === 'sop-edit-'.$t['id']; $dmSopRole = $dmOldSopEdit ? (string) old('role', '') : (string) ($t['role'] ?? ''); @endphp
<details @if($dmOldSopEdit) open @endif><summary>Edit template</summary>
<form method="POST" action="{{ route('sop.templates.update', $t['id']) }}" class="dm-form">@csrf
<input type="hidden" name="_form" value="sop-edit-{{ $t['id'] }}">
<input type="hidden" name="expected_updated_at" value="{{ $t['updated_at'] ?? '' }}">
<input name="name" required placeholder="Template name" class="dm-input" maxlength="160" aria-label="Edit template name" value="{{ $dmOldSopEdit ? old('name') : $t['name'] }}">
<select name="role" class="dm-input" aria-label="Edit role">@if(!empty($t['role']) && ! array_key_exists($t['role'], $roleOptions))<option value="" @selected(! $dmOldSopEdit)>Current: {{ $t['role_label'] ?? $t['role'] }}</option>@endif<option value="" @selected($dmSopRole === '')>Any role</option>
@foreach ($roleOptions as $value => $label)<option value="{{ $value }}" @selected($dmSopRole === $value)>{{ $label }}</option>@endforeach</select>
<textarea name="brief" placeholder="Brief" class="dm-textarea" maxlength="5000" aria-label="Edit brief">{{ $dmOldSopEdit ? old('brief') : $t['brief'] }}</textarea>
<textarea name="checklist" placeholder="Checklist — one item per line" class="dm-textarea" maxlength="5000" aria-label="Edit checklist">{{ $dmOldSopEdit ? old('checklist') : implode("\n", $t['checklist']) }}</textarea>
<textarea name="assets" placeholder="Source assets — one per line" class="dm-textarea" maxlength="5000" aria-label="Edit assets">{{ $dmOldSopEdit ? old('assets') : implode("\n", $t['assets']) }}</textarea>
<button type="submit" class="dm-btn">Save template</button></form></details>
<form method="POST" action="{{ route('sop.templates.toggle', $t['id']) }}" class="dm-form">@csrf
<input type="hidden" name="is_active" value="{{ !empty($t['is_active']) ? '0' : '1' }}">
<button type="submit" class="dm-btn dm-btn-ghost">{{ !empty($t['is_active']) ? 'Turn off' : 'Turn on' }}</button></form>
@endif
</article>@endforeach</div>@endif
@if ($isManager)<h3>Create template</h3>
<form method="POST" action="{{ route('sop.templates.store') }}" class="dm-form">@csrf
<input type="hidden" name="_form" value="sop-create">
@php $dmOldSopCreate = old('_form') === 'sop-create'; @endphp
<input name="name" required placeholder="Template name" class="dm-input" maxlength="160" aria-label="Template name" value="{{ $dmOldSopCreate ? old('name') : '' }}">
<select name="role" class="dm-input" aria-label="Role"><option value="">Any role</option>
@foreach ($roleOptions as $value => $label)<option value="{{ $value }}" @selected($dmOldSopCreate && old('role') === $value)>{{ $label }}</option>@endforeach</select>
<textarea name="brief" placeholder="Brief" class="dm-textarea" maxlength="5000" aria-label="Brief">{{ $dmOldSopCreate ? old('brief') : '' }}</textarea>
<textarea name="checklist" placeholder="Checklist — one item per line" class="dm-textarea" maxlength="5000" aria-label="Checklist — one item per line">{{ $dmOldSopCreate ? old('checklist') : '' }}</textarea>
<textarea name="assets" placeholder="Source assets — one per line" class="dm-textarea" maxlength="5000" aria-label="Source assets — one per line">{{ $dmOldSopCreate ? old('assets') : '' }}</textarea>
<button type="submit" class="dm-btn dm-btn-primary">Create template</button></form>@endif
<h3>Recent task assets</h3>
@if (empty($assets))<div class="dm-empty">No task assets yet.</div>
@else @if (($assetsTotal ?? 0) > count($assets))<p class="dm-note">Showing {{ count($assets) }} of {{ $assetsTotal }} recent assets.</p>@endif
<div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">Recent task assets</caption><thead><tr><th scope="col">Type</th><th scope="col">Title</th><th scope="col">Note</th><th scope="col">Link</th><th scope="col">Task</th></tr></thead><tbody>
@foreach ($assets as $a)<tr><td data-label="Type">{{ $a['type'] }}</td><td data-label="Title">{{ $a['title'] }}</td><td data-label="Note">{{ $a['note'] ?: '—' }}</td>
<td data-label="Link">@if($a['url'])<a href="{{ $a['url'] }}" target="_blank" rel="noopener" aria-label="Open {{ $a['title'] }} (opens in new tab)">Open</a>@elseif(! empty($a['download_url']))<a href="{{ $a['download_url'] }}" aria-label="Download {{ $a['title'] }}">Download</a>@else — @endif</td>
<td data-label="Task">#{{ $a['task_id'] }}</td></tr>@endforeach</tbody></table></div>@endif
</section></div></x-filament-panels::page>
