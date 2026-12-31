<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <section class="dm-section" aria-label="Attendance">
            <div class="dm-live-head">
                <h2>{{ $isManager ? 'Team attendance' : 'My attendance' }} · {{ $selectedDate }}</h2><p class="dm-note">Check in and out whenever needed. Each work interval is recorded. Pick a date to see past days.</p>
                <span class="dm-live-actions">
                    <form method="GET" action="{{ url()->current() }}" aria-label="Attendance date">
                        <input type="date" name="date" value="{{ $selectedDate }}" max="{{ now('Asia/Dhaka')->toDateString() }}" class="dm-input" aria-label="Attendance date">
                        <button type="submit" class="dm-btn">View</button>
                    </form>
                    {{-- V124: export dekha month er-i hobe, current month er na. --}}
                    <a class="dm-btn" href="{{ route('exports.download', ['type' => 'attendance', 'from' => \Carbon\Carbon::parse($selectedDate)->startOfMonth()->toDateString(), 'to' => \Carbon\Carbon::parse($selectedDate)->endOfMonth()->toDateString()]) }}">{{ $isManager ? 'Export CSV' : 'My CSV' }} ({{ $monthLabel }})</a>
                </span>
            </div>

            @if (session('attendance_status'))
                <p class="dm-note" role="status">{{ session('attendance_status') }}</p>
            @endif
            @if (session('attendance_error'))<p class="dm-note dm-note-error" role="alert">{{ session('attendance_error') }}</p>@endif
            @if (session('approval_status'))<p class="dm-note" role="status">{{ session('approval_status') }}</p>@endif
            @if (session('approval_error'))<p class="dm-note dm-note-error" role="alert">{{ session('approval_error') }}</p>@endif
            @if ($available)
                <p class="dm-task-actions">
                    @if ($ownToday['checked_in'] ?? false)
                        <span class="dm-note">@if ($ownToday['open_prior'] ?? false)Still checked in from {{ $ownToday['open_since_label'] }} at {{ $ownToday['in_at'] }} — check out first, then check in for today.@else Checked in {{ $ownToday['in_at'] }}.@endif{{ ($ownToday['on_break'] ?? false) ? ' On break now.' : '' }}</span>
                        @if ($ownToday['on_break'] ?? false)
                            <form method="POST" action="{{ route('attendance.break.end') }}">@csrf<button class="dm-btn dm-btn-primary" type="submit">End break</button></form>
                        @else
                            <form method="POST" action="{{ route('attendance.break.start') }}">@csrf<button class="dm-btn" type="submit">Start break</button></form>
                        @endif
                        <form method="POST" action="{{ route('attendance.check-out') }}">@csrf<button class="dm-btn" type="submit">Check-out</button></form>
                    @else
                        @if ($ownToday['checked_out'] ?? false)
                            <span class="dm-note">Checked out {{ $ownToday['out_at'] }}. Check in again whenever needed.</span>
                        @endif
                        <form method="POST" action="{{ route('attendance.check-in') }}">@csrf<button class="dm-btn dm-btn-primary" type="submit">Check-in now</button></form>
                    @endif
                </p>
            @endif

            @if (! $available)
                <div class="dm-empty">Coming soon.</div>
            @elseif ($isManager)
                @if (empty($rows))
                    <div class="dm-empty">No staff users yet.</div>
                @else
                    <div class="dm-table-wrap">
                        <table class="dm-table"><caption class="dm-sr-only">Attendance for the selected date</caption>
                            <thead>
                                <tr><th scope="col">Person</th><th scope="col">Status</th><th scope="col">Check-in</th><th scope="col">Check-out</th><th scope="col">Sessions</th><th scope="col">Late</th><th scope="col">Worked</th><th scope="col">Break</th><th scope="col">Overtime</th><th scope="col">Correct</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr>
                                        <td data-label="Person"><strong>{{ $row['name'] }}</strong><small>{{ $row['designation'] }}</small></td>
                                        <td data-label="Status"><span class="dm-pill dm-pill-{{ $row['status'] }}">{{ str_replace('_', ' ', $row['status']) }}</span></td>
                                        <td data-label="Check-in">{{ $row['check_in'] }}</td>
                                        <td data-label="Check-out">{{ $row['check_out'] }}</td>
                                        <td data-label="Sessions">
                                            @if (! empty($row['intervals']))
                                                <details class="dm-extra">
                                                    <summary aria-label="Show sessions for {{ $row['name'] }}">{{ count($row['intervals']) }} {{ count($row['intervals']) === 1 ? 'session' : 'sessions' }}</summary>
                                                    <ol class="dm-attendance-intervals">
                                                        @foreach ($row['intervals'] as $interval)
                                                            <li>{{ $interval['check_in'] }} – {{ $interval['check_out'] }}</li>
                                                        @endforeach
                                                    </ol>
                                                </details>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td data-label="Late">{{ $row['late_minutes'] > 0 ? $row['late_minutes'].'m' : '—' }}</td>
                                        <td data-label="Worked">{{ $row['worked'] }}</td>
                                        <td data-label="Break">{{ $row['break'] }}</td>
                                        <td data-label="Overtime">{{ $row['overtime'] }}</td>
                                        @php $dmOldCorrect = old('_form') === 'correct-'.$row['user_id'] && old('work_date') === $selectedDate; @endphp
                                        <td data-label="Correct"><details class="dm-extra" @if ($dmOldCorrect) open @endif><summary aria-label="Correct attendance for {{ $row['name'] }}">Correct</summary>
                                        <form method="POST" action="{{ route('attendance.correct') }}" class="dm-form" onsubmit="return confirm('Save attendance correction?')">@csrf
                                        <input type="hidden" name="_form" value="correct-{{ $row['user_id'] }}">
                                        <input type="hidden" name="user_id" value="{{ $row['user_id'] }}">
                                        <input type="hidden" name="work_date" value="{{ $selectedDate }}">
                                        <label>Check-in <input type="datetime-local" name="check_in_at" value="{{ $dmOldCorrect ? old('check_in_at') : $row['check_in_value'] }}" class="dm-input" aria-label="Check-in time for {{ $row['name'] }}"></label>
                                        <label>Check-out <input type="datetime-local" name="check_out_at" value="{{ $dmOldCorrect ? old('check_out_at') : $row['check_out_value'] }}" class="dm-input" aria-label="Check-out time for {{ $row['name'] }}"></label>
                                        <select name="status" class="dm-input" aria-label="Status for {{ $row['name'] }}"><option value="" @selected($dmOldCorrect && ! old('status'))>Status (keep)</option>
                                        {{-- V115: current status pre-selected thakle check-in correction e late/present auto hoto na. Default keep. --}}@foreach (['present', 'late', 'absent', 'leave', 'half_day'] as $st)<option value="{{ $st }}" @selected($dmOldCorrect && old('status') === $st)>{{ ucwords(str_replace('_', ' ', $st)) }}</option>@endforeach</select>
                                        <input name="reason" required maxlength="500" placeholder="Reason" aria-label="Correction reason for {{ $row['name'] }}" class="dm-input" value="{{ $dmOldCorrect ? old('reason') : '' }}">
                                        <button type="submit" class="dm-btn dm-btn-primary" aria-label="Save correction for {{ $row['name'] }}">Save correction</button></form></details></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @else
                @if (empty($ownHistory))
                    <div class="dm-empty">No attendance this month yet.</div>
                @else
                    <div class="dm-table-wrap">
                        <table class="dm-table"><caption class="dm-sr-only">My attendance history this month</caption>
                            <thead>
                                <tr><th scope="col">Date</th><th scope="col">Status</th><th scope="col">Check-in</th><th scope="col">Check-out</th><th scope="col">Sessions</th><th scope="col">Late</th><th scope="col">Worked</th><th scope="col">Overtime</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($ownHistory as $row)
                                    <tr>
                                        <td data-label="Date">{{ $row['date'] }}</td>
                                        <td data-label="Status"><span class="dm-pill dm-pill-{{ $row['status'] }}">{{ str_replace('_', ' ', $row['status']) }}</span></td>
                                        <td data-label="Check-in">{{ $row['check_in'] }}</td>
                                        <td data-label="Check-out">{{ $row['check_out'] }}</td>
                                        <td data-label="Sessions">
                                            @if (! empty($row['intervals']))
                                                <details class="dm-extra">
                                                    <summary aria-label="Show my sessions for {{ $row['date'] }}">{{ count($row['intervals']) }} {{ count($row['intervals']) === 1 ? 'session' : 'sessions' }}</summary>
                                                    <ol class="dm-attendance-intervals">
                                                        @foreach ($row['intervals'] as $interval)
                                                            <li>{{ $interval['check_in'] }} – {{ $interval['check_out'] }}</li>
                                                        @endforeach
                                                    </ol>
                                                </details>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td data-label="Late">{{ $row['late_minutes'] > 0 ? $row['late_minutes'].'m' : '—' }}</td>
                                        <td data-label="Worked">{{ $row['worked'] }}</td>
                                        <td data-label="Overtime">{{ $row['overtime'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
        </section>

        @if ($available && ! empty($monthSummary))
            <section class="dm-section" aria-label="Month summary">
                <h2>{{ $monthLabel }} summary</h2>
                <div class="dm-table-wrap">
                    <table class="dm-table"><caption class="dm-sr-only">Month attendance summary</caption>
                        <thead>
                            <tr><th scope="col">Person</th><th scope="col">Present days</th><th scope="col">Late days</th><th scope="col">Leave days</th><th scope="col">Worked</th><th scope="col">Overtime</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($monthSummary as $row)
                                <tr>
                                    <td data-label="Person"><strong>{{ $row['name'] }}</strong></td>
                                    <td data-label="Present days">{{ $row['present_days'] }}</td>
                                    <td data-label="Late days">{{ $row['late_days'] }}</td>
                                    <td data-label="Leave days">{{ $row['leave_days'] }}</td>
                                    <td data-label="Worked">{{ $row['worked'] }}</td>
                                    <td data-label="Overtime">{{ $row['overtime'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="dm-note">Shift, weekly off and late-grace rules are current defaults and can be changed once locked.</p>
            </section>
        @endif

        @if ($available)
            <section class="dm-section" aria-label="Leave and overtime">
                <h2>Leave request</h2>
                <p class="dm-note">Send to Operation Manager for approval.</p>
                @php $dmOldLeave = old('_form') === 'leave-request'; @endphp
                <form method="POST" action="{{ route('leave-requests.store') }}" class="dm-form">
                    @csrf
                    <input type="hidden" name="_form" value="leave-request">
                    <span class="dm-form-inline">
                        <select name="type" class="dm-input" aria-label="Leave type">
                            @foreach (['casual', 'sick', 'earned', 'unpaid', 'other'] as $type)
                                <option value="{{ $type }}" @selected($dmOldLeave && old('type') === $type)>{{ ucfirst($type) }}</option>
                            @endforeach
                        </select>
                        <input name="from_date" type="date" class="dm-input" required aria-label="Leave from" value="{{ $dmOldLeave ? old('from_date') : '' }}">
                        <input name="to_date" type="date" class="dm-input" aria-label="Leave to" value="{{ $dmOldLeave ? old('to_date') : '' }}">
                    </span>
                    <input name="reason" class="dm-input" placeholder="Reason" maxlength="500" aria-label="Leave reason" value="{{ $dmOldLeave ? old('reason') : '' }}">
                    <button type="submit" class="dm-btn">Request leave</button>
                </form>

                <h2 class="dm-subhead">Overtime request</h2>
                @php $dmOldOvertime = old('_form') === 'overtime-request'; @endphp
                <form method="POST" action="{{ route('overtime-requests.store') }}" class="dm-form">
                    @csrf
                    <input type="hidden" name="_form" value="overtime-request">
                    <span class="dm-form-inline">
                        <input name="work_date" type="date" class="dm-input" required aria-label="Overtime date" value="{{ $dmOldOvertime ? old('work_date') : '' }}">
                        <input name="minutes" type="number" inputmode="numeric" min="1" max="1440" class="dm-input" required placeholder="Minutes" aria-label="Overtime minutes" value="{{ $dmOldOvertime ? old('minutes') : '' }}">
                    </span>
                    <input name="reason" class="dm-input" placeholder="Reason" maxlength="500" aria-label="Overtime reason" value="{{ $dmOldOvertime ? old('reason') : '' }}">
                    <button type="submit" class="dm-btn">Request overtime</button>
                </form>
            </section>
        @endif
    </div>
</x-filament-panels::page>
