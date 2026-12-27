<x-filament-panels::page><div class="dm-home">
<section class="dm-section"><div class="dm-live-head"><h3>Dashboard Options</h3></div>
@if (session('control_status'))<p class="dm-note">{{ session('control_status') }}</p>@endif
@if (session('control_error'))<p class="dm-note dm-note-error">{{ session('control_error') }}</p>@endif

<h4>Per-role defaults</h4><div class="dm-grid">@foreach ($roleDefaults as $role)
<article class="dm-card"><strong style="color:{{ $role['color'] }}">{{ $role['label'] }}</strong>
@foreach ($role['groups'] as $line)<p class="dm-note">{{ $line }}</p>@endforeach</article>@endforeach</div>
<h4>Per-user menu visibility</h4>
<form method="GET" action="{{ url()->current() }}" class="dm-form-inline">
<select name="user" class="dm-input">@foreach ($users as $u)
<option value="{{ $u['id'] }}" @selected($selectedUserId === $u['id'])>{{ $u['name'] }} — {{ $u['role'] }}</option>@endforeach</select>
<button type="submit" class="dm-btn">Load</button></form>
@if ($selectedUserId)
<form method="POST" action="{{ route('dashboard-options.update', $selectedUserId) }}" class="dm-form">@csrf
@foreach ($sidebar as $group => $definition)<fieldset><legend>{{ $definition['label'] ?? ucfirst($group) }}</legend>
@foreach (($definition['items'] ?? []) as $item => $itemDef)
<label><input type="checkbox" name="sidebar[{{ $group }}][]" value="{{ $item }}"
@checked($selectedVisible[$group][$item] ?? false)> {{ $itemDef['label'] ?? $item }}</label>
@endforeach</fieldset>@endforeach
<button type="submit" class="dm-btn dm-btn-primary">Save options</button>
<button type="submit" name="reset" value="1" class="dm-btn">Reset to role default</button></form>
@endif
<p class="dm-note">Hidden menu items are also permission-blocked where the page enforces access; OM changes are audit-logged.</p>
</section></div></x-filament-panels::page>
