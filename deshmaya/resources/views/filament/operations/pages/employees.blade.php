<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>Employees</h2><a class="dm-btn dm-btn-primary" href="{{ url('/operations/export-import') }}">+ Add via Import</a></div>
<p class="dm-note">Search a person, then edit role or designation. Save asks first.</p>
@if (session('control_status'))<p class="dm-note" role="status">{{ session('control_status') }}</p>@endif
@if (session('control_error'))<p class="dm-note dm-note-error" role="alert">{{ session('control_error') }}</p>@endif

<details class="dm-card" open><summary><strong>Add a dashboard user</strong></summary>
<p class="dm-note">Create a login with an email, password and role. Share the password securely with the new user.</p>
<form method="POST" action="{{ route('employees.store') }}" class="dm-form-inline">@csrf
<label>Name <input name="name" maxlength="255" required autocomplete="name" value="{{ old('name') }}" class="dm-input"></label>
<label>Email <input name="email" type="email" maxlength="255" required autocomplete="email" value="{{ old('email') }}" class="dm-input"></label>
<label>Role <select name="role" required class="dm-input" onchange="var manager = this.value === 'operation_manager'; this.form.reason.required = manager; this.form.current_password.required = manager">@if (old('role') === null)<option value="" disabled selected>Choose a role</option>@endif
@foreach ($roleOptions as $value => $label)
<option value="{{ $value }}" @selected(old('role') === $value)>{{ $label }}</option>@endforeach</select></label>
<label>Password <input name="password" type="password" minlength="12" maxlength="1024" required autocomplete="new-password" class="dm-input"></label>
<label>Confirm password <input name="password_confirmation" type="password" minlength="12" maxlength="1024" required autocomplete="new-password" class="dm-input"></label>
<label>Designation <input name="designation" maxlength="120" value="{{ old('designation') }}" class="dm-input"></label>
<label>Employee code <input name="employee_code" maxlength="40" value="{{ old('employee_code') }}" class="dm-input"></label>
<label>Phone <input name="phone" type="tel" maxlength="40" value="{{ old('phone') }}" class="dm-input"></label>
<label>Reason (required for Operation Manager) <input name="reason" maxlength="500" value="{{ old('reason') }}" class="dm-input"></label>
<label>Your password (required for Operation Manager) <input name="current_password" type="password" maxlength="1024" autocomplete="current-password" class="dm-input"></label>
<button type="submit" class="dm-btn dm-btn-primary">Create account</button></form></details>

@if (empty($rows))<div class="dm-empty">No staff users yet. Import employees from Export / Import.</div>
@else<label>Search person <input type="search" id="dm-employee-search" maxlength="120" class="dm-input" placeholder="Name, role, email, code" autocomplete="off" aria-label="Search person"></label>
<p class="dm-note" id="dm-employee-count" role="status">{{ count($rows) }} people</p>
<div class="dm-table-wrap"><table class="dm-table" id="dm-employee-table"><caption class="dm-sr-only">People list</caption>
<thead><tr><th scope="col">Person</th><th scope="col">Role</th><th scope="col">Presence</th><th scope="col">Active</th><th scope="col">OM edit</th><th scope="col">Delete account</th></tr></thead><tbody>
@foreach ($rows as $row)<tr data-search="{{ \Illuminate\Support\Str::lower($row['name'].' '.$row['role_label'].' '.$row['designation'].' '.$row['email'].' '.$row['employee_code']) }}">
<td data-label="Person"><span class="dm-avatar dm-avatar-sm" style="background:{{ $row['color'] }}">{{ $row['initials'] }}</span>
<strong>{{ $row['name'] }}</strong><small>{{ $row['designation'] }} · {{ $row['email'] }} @if($row['employee_code']) · {{ $row['employee_code'] }} @endif</small></td>
<td data-label="Role"><span class="dm-pill">{{ $row['role_label'] }}</span></td>
<td data-label="Presence"><span class="dm-dot dm-dot-{{ $row['presence'] }}" aria-hidden="true"></span> {{ ucfirst($row['presence']) }}<small>{{ $row['last_seen'] }}</small></td>
<td data-label="Active">{{ $row['is_active'] ? 'Active' : 'Inactive' }}</td>
<td data-label="OM edit"><form method="POST" action="{{ route('employees.update', $row['id']) }}" class="dm-form-inline" onsubmit="return confirm(@js('Save changes for '.($row['name'] ?? 'this person').'?'))">@csrf
<select name="role" class="dm-input" data-original-role="{{ $row['role'] }}" onchange="var c = this.value !== this.dataset.originalRole; this.form.reason.required = c; this.form.password.required = c" aria-label="Role for {{ $row['name'] }}">@foreach ($roleOptions as $value => $label)
<option value="{{ $value }}" @selected($row['role'] === $value)>{{ $label }}</option>@endforeach</select>
<input name="designation" maxlength="120" aria-label="Designation" value="{{ $row['designation_raw'] }}" placeholder="Designation" class="dm-input">
<input name="employee_code" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-label="Employee code" value="{{ $row['employee_code'] }}" placeholder="DM-001" class="dm-input">
<input name="phone" type="tel" maxlength="40" inputmode="tel" autocomplete="tel" aria-label="Phone" value="{{ $row['phone'] }}" placeholder="Phone" class="dm-input">
<input type="hidden" name="is_active" value="0"><label><input type="checkbox" name="is_active" value="1" @checked($row['is_active'])> Active</label>
<input name="reason" maxlength="500" aria-label="Reason (role change)" placeholder="Reason (role change)" class="dm-input">
<input name="password" type="password" autocomplete="current-password" aria-label="Your password (role change)" placeholder="Your password (role change)" class="dm-input">
<button type="submit" class="dm-btn dm-btn-primary" aria-label="Save changes for {{ $row['name'] }}">Save</button></form></td>
<td data-label="Delete account"><form method="POST" action="{{ route('employees.delete', $row['id']) }}" class="dm-form-inline" onsubmit="return confirm(@js('Delete '.$row['name'].' account? Dashboard access will stop; work history will be kept.'))">@csrf
<input type="hidden" name="confirmation" value="1">
<input name="reason" maxlength="500" required aria-label="Reason for deleting {{ $row['name'] }}" placeholder="Reason for deletion" class="dm-input">
<input name="password" type="password" maxlength="1024" required autocomplete="current-password" aria-label="Your password to delete {{ $row['name'] }}" placeholder="Your password" class="dm-input">
<button type="submit" class="dm-btn" aria-label="Delete account for {{ $row['name'] }}">Delete</button></form></td>
</tr>@endforeach</tbody></table></div>@endif
<p class="dm-note">Role change needs reason + your password. Account deletion needs your password and a reason; it preserves work history. Deactivated users lose dashboard access immediately. All changes are audit-logged.</p>
<p class="dm-note" id="dm-employee-empty" hidden>No person found.</p>
</section></div>
<script>
(function(){var q=document.getElementById('dm-employee-search');if(!q)return;
var rows=document.querySelectorAll('#dm-employee-table tbody tr');
var count=document.getElementById('dm-employee-count');
var empty=document.getElementById('dm-employee-empty');
q.addEventListener('input',function(){var v=q.value.trim().toLowerCase();var n=0;
rows.forEach(function(r){var show=!v||r.dataset.search.indexOf(v)>-1;r.hidden=!show;if(show)n++;});
count.textContent=n+(n===1?' person':' people');empty.hidden=n!==0;});})();
</script></x-filament-panels::page>
