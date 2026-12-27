<x-filament-panels::page>
    <div class="dm-home">
        <section class="dm-section" aria-label="Salary and payroll">
            <div class="dm-live-head"><h3>Salary &amp; Payroll · Money</h3>
                <span class="dm-pill dm-pill-gold">{{ $isManager ? 'OM 100% control' : 'My payslips only' }}</span></div>
            @if (session('money_status'))<p class="dm-note">{{ session('money_status') }}</p>@endif
            @if (session('money_error'))<p class="dm-note dm-note-error">{{ session('money_error') }}</p>@endif
            @if (! $available)
                <div class="dm-empty">Salary is starting. It will appear once the database update runs.</div>
            @elseif ($isManager)
                <h4>Salary structure (OM sets)</h4>
                <form method="POST" action="{{ url('/salary/structures') }}" class="dm-form-grid">
                    @csrf
                    <select name="user_id" required>@foreach ($staff as $person)<option value="{{ $person['id'] }}">{{ $person['name'] }}</option>@endforeach</select>
                    <input name="basic" type="number" step="0.01" min="0" required placeholder="Basic BDT">
                    <input name="allowances_total" type="number" step="0.01" min="0" placeholder="Allowances total">
                    <input name="overtime_rate_per_hour" type="number" step="0.01" min="0" placeholder="Overtime / hour">
                    <input name="deductions_total" type="number" step="0.01" min="0" placeholder="Fixed deductions">
                    <select name="mode"><option value="">Mode: config default</option><option value="fixed">Fixed</option><option value="attendance">Attendance deduction</option></select>
                    <button type="submit" class="dm-btn dm-btn-primary">Save structure</button>
                </form>
                @if (! empty($structures))
                    <div class="dm-table-wrap"><table class="dm-table">
                        <thead><tr><th>Person</th><th>Basic</th><th>Allowances</th><th>OT/hour</th><th>Deductions</th><th>Mode</th></tr></thead>
                        <tbody>@foreach ($structures as $s)<tr><td><strong>{{ $s['name'] }}</strong></td><td class="dm-num">{{ $s['basic'] }}</td><td class="dm-num">{{ $s['allowances_total'] }}</td><td class="dm-num">{{ $s['overtime_rate_per_hour'] }}</td><td class="dm-num">{{ $s['deductions_total'] }}</td><td>{{ $s['mode'] }}</td></tr>@endforeach</tbody>
                    </table></div>
                @endif
                <h4>Payroll run</h4>
                <form method="POST" action="{{ url('/payroll/generate') }}" class="dm-form-grid">
                    @csrf
                    <input name="month" type="month" value="{{ $currentMonth }}" required>
                    <button type="submit" class="dm-btn dm-btn-primary">Generate from attendance</button>
                </form>
                @foreach ($runs as $run)
                    <div class="dm-live-head"><strong>{{ $run['month'] }} · {{ $run['status'] }} · Total {{ $run['total'] }}</strong>
                        <span>
                            <form method="POST" action="{{ url('/payroll/'.$run['id'].'/approve') }}" style="display:inline">@csrf<button class="dm-btn" type="submit">Approve</button></form>
                            <form method="POST" action="{{ url('/payroll/'.$run['id'].'/release') }}" style="display:inline">@csrf
                                <input name="password" type="password" placeholder="Password" required autocomplete="current-password">
                                <button class="dm-btn dm-btn-primary" type="submit">Release salary</button></form>
                        </span></div>
                    <div class="dm-table-wrap"><table class="dm-table">
                        <thead><tr><th>Person</th><th>Basic+Allow</th><th>Overtime</th><th>Bonus</th><th>Deductions</th><th>Advance</th><th>Absent/Late</th><th>Net</th><th>Status</th><th>Adjust</th></tr></thead>
                        <tbody>
                        @foreach ($run['payslips'] as $p)
                            <tr><td><strong>{{ $p['name'] }}</strong></td>
                                <td class="dm-num">{{ $p['basic'] }} + {{ $p['allowances'] }}</td>
                                <td class="dm-num">{{ $p['overtime'] }}</td><td class="dm-num">{{ $p['bonus'] }}</td>
                                <td class="dm-num">{{ $p['deductions'] }}</td><td class="dm-num">{{ $p['advance'] }}</td>
                                <td>{{ $p['absent'] }}/{{ $p['late'] }}</td>
                                <td class="dm-num"><strong>{{ $p['net'] }}</strong></td>
                                <td><span class="dm-pill">{{ $p['status'] }}</span></td>
                                <td><form method="POST" action="{{ url('/payslips/'.$p['id'].'/adjust') }}">@csrf
                                    <select name="type"><option value="bonus">Bonus</option><option value="deduction">Deduction</option><option value="commission">Commission</option></select>
                                    <input name="amount" type="number" step="0.01" min="0.01" placeholder="Amount" required>
                                    <input name="reason" placeholder="Reason" required>
                                    <button class="dm-btn" type="submit">Apply</button></form>
                                    <form method="POST" action="{{ url('/payslips/'.$p['id'].'/hold') }}">@csrf
                                    <input type="hidden" name="hold" value="{{ $p['status'] === 'held' ? 0 : 1 }}">
                                    <button class="dm-btn" type="submit">{{ $p['status'] === 'held' ? 'Unhold' : 'Hold' }}</button></form></td></tr>
                        @endforeach
                        </tbody></table></div>
                @endforeach
            @endif
            <h4>My payslips</h4>
            @if (empty($ownPayslips))
                <div class="dm-empty">No payslip yet.</div>
            @else
                <div class="dm-table-wrap"><table class="dm-table">
                    <thead><tr><th>Month</th><th>Basic+Allow</th><th>Overtime</th><th>Bonus</th><th>Deductions</th><th>Advance</th><th>Net</th><th>Status</th></tr></thead>
                    <tbody>@foreach ($ownPayslips as $p)<tr><td>{{ $p['month'] }}</td><td class="dm-num">{{ $p['basic'] }} + {{ $p['allowances'] }}</td><td class="dm-num">{{ $p['overtime'] }}</td><td class="dm-num">{{ $p['bonus'] }}</td><td class="dm-num">{{ $p['deductions'] }}</td><td class="dm-num">{{ $p['advance'] }}</td><td class="dm-num"><strong>{{ $p['net'] }}</strong></td><td><span class="dm-pill">{{ $p['status'] }}</span></td></tr>@endforeach</tbody>
                </table></div>
            @endif
        </section>
    </div>
</x-filament-panels::page>
