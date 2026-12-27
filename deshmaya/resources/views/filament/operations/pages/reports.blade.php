<x-filament-panels::page><div class="dm-home">
<section class="dm-section"><div class="dm-live-head"><h3>Reports · {{ $summary['label'] ?? '' }}</h3>
<form method="GET" action="{{ url()->current() }}" class="dm-form-inline">
<select name="period" class="dm-input">@foreach ($periods as $value => $label)
<option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>@endforeach</select>
<input type="date" name="date" value="{{ $date }}" class="dm-input">
<button type="submit" class="dm-btn dm-btn-primary">View</button></form></div>
<div class="dm-grid">
<article class="dm-card dm-kpi"><span>Worked</span><strong class="dm-num">{{ $summary['attendance']['worked_label'] ?? '0h 00m' }}</strong>
<p class="dm-note">{{ $summary['attendance']['present_days'] ?? 0 }} present · {{ $summary['attendance']['late_days'] ?? 0 }} late · {{ $summary['attendance']['absent_days'] ?? 0 }} absent · overtime {{ $summary['attendance']['overtime_label'] ?? '0h 00m' }}</p></article>
<article class="dm-card dm-kpi"><span>Tasks done</span><strong class="dm-num">{{ $summary['tasks']['done'] ?? 0 }}</strong>
<p class="dm-note">{{ $summary['tasks']['open'] ?? 0 }} open · {{ $summary['tasks']['overdue'] ?? 0 }} overdue · on-time {{ $summary['tasks']['on_time_percent'] ?? '—' }}%</p></article>
<article class="dm-card dm-kpi"><span>Quality first-time-right</span><strong class="dm-num">{{ $summary['quality']['first_time_right_percent'] ?? '—' }}%</strong>
<p class="dm-note">{{ $summary['quality']['reviews'] ?? 0 }} reviews · average score {{ $summary['quality']['average_score'] ?? '—' }}</p></article>
<article class="dm-card dm-kpi"><span>Daily updates</span><strong class="dm-num">{{ $summary['daily_updates']['submitted'] ?? 0 }}</strong>
<p class="dm-note">{{ $summary['daily_updates']['approved'] ?? 0 }} approved · {{ $summary['daily_updates']['needs_correction'] ?? 0 }} needs correction</p></article>
@if (! empty($summary['intake']))<article class="dm-card dm-kpi"><span>Intake / quotes</span>
<strong class="dm-num">{{ $summary['intake']['intake_new'] }}</strong>
<p class="dm-note">{{ $summary['intake']['intake_open'] }} open intake · {{ $summary['intake']['quotes'] }} quotes in period · {{ $summary['intake']['quotes_new'] }} new quotes</p></article>@endif
@if (! empty($summary['payments']))<article class="dm-card dm-kpi dm-money-card"><span>Payments released in / out</span>
<strong class="dm-num">{{ $summary['payments']['in_released'] }} / {{ $summary['payments']['out_released'] }}</strong>
<p class="dm-note">Due {{ $summary['payments']['due_total'] }} ({{ $summary['payments']['due_count'] }}) · refunded {{ $summary['payments']['refunded'] }}</p></article>@endif
@if (! empty($summary['payroll']))<article class="dm-card dm-kpi dm-money-card"><span>Payroll released</span>
<strong class="dm-num">{{ $summary['payroll']['released_total'] }}</strong>
<p class="dm-note">{{ $summary['payroll']['runs'] }} run(s) · draft/approved {{ $summary['payroll']['draft_total'] }} · OM only</p></article>@endif
</div>
<h4>Person scorecard</h4>
@if (empty($summary['scorecard']))<div class="dm-empty">No scorecard data yet.</div>
@else<div class="dm-table-wrap"><table class="dm-table">
<thead><tr><th>Person</th><th>Worked</th><th>Present/Late/Absent</th><th>Tasks done</th><th>Overdue</th><th>On-time</th><th>Quality FTR</th><th>Score</th><th>Updates</th></tr></thead><tbody>
@foreach ($summary['scorecard'] as $row)<tr><td><strong>{{ $row['name'] }}</strong><small>{{ $row['designation'] }}</small></td>
<td>{{ $row['worked'] }}</td><td>{{ $row['present_days'] }}/{{ $row['late_days'] }}/{{ $row['absent_days'] }}</td>
<td>{{ $row['tasks_done'] }}</td><td>{{ $row['tasks_overdue'] }}</td>
<td>{{ $row['on_time_percent'] ?? '—' }}%</td><td>{{ $row['quality_ftr_percent'] ?? '—' }}%</td>
<td>{{ $row['quality_score'] ?? '—' }}</td><td>{{ $row['updates_submitted'] }}</td></tr>@endforeach
</tbody></table></div>@endif
</section></div></x-filament-panels::page>
