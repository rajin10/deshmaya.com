<x-filament-panels::page><div class="dm-home">
<section class="dm-section"><div class="dm-live-head"><h3>Export / Import</h3></div>
@if (session('control_status'))<p class="dm-note">{{ session('control_status') }}</p>@endif
@if (session('control_error'))<p class="dm-note dm-note-error">{{ session('control_error') }}</p>@endif

@if (session('import_status'))<p class="dm-note">{{ session('import_status') }}</p>@endif
@foreach ((array) session('import_errors', []) as $error)<p class="dm-note dm-note-error">{{ $error }}</p>@endforeach
@foreach ((array) session('import_notes', []) as $note)<p class="dm-note">{{ $note }}</p>@endforeach
<h4>Export CSV</h4><p class="dm-note">CSV now. XLSX/PDF later — no fake buttons. Exports are audit-logged and formula-safe.</p>
@foreach ($exportTypes as $type)
<form method="GET" action="{{ route('exports.download', $type['value']) }}" class="dm-form-inline">
<strong>{{ $type['label'] }}</strong>
<input type="date" name="from" value="{{ $from }}" class="dm-input" aria-label="From">
<input type="date" name="to" value="{{ $to }}" class="dm-input" aria-label="To">
<button type="submit" class="dm-btn">Download CSV</button></form>@endforeach
@if ($isManager)<h4>Import CSV (Operation Manager)</h4>
<p class="dm-note">Dry run first — nothing is written. Then upload the same file with Confirm. Passwords are never imported; new employees must reset password.</p>
@foreach ($importTypes as $type)<article class="dm-card"><strong>{{ $type['label'] }}</strong>
<a class="dm-btn" href="{{ route('imports.template', $type['value']) }}">Template CSV</a>
<form method="POST" action="{{ route('imports.store', $type['value']) }}" enctype="multipart/form-data" class="dm-form-inline">@csrf
<input type="file" name="file" accept=".csv,text/csv" required class="dm-input">
<button type="submit" class="dm-btn">Dry run</button>
<button type="submit" name="confirm" value="1" class="dm-btn dm-btn-primary">Confirm import</button></form></article>@endforeach
@else<p class="dm-note">Import is Operation Manager only. You can export your own attendance, tasks, updates and payslips.</p>@endif
</section></div></x-filament-panels::page>
