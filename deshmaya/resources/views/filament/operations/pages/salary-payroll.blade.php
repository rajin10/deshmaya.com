<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <section class="dm-section" aria-label="Salary and payroll">
            <div class="dm-live-head"><h2>Salary &amp; Payroll · Money</h2>
                <span class="dm-pill dm-pill-gold">{{ $isManager ? 'OM 100% control' : 'My payslips only' }}</span></div>
            @if (session('money_status'))<p class="dm-note" role="status">{{ session('money_status') }}</p>@endif
            @if (session('money_error'))<p class="dm-note dm-note-error" role="alert">{{ session('money_error') }}</p>@endif
            @if (! $available)
                <div class="dm-empty">Coming soon.</div>
            @elseif ($isManager)
                <h3>Salary structure (OM sets)</h3>
                <form method="POST" action="{{ url('/salary/structures') }}" class="dm-form-grid">
                    @csrf
                    <select name="user_id" required aria-label="Person"><option value="">Select person…</option>@foreach ($staff as $person)<option value="{{ $person['id'] }}">{{ $person['name'] }}</option>@endforeach</select>
                    <input name="basic" type="number" inputmode="decimal" step="0.01" min="0" max="9999999999.99" required placeholder="Basic BDT" aria-label="Basic BDT" value="{{ old('basic') }}">
                    <input name="allowances_total" type="number" inputmode="decimal" step="0.01" min="0" max="9999999999.99" placeholder="Allowances total" aria-label="Allowances total" value="{{ old('allowances_total') }}">
                    <input name="overtime_rate_per_hour" type="number" inputmode="decimal" step="0.01" min="0" max="9999999999.99" placeholder="Overtime / hour" aria-label="Overtime / hour" value="{{ old('overtime_rate_per_hour') }}">
                    <input name="deductions_total" type="number" inputmode="decimal" step="0.01" min="0" max="9999999999.99" placeholder="Fixed deductions" aria-label="Fixed deductions" value="{{ old('deductions_total') }}">
                    <select name="mode" aria-label="Mode"><option value="">Mode: config default</option><option value="fixed">Fixed</option><option value="attendance">Attendance deduction</option></select>
                    <button type="submit" class="dm-btn dm-btn-primary">Save structure</button>
                </form>
                @if (empty($structures))<div class="dm-empty">No salary structure yet.</div>@endif
                @if (! empty($structures))
                    <div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">Salary structures</caption>
                        <thead><tr><th scope="col">Person</th><th scope="col">Basic</th><th scope="col">Allowances</th><th scope="col">OT/hour</th><th scope="col">Deductions</th><th scope="col">Mode</th></tr></thead>
                        <tbody>@foreach ($structures as $s)<tr><td data-label="Person"><strong>{{ $s['name'] }}</strong></td><td class="dm-num" data-label="Basic">{{ $s['basic'] }}</td><td class="dm-num" data-label="Allowances">{{ $s['allowances_total'] }}</td><td class="dm-num" data-label="OT/hour">{{ $s['overtime_rate_per_hour'] }}</td><td class="dm-num" data-label="Deductions">{{ $s['deductions_total'] }}</td><td data-label="Mode">{{ $s['mode'] }}</td></tr>@endforeach</tbody>
                    </table></div>
                @endif
                <h3>Payroll run</h3>
                <form method="POST" action="{{ url('/payroll/generate') }}" class="dm-form-grid">
                    @csrf
                    <input name="month" type="month" value="{{ $currentMonth }}" required aria-label="Month">
                    <button type="submit" class="dm-btn dm-btn-primary">Generate from attendance</button>
                </form>
                @if (empty($runs))<div class="dm-empty">No payroll run yet. Generate above.</div>@endif
                @foreach ($runs as $run)
                    <div class="dm-live-head"><strong>{{ $run['month'] }} · {{ $run['status'] }} · Total {{ $run['total'] }}</strong>
                        <span>
                            @if ($run['status'] === 'draft')
                            <form method="POST" action="{{ url('/payroll/'.$run['id'].'/approve') }}" style="display:inline">@csrf<button class="dm-btn" type="submit" aria-label="Approve payroll {{ $run['month'] }}">Approve</button></form>
                            @endif
                            @if ($run['status'] === 'approved')
                            <form method="POST" action="{{ url('/payroll/'.$run['id'].'/release') }}" style="display:inline" onsubmit="return confirm(@js('Release salary '.$run['month'].' · Total '.$run['total'].'?'))">@csrf
                                <input name="password" type="password" placeholder="Password" required autocomplete="current-password" aria-label="Password to release salary {{ $run['month'] }}">
                                <button class="dm-btn dm-btn-primary" type="submit" aria-label="Release salary {{ $run['month'] }}">Release salary</button></form>
                            @elseif ($run['status'] === 'released')<span class="dm-pill dm-pill-approved">Released</span>@else<span class="dm-note">Approve first</span>@endif
                        </span></div>
                    <div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">Payroll run</caption>
                        <thead><tr><th scope="col">Person</th><th scope="col">Basic+Allow</th><th scope="col">Overtime</th><th scope="col">Bonus</th><th scope="col">Deductions</th><th scope="col">Advance</th><th scope="col">Absent/Late</th><th scope="col">Net</th><th scope="col">Status</th><th scope="col">Adjust</th></tr></thead>
                        <tbody>
                        @foreach ($run['payslips'] as $p)
                            <tr><td data-label="Person"><strong>{{ $p['name'] }}</strong></td>
                                <td class="dm-num" data-label="Basic+Allow">{{ $p['basic'] }} + {{ $p['allowances'] }}</td>
                                <td class="dm-num" data-label="Overtime">{{ $p['overtime'] }}</td><td class="dm-num" data-label="Bonus">{{ $p['bonus'] }}</td>
                                <td class="dm-num" data-label="Deductions">{{ $p['deductions'] }}</td><td class="dm-num" data-label="Advance">{{ $p['advance'] }}</td>
                                <td data-label="Absent/Late">{{ $p['absent'] }}/{{ $p['late'] }}</td>
                                <td class="dm-num" data-label="Net"><strong>{{ $p['net'] }}</strong></td>
                                <td data-label="Status"><span class="dm-pill">{{ $p['status'] }}</span></td>
                                <td data-label="Adjust">@if ($p['status'] === 'released')<span class="dm-note">Done</span>@else<form method="POST" action="{{ url('/payslips/'.$p['id'].'/adjust') }}">@csrf
                                    <select name="type" aria-label="Adjust type, payslip of {{ $p['name'] }}, {{ $run['month'] }}"><option value="bonus">Bonus</option><option value="deduction">Deduction</option><option value="commission">Commission</option></select>
                                    <input name="amount" type="number" inputmode="decimal" step="0.01" min="0.01" max="9999999999.99" placeholder="Amount" required aria-label="Adjust amount, payslip of {{ $p['name'] }}, {{ $run['month'] }}">
                                    <input name="reason" placeholder="Reason" required maxlength="500" aria-label="Adjust reason, payslip of {{ $p['name'] }}, {{ $run['month'] }}">
                                    <button class="dm-btn" type="submit" aria-label="Apply adjustment, payslip of {{ $p['name'] }}, {{ $run['month'] }}">Apply</button></form>
                                    <form method="POST" action="{{ url('/payslips/'.$p['id'].'/hold') }}">@csrf
                                    <input type="hidden" name="hold" value="{{ $p['status'] === 'held' ? 0 : 1 }}">
                                    <button class="dm-btn" type="submit" aria-label="{{ $p['status'] === 'held' ? 'Unhold' : 'Hold' }} payslip of {{ $p['name'] }}, {{ $run['month'] }}">{{ $p['status'] === 'held' ? 'Unhold' : 'Hold' }}</button></form>@endif</td></tr>
                        @endforeach
                        </tbody></table></div>
                @endforeach
            @endif
            <h3>My payslips</h3>
            @if (empty($ownPayslips))
                <div class="dm-empty">No payslip yet.</div>
            @else
                <div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">My payslips</caption>
                    <thead><tr><th scope="col">Month</th><th scope="col">Basic+Allow</th><th scope="col">Overtime</th><th scope="col">Bonus</th><th scope="col">Deductions</th><th scope="col">Advance</th><th scope="col">Net</th><th scope="col">Status</th></tr></thead>
                    <tbody>@foreach ($ownPayslips as $p)<tr><td data-label="Month">{{ $p['month'] }}</td><td class="dm-num" data-label="Basic+Allow">{{ $p['basic'] }} + {{ $p['allowances'] }}</td><td class="dm-num" data-label="Overtime">{{ $p['overtime'] }}</td><td class="dm-num" data-label="Bonus">{{ $p['bonus'] }}</td><td class="dm-num" data-label="Deductions">{{ $p['deductions'] }}</td><td class="dm-num" data-label="Advance">{{ $p['advance'] }}</td><td class="dm-num" data-label="Net"><strong>{{ $p['net'] }}</strong></td><td data-label="Status"><span class="dm-pill">{{ $p['status'] }}</span></td></tr>@endforeach</tbody>
                </table></div>
            @endif
        </section>
    </div>
</x-filament-panels::page>
