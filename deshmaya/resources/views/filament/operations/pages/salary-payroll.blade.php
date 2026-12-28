<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <section class="dm-section" aria-label="Salary and payroll">
            <div class="dm-live-head"><h3>Salary &amp; Payroll · Money</h3>
                <span class="dm-pill dm-pill-gold">{{ $isManager ? 'OM 100% control' : 'My payslips only' }}</span></div>
            @if (session('money_status'))<p class="dm-note">{{ session('money_status') }}</p>@endif
            @if (session('money_error'))<p class="dm-note dm-note-error">{{ session('money_error') }}</p>@endif
            @if (! $available)
                <div class="dm-empty">Coming soon.</div>
            @elseif ($isManager)
                <h4>Salary structure (OM sets)</h4>
                <form method="POST" action="{{ url('/salary/structures') }}" class="dm-form-grid">
                    @csrf
                    <select name="user_id" required aria-label="Person"><option value="">Select person…</option>@foreach ($staff as $person)<option value="{{ $person['id'] }}">{{ $person['name'] }}</option>@endforeach</select>
                    <input name="basic" type="number" step="0.01" min="0" required placeholder="Basic BDT" aria-label="Basic BDT" value="{{ old('basic') }}">
                    <input name="allowances_total" type="number" step="0.01" min="0" placeholder="Allowances total" aria-label="Allowances total" value="{{ old('allowances_total') }}">
                    <input name="overtime_rate_per_hour" type="number" step="0.01" min="0" placeholder="Overtime / hour" aria-label="Overtime / hour" value="{{ old('overtime_rate_per_hour') }}">
                    <input name="deductions_total" type="number" step="0.01" min="0" placeholder="Fixed deductions" aria-label="Fixed deductions" value="{{ old('deductions_total') }}">
                    <select name="mode" aria-label="Mode"><option value="">Mode: config default</option><option value="fixed">Fixed</option><option value="attendance">Attendance deduction</option></select>
                    <button type="submit" class="dm-btn dm-btn-primary">Save structure</button>
                </form>
                @if (empty($structures))<div class="dm-empty">No salary structure yet.</div>@endif
                @if (! empty($structures))
                    <div class="dm-table-wrap"><table class="dm-table">
                        <thead><tr><th scope="col">Person</th><th scope="col">Basic</th><th scope="col">Allowances</th><th scope="col">OT/hour</th><th scope="col">Deductions</th><th scope="col">Mode</th></tr></thead>
                        <tbody>@foreach ($structures as $s)<tr><td data-label="Person"><strong>{{ $s['name'] }}</strong></td><td class="dm-num" data-label="Basic">{{ $s['basic'] }}</td><td class="dm-num" data-label="Allowances">{{ $s['allowances_total'] }}</td><td class="dm-num" data-label="OT/hour">{{ $s['overtime_rate_per_hour'] }}</td><td class="dm-num" data-label="Deductions">{{ $s['deductions_total'] }}</td><td data-label="Mode">{{ $s['mode'] }}</td></tr>@endforeach</tbody>
                    </table></div>
                @endif
                <h4>Payroll run</h4>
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
                            <form method="POST" action="{{ url('/payroll/'.$run['id'].'/approve') }}" style="display:inline">@csrf<button class="dm-btn" type="submit">Approve</button></form>
                            @endif
                            @if ($run['status'] !== 'released')
                            <form method="POST" action="{{ url('/payroll/'.$run['id'].'/release') }}" style="display:inline" onsubmit="return confirm('Release salary {{ $run['month'] }} · Total {{ $run['total'] }}?')">@csrf
                                <input name="password" type="password" placeholder="Password" required autocomplete="current-password" aria-label="Password">
                                <button class="dm-btn dm-btn-primary" type="submit">Release salary</button></form>
                            @else<span class="dm-pill dm-pill-approved">Released</span>@endif
                        </span></div>
                    <div class="dm-table-wrap"><table class="dm-table">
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
                                    <select name="type" aria-label="Type"><option value="bonus">Bonus</option><option value="deduction">Deduction</option><option value="commission">Commission</option></select>
                                    <input name="amount" type="number" step="0.01" min="0.01" placeholder="Amount" required aria-label="Amount">
                                    <input name="reason" placeholder="Reason" required maxlength="500" aria-label="Reason">
                                    <button class="dm-btn" type="submit">Apply</button></form>
                                    <form method="POST" action="{{ url('/payslips/'.$p['id'].'/hold') }}">@csrf
                                    <input type="hidden" name="hold" value="{{ $p['status'] === 'held' ? 0 : 1 }}">
                                    <button class="dm-btn" type="submit">{{ $p['status'] === 'held' ? 'Unhold' : 'Hold' }}</button></form>@endif</td></tr>
                        @endforeach
                        </tbody></table></div>
                @endforeach
            @endif
            <h4>My payslips</h4>
            @if (empty($ownPayslips))
                <div class="dm-empty">No payslip yet.</div>
            @else
                <div class="dm-table-wrap"><table class="dm-table">
                    <thead><tr><th scope="col">Month</th><th scope="col">Basic+Allow</th><th scope="col">Overtime</th><th scope="col">Bonus</th><th scope="col">Deductions</th><th scope="col">Advance</th><th scope="col">Net</th><th scope="col">Status</th></tr></thead>
                    <tbody>@foreach ($ownPayslips as $p)<tr><td data-label="Month">{{ $p['month'] }}</td><td class="dm-num" data-label="Basic+Allow">{{ $p['basic'] }} + {{ $p['allowances'] }}</td><td class="dm-num" data-label="Overtime">{{ $p['overtime'] }}</td><td class="dm-num" data-label="Bonus">{{ $p['bonus'] }}</td><td class="dm-num" data-label="Deductions">{{ $p['deductions'] }}</td><td class="dm-num" data-label="Advance">{{ $p['advance'] }}</td><td class="dm-num" data-label="Net"><strong>{{ $p['net'] }}</strong></td><td data-label="Status"><span class="dm-pill">{{ $p['status'] }}</span></td></tr>@endforeach</tbody>
                </table></div>
            @endif
        </section>
    </div>
</x-filament-panels::page>
