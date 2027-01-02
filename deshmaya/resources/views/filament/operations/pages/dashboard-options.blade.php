<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>Dashboard Options</h2></div>
@if (session('control_status'))<p class="dm-note" role="status">{{ session('control_status') }}</p>@endif
@if (session('control_error'))<p class="dm-note dm-note-error" role="alert">{{ session('control_error') }}</p>@endif

<h3>Per-role defaults</h3><div class="dm-grid">@foreach ($roleDefaults as $role)
<article class="dm-card"><strong style="color:{{ $role['color'] }}">{{ $role['label'] }}</strong>
@foreach ($role['groups'] as $line)<p class="dm-note">{{ $line }}</p>@endforeach</article>@endforeach</div>
<h3>Per-user menu visibility</h3>
@if (! empty($userNotice))<p class="dm-note dm-note-error" role="alert">{{ $userNotice }}</p>@endif
@if (empty($users))<div class="dm-empty">No staff users yet. Add people first, then set menu visibility.</div>
@else<form method="GET" action="{{ url()->current() }}" class="dm-form-inline" aria-label="Choose person">
<select name="user" class="dm-input" aria-label="User" required><option value="" @selected(! $selectedUserId)>Choose person…</option>@foreach ($users as $u)
<option value="{{ $u['id'] }}" @selected($selectedUserId === $u['id'])>{{ $u['name'] }} — {{ $u['role'] }}</option>@endforeach</select>
<button type="submit" class="dm-btn">Load</button></form>
@if (($usersTotal ?? 0) > 100)<p class="dm-note">Showing first 100 of {{ $usersTotal }} people (A–Z).</p>@endif
@endif
@if ($selectedUserId)
<h4>Editing: {{ $selectedUserName }}</h4>
<form method="POST" action="{{ route('dashboard-options.update', $selectedUserId) }}" class="dm-form" onsubmit="return event.submitter?.name==='reset' || confirm(@js('Save menu options for '.$selectedUserName.'?'))">@csrf
<input type="hidden" name="expected_updated_at" value="{{ $selectedStamp ?? '' }}">
@foreach ($sidebar as $group => $definition)<fieldset><legend>{{ $definition['label'] ?? ucfirst($group) }}</legend>
@foreach (($definition['items'] ?? []) as $item => $itemDef)
@if (in_array($item, ['overview', 'action_centre'], true))
<label><input type="checkbox" checked disabled> {{ $itemDef['label'] ?? $item }} <small>(always shows)</small></label>
<input type="hidden" name="sidebar[{{ $group }}][]" value="{{ $item }}">
@else
<label><input type="checkbox" name="sidebar[{{ $group }}][]" value="{{ $item }}"
@checked($selectedVisible[$group][$item] ?? false)> {{ $itemDef['label'] ?? $item }}</label>
@endif
@endforeach</fieldset>@endforeach
<button type="submit" class="dm-btn dm-btn-primary">Save options</button>
<button type="submit" name="reset" value="1" class="dm-btn" onclick="return confirm(@js('Reset menu for '.$selectedUserName.' to role default?'))">Reset to role default</button></form>
@endif
<p class="dm-note">Menu hides for that person only. Operation Manager and admin always see all. Overview and Action Centre always show. Page access rules still apply; changes are audit-logged.</p>
</section></div></x-filament-panels::page>
