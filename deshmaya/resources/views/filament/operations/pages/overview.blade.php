<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home dm-theatre" wire:poll.visible.30s="refreshOverview">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <section class="dm-live-strip" aria-label="Overview">
            <div class="dm-live-head"><strong>{{ $greeting }}</strong><span>{{ $dhakaNow }}</span></div>
            <div class="dm-live-head"><strong>Overview</strong><span>@if ($isManagerView ?? false){{ $taskCounts['intake_open'] ?? 0 }} waiting · @endif{{ $actionTotal }} decision · {{ $onlineCount }} online</span>@if ($moneyStrip['is_manager'] ?? false)<a class="dm-btn dm-btn-primary" href="{{ url('/operations/assign-board') }}">+ Create task</a>@endif</div>
            <div class="dm-pulse" role="list" aria-label="Live pulse">
                <span role="listitem"><strong>{{ $onlineCount }}</strong> online</span>
                <span role="listitem"><strong>{{ $checkedInCount }}</strong> checked in</span>
                @if ($isManagerView ?? false)
                <span role="listitem"><strong>{{ $taskCounts['moving'] ?? 0 }}</strong> moving</span>
                <span role="listitem"><strong>{{ $taskCounts['overdue'] ?? 0 }}</strong> overdue</span>
                <span role="listitem"><strong>{{ $taskCounts['intake_open'] ?? 0 }}</strong> intake</span>
                @endif
                <span role="listitem"><strong>{{ $actionCounts['approval'] ?? 0 }}</strong> approvals</span>
                <span role="listitem"><strong>{{ $urgentMessages }}</strong> urgent</span>
            </div>
        </section>


        {{-- Important graphs: real counts only (Fahad, 28 Dec) --}}
        @php
            $demoGraph = request()->boolean('demo') && ($moneyStrip['is_manager'] ?? false); // real data by default; ?demo=1 checks animation
            $graphMax = $demoGraph ? 7 : max(1, $taskCounts['intake_open'] ?? 0, $taskCounts['moving'] ?? 0, $taskCounts['qa'] ?? 0, $taskCounts['blocked'] ?? 0, $taskCounts['overdue'] ?? 0);
            // V189: denominator exact team total, cap-200 list na.
            $teamDenominator = max(1, $teamTotal ?? count($team));
            // V124: exact online count team cap er beshi hole pct 100 charato.
            $onlinePct = max(0, min(100, (int) round($onlineCount * 100 / $teamDenominator)));
            $checkedPct = max(0, min(100, (int) round($checkedInCount * 100 / $teamDenominator)));
            $actionMax = max(1, $actionCounts['approval'] ?? 0, $actionCounts['quality'] ?? 0, $actionCounts['missing_daily_update'] ?? 0, $actionCounts['urgent_message'] ?? 0);
        @endphp
        <section class="dm-graphs" aria-label="Important graphs">
            <article class="dm-card dm-graph" data-tooltip="Live work flow">
                <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-8M22 20H2"/></svg>Work flow graph</h2>
                <p class="dm-note">Where work is now, intake to quality @if ($demoGraph) · <strong>Demo data — animation check</strong> @endif</p>
                @if (! ($isManagerView ?? false))
                    <div class="dm-empty">Manager view — team work flow graph is for the Operation Manager. Your tasks are in My Tasks.</div>
                @else
                @foreach ($demoGraph ? [['Intake', 7, ''], ['Moving', 5, ''], ['Quality', 3, ''], ['Blocked', 2, 'dm-bar-warn'], ['Overdue', 1, 'dm-bar-alert']] : [['Intake', $taskCounts['intake_open'] ?? 0, ''], ['Moving', $taskCounts['moving'] ?? 0, ''], ['Quality', $taskCounts['qa'] ?? 0, ''], ['Blocked', $taskCounts['blocked'] ?? 0, 'dm-bar-warn'], ['Overdue', $taskCounts['overdue'] ?? 0, 'dm-bar-alert']] as [$label, $value, $tone])
                    <div class="dm-bar-row"><span>{{ $label }}</span><span class="dm-bar"><i class="{{ $tone }}" style="width: {{ (int) round($value * 100 / $graphMax) }}%"></i></span><strong>{{ $value }}</strong></div>
                @endforeach
                @endif
            </article>
            <article class="dm-card dm-graph" data-tooltip="Team activity">
                <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/></svg>Team activity</h2>
                <p class="dm-note">{{ $teamTotal ?? count($team) }} team member · heartbeat every 5 minutes</p>
                <div class="dm-donut-wrap">
                    <div class="dm-donut" style="background: conic-gradient(#22b573 0 {{ $onlinePct }}%, #cdeeda {{ $onlinePct }}% 100%)"><b>{{ $onlinePct }}%</b></div>
                    <div class="dm-legend">
                        <span>{{ $onlineCount }} online now</span>
                        <span class="dm-leg-soft">{{ $checkedInCount }} checked in ({{ $checkedPct }}%)</span>
                        @if ($isManagerView ?? false)<span class="dm-leg-missing">{{ $missingCheckInCount }} missing check-in</span>@endif
                    </div>
                </div>
            </article>
            <article class="dm-card dm-graph" data-tooltip="Decision queue">
                <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v3M12 18v3M3 12h3M18 12h3M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z"/></svg>Decision graph</h2>
                <p class="dm-note">Approvals, quality, missing updates</p>
                @foreach (array_filter([['Approvals', $actionCounts['approval'] ?? 0, ''], ($isManagerView ?? false) ? ['Quality', $actionCounts['quality'] ?? 0, ''] : null, ['Missing update', $actionCounts['missing_daily_update'] ?? 0, 'dm-bar-warn'], ['Urgent msg', $actionCounts['urgent_message'] ?? 0, 'dm-bar-alert']]) as [$label, $value, $tone])
                    <div class="dm-bar-row"><span>{{ $label }}</span><span class="dm-bar"><i class="{{ $tone }}" style="width: {{ (int) round($value * 100 / $actionMax) }}%"></i></span><strong>{{ $value }}</strong></div>
                @endforeach
            </article>
        </section>

        {{-- Gold money strip (Step 8): OM all money; others own payslip --}}
        <section class="dm-section dm-money-strip" aria-label="Money">
            <div class="dm-live-head"><h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7h18v10H3zM3 10h18M7 15h4"/></svg>Money</h2><span class="dm-pill dm-pill-gold">{{ $moneyStrip['is_manager'] ? 'Manager' : 'My salary' }}</span></div>
            <div class="dm-grid">
                @if ($moneyStrip['is_manager'])
                    <a class="dm-card dm-money-card" href="{{ url('/operations/payments') }}">
                        <span class="dm-label">To pay</span>
                        <div class="dm-kpi dm-num">{{ $moneyStrip['due_total'] }}</div>
                        <p>{{ $moneyStrip['due_count'] }} to pay · to receive {{ $moneyStrip['due_in_total'] ?? 'BDT 0.00' }} ({{ $moneyStrip['due_in_count'] ?? 0 }}).</p>
                        <span class="dm-card-action">Open payments →</span></a>
                    <a class="dm-card dm-money-card" href="{{ url('/operations/salary-payroll') }}">
                        <span class="dm-label">Payroll this month</span>
                        <div class="dm-kpi">{{ $moneyStrip['payroll_status'] }}</div>
                        <p>Generate, adjust, approve, release with password.</p>
                        <span class="dm-card-action">Open salary →</span></a>
                    <a class="dm-card dm-money-card" href="{{ url('/operations/advances') }}">
                        <span class="dm-label">Advance outstanding</span>
                        <div class="dm-kpi dm-num">{{ $moneyStrip['advance_outstanding'] }}</div>
                        <p>Auto-adjusts from next payroll release.</p>
                        <span class="dm-card-action">Open advances →</span></a>
                @else
                    <a class="dm-card dm-money-card" href="{{ url('/operations/salary-payroll') }}">
                        <span class="dm-label">My payslip</span>
                        <div class="dm-kpi">{{ $moneyStrip['own_payslip'] }}</div>
                        <p>Only your own salary is visible to you.</p>
                        <span class="dm-card-action">Open my payslips →</span></a>
                @endif
            </div>
        </section>

        {{-- Own attendance --}}
        <section class="dm-section dm-attendance-strip" aria-label="My attendance today">
            <div class="dm-live-head">
                <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21a9 9 0 1 1 0-18 9 9 0 0 1 0 18zM12 7v5l3 2"/></svg>My day</h2>
                <span class="dm-live-actions">
                    @if (! $ownAttendance['available'])
                        <span class="dm-note">Attendance is starting</span>
                    @elseif ($ownAttendance['checked_out'])
                        <span class="dm-pill dm-pill-present">Checked out · {{ $ownAttendance['hours_today_label'] }}</span>
                    @elseif ($ownAttendance['checked_in'])
                        @if ($ownAttendance['on_break'])
                            <form method="POST" action="{{ route('attendance.break.end') }}">@csrf<button type="submit" class="dm-btn dm-btn-primary">End break</button></form>
                        @else
                            <form method="POST" action="{{ route('attendance.break.start') }}">@csrf<button type="submit" class="dm-btn">Start break</button></form>
                        @endif
                        <form method="POST" action="{{ route('attendance.check-out') }}">@csrf<button type="submit" class="dm-btn">Check out</button></form>
                    @else
                        <form method="POST" action="{{ route('attendance.check-in') }}">@csrf<button type="submit" class="dm-btn dm-btn-primary">Check in</button></form>
                    @endif
                    <form method="POST" action="{{ route('presence.status') }}">
                        @csrf
                        <input type="hidden" name="status" value="{{ $ownPresence === 'away' ? 'online' : 'away' }}">
                        <button type="submit" class="dm-btn">{{ $ownPresence === 'away' ? 'Back online' : 'Set away' }}</button>
                    </form>
                    <a class="dm-btn" href="{{ url()->current() }}">Refresh</a>
                </span>
            </div>
            <p class="dm-note">
                {{ $ownAttendance['check_in_label'] }} · {{ $ownAttendance['hours_today_label'] }} today
                @if ($ownAttendance['late_minutes'] > 0)
                    · <span class="dm-pill dm-pill-late">Late {{ $ownAttendance['late_minutes'] }}m</span>
                @endif
                @if ($ownAttendance['on_break']) · On break @endif
            </p>
            @if (session('attendance_status'))<p class="dm-note" role="status">{{ session('attendance_status') }}</p>@endif
            @if (session('attendance_error'))<p class="dm-note dm-note-error" role="alert">{{ session('attendance_error') }}</p>@endif
            @if (session('task_status'))<p class="dm-note" role="status">{{ session('task_status') }}</p>@endif
            @if (session('task_error'))<p class="dm-note dm-note-error" role="alert">{{ session('task_error') }}</p>@endif
            @if (session('daily_update_status'))<p class="dm-note" role="status">{{ session('daily_update_status') }}</p>@endif
            @if (session('approval_status'))<p class="dm-note" role="status">{{ session('approval_status') }}</p>@endif
            @if (session('quality_status'))<p class="dm-note" role="status">{{ session('quality_status') }}</p>@endif
        </section>

        {{-- Team constellation --}}
        <section class="dm-section" aria-label="Live team">
            <div class="dm-live-head">
                <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z"/></svg>Live team now</h2>
                <span class="dm-note">{{ $onlineCount }} online · heartbeat every 5 minutes</span>
            </div>
            @if (($teamTotal ?? 0) > count($team))<p class="dm-note">Showing first 200 of {{ $teamTotal }} team members.</p>@endif
            @if (empty($team))
                <div class="dm-empty">No staff users yet. Add team members and they will appear here with role cards.</div>
            @else
                <div class="dm-team">
                    @foreach ($team as $member)
                        <article class="dm-person dm-constellation dm-presence-card-{{ $member['presence_status'] }}">
                            <span class="dm-avatar" style="background: {{ $member['role_color'] }}; --dm-role: {{ $member['role_color'] }}">
                                @if ($member['photo_url'])
                                    <img src="{{ $member['photo_url'] }}" alt="{{ $member['name'] }}" loading="lazy" decoding="async">
                                @else
                                    {{ $member['initials'] }}
                                @endif
                                <span class="dm-avatar-dot dm-dot-{{ $member['presence_status'] }}" aria-hidden="true"></span>
                            </span>
                            <span class="dm-person-body">
                                <strong>{{ $member['name'] }}</strong>
                                <small>{{ $member['designation'] }}</small>
                                <small><span class="dm-dot dm-dot-{{ $member['presence_status'] }}" aria-hidden="true"></span>{{ $member['presence_label'] }} · {{ $member['last_seen'] }}</small>
                                @if ($member['current_task'])
                                    <small class="dm-current-task">{{ $member['current_task'] }}
                                        @if ($member['task_due_label']) · due {{ $member['task_due_label'] }} @endif</small>
                                    <span class="dm-progress" role="progressbar" aria-valuenow="{{ $member['task_progress'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Task progress: {{ $member['current_task'] }} ({{ $member['name'] }})"><i style="width: {{ $member['task_progress'] }}%"></i></span>
                                    <small>Progress {{ $member['task_progress'] }}%</small>
                                @else
                                    <small>No current task</small>
                                @endif
                                <small>{{ $member['check_in_label'] }} · {{ $member['hours_today_label'] }} today @if ($member['on_break']) · On break @endif
                                    @if ($member['late_minutes'] > 0)<span class="dm-pill dm-pill-late">Late {{ $member['late_minutes'] }}m</span>@endif
                                </small>
                            </span>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        <div class="dm-columns">
            <section class="dm-section" aria-label="Work needed">
                <div class="dm-live-head">
                    <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12h-6l-2 3h-4l-2-3H2M5 5h14l3 7v7H2v-7z"/></svg>Intake river</h2>
                    @if ($isManagerView ?? false)<a class="dm-btn" href="{{ url('/operations/work-intake') }}">Assign work</a>@endif
                </div>
                @forelse ($intakeRiver as $group)
                    <div class="dm-river-row">
                        <span class="dm-river-count">{{ $group['count'] }}</span>
                        <span>
                            <strong>{{ $group['label'] }}</strong>
                            <small>{{ $group['first_title'] }}</small>
                            <small>Oldest {{ $group['oldest_label'] }}</small>
                        </span>
                    </div>
                @empty
                    <div class="dm-empty">@if ($isManagerView ?? false)River clear — no work waiting. Website quotes and contact messages flow in automatically.@else Manager view — intake river is for the Operation Manager.@endif</div>
                @endforelse
            </section>

            <section class="dm-section" aria-label="Today timeline">
                <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16M4 12h10M4 18h13"/></svg>Today timeline</h2>
                @forelse ($timeline as $entry)
                    <div class="dm-timeline-row {{ $entry['overdue'] ? 'dm-overdue' : '' }}">
                        <span class="dm-timeline-time">{{ $entry['time'] }}</span>
                        <span>
                            <strong>{{ $entry['title'] }}</strong>
                            <small>{{ $entry['assignee'] }} · {{ ucwords(str_replace('_', ' ', $entry['status'])) }}</small>
                        </span>
                    </div>
                @empty
                    <div class="dm-empty">@if ($isManagerView ?? false)No deadlines today. Assign work with a due time and it will appear here in order.@else Manager view — today timeline is for the Operation Manager. Your due tasks are in My Tasks.@endif</div>
                @endforelse
            </section>
        </div>

        <div class="dm-columns">
            <section class="dm-section" aria-label="Action queue">
                <div class="dm-live-head">
                    <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2L4 14h6l-1 8 9-12h-6z"/></svg>Action queue</h2>
                    <a class="dm-btn" href="{{ url('/operations/action-centre') }}">All {{ $actionTotal }} actions</a>
                </div>
                @forelse ($actionQueue as $action)
                    <div class="dm-action-row dm-action-{{ $action['tone'] }}">
                        <span class="dm-pill">{{ $action['kind'] }}</span>
                        <span class="dm-action-body"><strong>{{ $action['text'] }}</strong><small>{{ $action['meta'] }}</small></span>
                        <a class="dm-btn" href="{{ $action['link'] }}" aria-label="{{ $action['action_label'] }}: {{ $action['text'] }}">{{ $action['action_label'] }} →</a>
                    </div>
                @empty
                    <div class="dm-empty">All clear. Approvals, quality, overdue work, missing updates and urgent messages will surface here first.</div>
                @endforelse
            </section>

            <section class="dm-section dm-conversation-shell" aria-label="Conversation">
                <div class="dm-live-head">
                    <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>Conversation</h2>
                    <a class="dm-btn" href="{{ url('/operations/inbox') }}">Open inbox</a>
                </div>
                <p class="dm-note"><strong>{{ $unreadMessages }}</strong> unread
                    @if ($urgentMessages > 0) · <span class="dm-pill dm-pill-late">{{ $urgentMessages }} urgent</span>@endif
                </p>
                @forelse ($latestUnread as $item)
                    <a class="dm-conv-row" href="{{ url('/operations/inbox?conversation='.$item['conversation_id']) }}">
                        <span><strong>{{ $item['title'] }}</strong>
                        <small>{{ $item['last_sender'] }}: {{ $item['last_body'] }}</small></span>
                        @if ($item['urgent'])<span class="dm-pill dm-pill-late">Urgent</span>@endif
                        <span class="dm-pill dm-pill-present"><span aria-hidden="true">{{ $item['unread'] }}</span><span class="dm-sr-only">{{ $item['unread'] }} unread</span></span>
                    </a>
                @empty
                    <div class="dm-empty">Inbox clear. Task threads, 1:1, team channel and broadcast live here.</div>
                @endforelse
            </section>
        </div>
    </div>

    <script>
        (function () {
            var header = document.getElementById('dm-identity-header');
            if (!header) return;
            var onScroll = function () {
                header.classList.toggle('dm-scrolled', window.scrollY > 40);
            };
            window.addEventListener('scroll', onScroll, { passive: true });
            onScroll();

            var video = header.querySelector('video');
            if (video) {
                if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                    video.pause();
                    video.removeAttribute('autoplay');
                }
                document.addEventListener('visibilitychange', function () {
                    if (document.hidden) { video.pause(); } else { video.play().catch(function () {}); }
                });
            }
        })();
    </script>
</x-filament-panels::page>
