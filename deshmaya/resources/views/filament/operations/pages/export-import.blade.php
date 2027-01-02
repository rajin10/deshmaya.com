<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>Export / Import</h2></div>
@if (session('control_status'))<p class="dm-note" role="status">{{ session('control_status') }}</p>@endif
@if (session('control_error'))<p class="dm-note dm-note-error" role="alert">{{ session('control_error') }}</p>@endif

@if (session('import_status'))<p class="dm-note" role="status">{{ session('import_status') }}</p>@endif
@foreach ((array) session('import_errors', []) as $error)<p class="dm-note dm-note-error" role="alert">{{ $error }}</p>@endforeach
@foreach ((array) session('import_notes', []) as $note)<p class="dm-note" role="status">{{ $note }}</p>@endforeach
<h3>Export CSV</h3><p class="dm-note">CSV download. Every export is logged.</p>
@foreach ($exportTypes as $type)
<form method="GET" action="{{ route('exports.download', $type['value']) }}" class="dm-form-inline" aria-label="Export {{ $type['label'] }}">
<strong>{{ $type['label'] }}</strong>
<input type="date" name="from" value="{{ $from }}" class="dm-input" aria-label="From, {{ $type['label'] }} export">
<input type="date" name="to" value="{{ $to }}" class="dm-input" aria-label="To, {{ $type['label'] }} export">
<button type="submit" class="dm-btn" aria-label="Download {{ $type['label'] }} CSV">Download CSV</button></form>@endforeach
@if ($isManager)<h3>Import CSV (Operation Manager)</h3>
<p class="dm-note">1) Dry run check. 2) Same file, Confirm import. Confirm is blocked without dry run. Password never imported.</p>
@foreach ($importTypes as $type)<article class="dm-card"><strong>{{ $type['label'] }}</strong>
<a class="dm-btn" href="{{ route('imports.template', $type['value']) }}" aria-label="Template {{ $type['label'] }} CSV">Template CSV</a>
<form method="POST" action="{{ route('imports.store', $type['value']) }}" enctype="multipart/form-data" class="dm-form-inline">@csrf
<input type="file" name="file" accept=".csv,text/csv" required class="dm-input" data-dm-max-kb="2048" data-dm-ext="csv" aria-label="{{ $type['label'] }} CSV file, up to 2 MB">
<button type="submit" class="dm-btn" aria-label="Dry run {{ $type['label'] }} import">Dry run</button>
<button type="submit" name="confirm" value="1" class="dm-btn dm-btn-primary" aria-label="Confirm {{ $type['label'] }} import" onclick="return confirm('Import now? Same file dry run must be done first.')">Confirm import</button></form></article>@endforeach
@else<p class="dm-note">Import is Operation Manager only. You can export your own attendance, tasks, updates and payslips.</p>@endif
</section></div></x-filament-panels::page>
