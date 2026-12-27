<x-filament-panels::page><div class="dm-home">
<section class="dm-section"><div class="dm-live-head"><h3>Employees</h3></div>
@if (session('control_status'))<p class="dm-note">{{ session('control_status') }}</p>@endif
@if (session('control_error'))<p class="dm-note dm-note-error">{{ session('control_error') }}</p>@endif

@if (empty($rows))<div class="dm-empty">No staff users yet. Import employees from Export / Import.</div>
@else<div class="dm-table-wrap"><table class="dm-table">
<thead><tr><th>Person</th><th>Role</th><th>Presence</th><th>Active</th><th>OM edit</th></tr></thead><tbody>
@foreach ($rows as $row)<tr>
<td><span class="dm-avatar dm-avatar-sm" style="background:{{ $row['color'] }}">{{ $row['initials'] }}</span>
<strong>{{ $row['name'] }}</strong><small>{{ $row['designation'] }} · {{ $row['email'] }} @if($row['employee_code']) · {{ $row['employee_code'] }} @endif</small></td>
<td><span class="dm-pill">{{ $row['role_label'] }}</span></td>
<td><span class="dm-dot dm-dot-{{ $row['presence'] }}"></span> {{ ucfirst($row['presence']) }}<small>{{ $row['last_seen'] }}</small></td>
<td>{{ $row['is_active'] ? 'Active' : 'Inactive' }}</td>
<td><form method="POST" action="{{ route('employees.update', $row['id']) }}" class="dm-form-inline">@csrf
<select name="role" class="dm-input" aria-label="Role">@foreach ($roleOptions as $value => $label)
<option value="{{ $value }}" @selected($row['role'] === $value)>{{ $label }}</option>@endforeach</select>
<input name="designation" value="{{ $row['designation_raw'] }}" placeholder="Designation" class="dm-input">
<input name="employee_code" value="{{ $row['employee_code'] }}" placeholder="DM-001" class="dm-input">
<input name="phone" value="{{ $row['phone'] }}" placeholder="Phone" class="dm-input">
<input type="hidden" name="is_active" value="0"><label><input type="checkbox" name="is_active" value="1" @checked($row['is_active'])> Active</label>
<button type="submit" class="dm-btn dm-btn-primary">Save</button></form></td>
</tr>@endforeach</tbody></table></div>@endif
<p class="dm-note">Role/designation/active changes are audit-logged. Deactivated users lose dashboard access immediately.</p>
</section></div></x-filament-panels::page>
