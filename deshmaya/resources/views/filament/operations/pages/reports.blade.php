<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1><div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="dm-section"><div class="dm-live-head"><h2>Reports · {{ $summary['label'] ?? '' }}</h2>
<form method="GET" action="{{ url()->current() }}" class="dm-form-inline" aria-label="Report filters">
<select name="period" class="dm-input" aria-label="Period">@foreach ($periods as $value => $label)
<option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>@endforeach</select>
<input type="date" name="date" value="{{ $date }}" class="dm-input" aria-label="Date">
<button type="submit" class="dm-btn dm-btn-primary">View</button></form></div>
<div class="dm-grid">
<article class="dm-card dm-kpi"><span>Worked</span><strong class="dm-num">{{ $summary['attendance']['worked_label'] ?? '0h 00m' }}</strong>
<p class="dm-note">{{ $summary['attendance']['present_days'] ?? 0 }} present · {{ $summary['attendance']['late_days'] ?? 0 }} late · {{ $summary['attendance']['absent_days'] ?? 0 }} absent · overtime {{ $summary['attendance']['overtime_label'] ?? '0h 00m' }}</p></article>
<article class="dm-card dm-kpi"><span>Tasks done</span><strong class="dm-num">{{ $summary['tasks']['done'] ?? 0 }}</strong>
<p class="dm-note">{{ $summary['tasks']['open'] ?? 0 }} open now · {{ $summary['tasks']['overdue'] ?? 0 }} overdue now · on-time {{ isset($summary['tasks']['on_time_percent']) ? $summary['tasks']['on_time_percent'].'%' : '—' }}</p></article>
<article class="dm-card dm-kpi"><span>Quality first-time-right</span><strong class="dm-num">{{ isset($summary['quality']['first_time_right_percent']) ? $summary['quality']['first_time_right_percent'].'%' : '—' }}</strong>
<p class="dm-note">{{ $summary['quality']['reviews'] ?? 0 }} reviews · average score {{ $summary['quality']['average_score'] ?? '—' }}</p></article>
<article class="dm-card dm-kpi"><span>Daily updates</span><strong class="dm-num">{{ $summary['daily_updates']['submitted'] ?? 0 }}</strong>
<p class="dm-note">{{ $summary['daily_updates']['approved'] ?? 0 }} approved · {{ $summary['daily_updates']['needs_correction'] ?? 0 }} needs correction</p></article>
@if (! empty($summary['intake']))<article class="dm-card dm-kpi"><span>Intake / quotes</span>
<strong class="dm-num">{{ $summary['intake']['intake_new'] }}</strong>
<p class="dm-note">{{ $summary['intake']['intake_open'] }} open intake now · {{ $summary['intake']['quotes'] }} quotes in period · {{ $summary['intake']['quotes_new'] }} new quotes</p></article>@endif
@if (! empty($summary['payments']))<article class="dm-card dm-kpi dm-money-card"><span>Payments released in / out</span>
<strong class="dm-num">{{ $summary['payments']['in_released'] }} / {{ $summary['payments']['out_released'] }}</strong>
<p class="dm-note">To pay {{ $summary['payments']['due_total'] }} ({{ $summary['payments']['due_count'] }}) · to receive {{ $summary['payments']['due_in_total'] ?? '0.00' }} ({{ $summary['payments']['due_in_count'] ?? 0 }}) · refunded {{ $summary['payments']['refunded'] }}</p></article>@endif
@if (! empty($summary['payroll']))<article class="dm-card dm-kpi dm-money-card"><span>Payroll released</span>
<strong class="dm-num">{{ $summary['payroll']['released_total'] }}</strong>
<p class="dm-note">{{ $summary['payroll']['runs'] }} run(s) · draft/approved {{ $summary['payroll']['draft_total'] }} · OM only</p></article>@endif
</div>
<h3>Person scorecard</h3>
@if (empty($summary['scorecard']))<div class="dm-empty">No scorecard data yet.</div>
@else<div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">Person scorecard</caption>
<thead><tr><th scope="col">Person</th><th scope="col">Worked</th><th scope="col">Present/Late/Absent</th><th scope="col">Tasks done</th><th scope="col">Overdue</th><th scope="col">On-time</th><th scope="col">Quality FTR</th><th scope="col">Score</th><th scope="col">Updates</th></tr></thead><tbody>
@foreach ($summary['scorecard'] as $row)<tr><td data-label="Person"><strong>{{ $row['name'] }}</strong><small>{{ $row['designation'] }}</small></td>
<td data-label="Worked">{{ $row['worked'] }}</td><td data-label="Present/Late/Absent">{{ $row['present_days'] }}/{{ $row['late_days'] }}/{{ $row['absent_days'] }}</td>
<td data-label="Tasks done">{{ $row['tasks_done'] }}</td><td data-label="Overdue">{{ $row['tasks_overdue'] }}</td>
<td data-label="On-time">{{ isset($row['on_time_percent']) ? $row['on_time_percent'].'%' : '—' }}</td><td data-label="Quality FTR">{{ isset($row['quality_ftr_percent']) ? $row['quality_ftr_percent'].'%' : '—' }}</td>
<td data-label="Score">{{ $row['quality_score'] ?? '—' }}</td><td data-label="Updates">{{ $row['updates_submitted'] }}</td></tr>@endforeach
</tbody></table></div>@if (($summary['scorecard_total'] ?? 0) > count($summary['scorecard']))<p class="dm-note">Showing first 100 of {{ $summary['scorecard_total'] }} people in the scorecard.</p>@endif
@endif
</section></div></x-filament-panels::page>
