<x-filament-panels::page>
    <div class="dm-home">
        <section class="dm-section" aria-label="Attendance">
            <div class="dm-live-head">
                <h3>{{ $isManager ? 'Team attendance' : 'My attendance' }} · {{ $selectedDate }}</h3>
                <span class="dm-live-actions">
                    <form method="GET" action="{{ url()->current() }}">
                        <input type="date" name="date" value="{{ $selectedDate }}" class="dm-btn" aria-label="Attendance date">
                        <button type="submit" class="dm-btn">View</button>
                    </form>
                    <a class="dm-btn" href="{{ route('exports.download', 'attendance') }}">Export CSV</a>
                </span>
            </div>

            @if (session('attendance_status'))
                <p class="dm-note">{{ session('attendance_status') }}</p>
            @endif
            @if (session('attendance_error'))
                <p class="dm-note dm-note-error">{{ session('attendance_error') }}</p>
            @endif

            @if (! $available)
                <div class="dm-empty">Attendance is starting. It will appear here once the database update runs.</div>
            @elseif ($isManager)
                @if (empty($rows))
                    <div class="dm-empty">No staff users yet.</div>
                @else
                    <div class="dm-table-wrap">
                        <table class="dm-table">
                            <thead>
                                <tr><th>Person</th><th>Status</th><th>Check-in</th><th>Check-out</th><th>Late</th><th>Worked</th><th>Break</th><th>Overtime</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr>
                                        <td><strong>{{ $row['name'] }}</strong><small>{{ $row['designation'] }}</small></td>
                                        <td><span class="dm-pill dm-pill-{{ $row['status'] }}">{{ str_replace('_', ' ', $row['status']) }}</span></td>
                                        <td>{{ $row['check_in'] }}</td>
                                        <td>{{ $row['check_out'] }}</td>
                                        <td>{{ $row['late_minutes'] > 0 ? $row['late_minutes'].'m' : '—' }}</td>
                                        <td>{{ $row['worked'] }}</td>
                                        <td>{{ $row['break'] }}</td>
                                        <td>{{ $row['overtime'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @else
                @if (empty($ownHistory))
                    <div class="dm-empty">No attendance recorded this month yet. Check in from the Overview.</div>
                @else
                    <div class="dm-table-wrap">
                        <table class="dm-table">
                            <thead>
                                <tr><th>Date</th><th>Status</th><th>Check-in</th><th>Check-out</th><th>Late</th><th>Worked</th><th>Overtime</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($ownHistory as $row)
                                    <tr>
                                        <td>{{ $row['date'] }}</td>
                                        <td><span class="dm-pill dm-pill-{{ $row['status'] }}">{{ str_replace('_', ' ', $row['status']) }}</span></td>
                                        <td>{{ $row['check_in'] }}</td>
                                        <td>{{ $row['check_out'] }}</td>
                                        <td>{{ $row['late_minutes'] > 0 ? $row['late_minutes'].'m' : '—' }}</td>
                                        <td>{{ $row['worked'] }}</td>
                                        <td>{{ $row['overtime'] }}</td>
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
                <h3>{{ $monthLabel }} summary</h3>
                <div class="dm-table-wrap">
                    <table class="dm-table">
                        <thead>
                            <tr><th>Person</th><th>Present days</th><th>Late days</th><th>Leave days</th><th>Worked</th><th>Overtime</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($monthSummary as $row)
                                <tr>
                                    <td><strong>{{ $row['name'] }}</strong></td>
                                    <td>{{ $row['present_days'] }}</td>
                                    <td>{{ $row['late_days'] }}</td>
                                    <td>{{ $row['leave_days'] }}</td>
                                    <td>{{ $row['worked'] }}</td>
                                    <td>{{ $row['overtime'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="dm-note">Shift, weekly off and late-grace rules are current defaults and can be changed once locked.</p>
            </section>
        @endif
    </div>
</x-filament-panels::page>
