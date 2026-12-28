<x-filament-panels::page>
    <div class="dm-home dm-theatre">

        <section class="dm-quick" aria-label="Quick task">
            <a class="dm-btn dm-btn-primary" href="{{ url('/operations/assign-board') }}" data-tooltip="Notun kaj baniye team ke daw">+ Create &amp; assign task</a>
            <a class="dm-btn" href="{{ url('/operations/work-intake') }}" data-tooltip="Jekhane kaj dorkar, age dekho">See work needed</a>
        </section>
        <section class="dm-live-strip" aria-label="Overview">
            <div class="dm-live-head"><strong>Overview</strong><span>{{ $taskCounts['intake_open'] ?? 0 }} waiting · {{ $actionTotal }} decision · {{ $onlineCount }} online</span></div>
            <div class="dm-pulse" role="list" aria-label="Live pulse">
                <span role="listitem"><strong>{{ $onlineCount }}</strong> online</span>
                <span role="listitem"><strong>{{ $checkedInCount }}</strong> checked in</span>
                <span role="listitem"><strong>{{ $taskCounts['moving'] ?? 0 }}</strong> moving</span>
                <span role="listitem"><strong>{{ $taskCounts['overdue'] ?? 0 }}</strong> overdue</span>
                <span role="listitem"><strong>{{ $taskCounts['intake_open'] ?? 0 }}</strong> intake</span>
                <span role="listitem"><strong>{{ $actionCounts['approval'] ?? 0 }}</strong> approvals</span>
                <span role="listitem"><strong>{{ $urgentMessages }}</strong> urgent</span>
            </div>
        </section>

        {{-- Decision cards: real Action Centre counts (Step 7) --}}
        <section class="dm-grid" aria-label="Decisions waiting">
            <a class="dm-card dm-decision" href="{{ url('/operations/action-centre') }}">
                <span class="dm-label">Action Centre</span>
                <div class="dm-kpi">{{ $actionTotal }}</div>
                <p>{{ $actionTotal > 0 ? 'Everything waiting, severity and oldest first.' : 'All clear across approvals, quality and work.' }}</p>
                <span class="dm-card-action">Open action centre →</span>
            </a>
            <a class="dm-card dm-decision" href="{{ url('/operations/approvals') }}">
                <span class="dm-label">Approvals</span>
                <div class="dm-kpi">{{ $actionCounts['approval'] ?? 0 }}</div>
                <p>Price, publish, payment, salary, leave and overtime decisions.</p>
                <span class="dm-card-action">Decide →</span>
            </a>
            <a class="dm-card dm-decision" href="{{ url('/operations/quality-review') }}">
                <span class="dm-label">Quality queue</span>
                <div class="dm-kpi">{{ $actionCounts['quality'] ?? ($taskCounts['qa'] ?? 0) }}</div>
                <p>{{ ($actionCounts['quality'] ?? 0) > 0 ? 'Submitted proof waiting for your review.' : 'Nothing waiting for review.' }}</p>
                <span class="dm-card-action">Review proof →</span>
            </a>
            <a class="dm-card dm-decision" href="{{ url('/operations/daily-updates') }}">
                <span class="dm-label">Daily updates missing</span>
                <div class="dm-kpi">{{ $actionCounts['missing_daily_update'] ?? 0 }}</div>
                <p>{{ ($actionCounts['missing_daily_update'] ?? 0) > 0 ? 'Cut-off passed and updates are still missing.' : 'No missing update after cut-off.' }}</p>
                <span class="dm-card-action">Open daily updates →</span>
            </a>
            <a class="dm-card dm-decision" href="{{ url('/operations/work-intake') }}">
                <span class="dm-label">Work intake</span>
                <div class="dm-kpi">{{ $taskCounts['intake_open'] ?? 0 }}</div>
                <p>{{ ($taskCounts['intake_open'] ?? 0) > 0 ? 'Waiting to organise and assign with source assets.' : 'Intake clear. New quotes arrive automatically.' }}</p>
                <span class="dm-card-action">Open intake →</span>
            </a>
            <a class="dm-card dm-decision" href="{{ url('/operations/assign-board') }}">
                <span class="dm-label">Overdue / blocked</span>
                <div class="dm-kpi">{{ ($taskCounts['overdue'] ?? 0) + ($taskCounts['blocked'] ?? 0) }}</div>
                <p>{{ $taskCounts['overdue'] ?? 0 }} overdue · {{ $taskCounts['blocked'] ?? 0 }} blocked. Act before the day slips.</p>
                <span class="dm-card-action">Open board →</span>
            </a>
        </section>

        {{-- Important graphs: real counts only (Fahad, 28 Dec) --}}
        @php
            $demoGraph = true; // demo check mode (Fahad, 28 Dec)
            $graphMax = $demoGraph ? 7 : max(1, $taskCounts['intake_open'] ?? 0, $taskCounts['moving'] ?? 0, $taskCounts['qa'] ?? 0, $taskCounts['blocked'] ?? 0, $taskCounts['overdue'] ?? 0);
            $teamTotal = max(1, count($team));
            $onlinePct = (int) round($onlineCount * 100 / $teamTotal);
            $checkedPct = (int) round($checkedInCount * 100 / $teamTotal);
            $actionMax = max(1, $actionCounts['approval'] ?? 0, $actionCounts['quality'] ?? 0, $actionCounts['missing_daily_update'] ?? 0, $actionCounts['urgent_message'] ?? 0);
        @endphp
        <section class="dm-graphs" aria-label="Important graphs">
            <article class="dm-card dm-graph" data-tooltip="Live work flow — tap Assign Board to act">
                <h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-8M22 20H2"/></svg>Work flow graph</h3>
                <p class="dm-note">Intake theke quality porjonto ekhon kothay kaj ache @if ($demoGraph) · <strong>Demo data — animation check</strong> @endif</p>
                @foreach ($demoGraph ? [['Intake', 7, ''], ['Moving', 5, ''], ['Quality', 3, ''], ['Blocked', 2, 'dm-bar-warn'], ['Overdue', 1, 'dm-bar-alert']] : [['Intake', $taskCounts['intake_open'] ?? 0, ''], ['Moving', $taskCounts['moving'] ?? 0, ''], ['Quality', $taskCounts['qa'] ?? 0, ''], ['Blocked', $taskCounts['blocked'] ?? 0, 'dm-bar-warn'], ['Overdue', $taskCounts['overdue'] ?? 0, 'dm-bar-alert']] as [$label, $value, $tone])
                    <div class="dm-bar-row"><span>{{ $label }}</span><span class="dm-bar"><i class="{{ $tone }}" style="width: {{ (int) round($value * 100 / $graphMax) }}%"></i></span><strong>{{ $value }}</strong></div>
                @endforeach
            </article>
            <article class="dm-card dm-graph" data-tooltip="Team activity — online ar checked-in ek nojore">
                <h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/></svg>Team activity</h3>
                <p class="dm-note">{{ count($team) }} team member · heartbeat every 5 minutes</p>
                <div class="dm-donut-wrap">
                    <div class="dm-donut" style="background: conic-gradient(#22b573 0 {{ $onlinePct }}%, #cdeeda {{ $onlinePct }}% 100%)"><b>{{ $onlinePct }}%</b></div>
                    <div class="dm-legend">
                        <span>{{ $onlineCount }} online now</span>
                        <span class="dm-leg-soft">{{ $checkedInCount }} checked in ({{ $checkedPct }}%)</span>
                        <span class="dm-leg-soft">{{ $missingCheckInCount }} missing check-in</span>
                    </div>
                </div>
            </article>
            <article class="dm-card dm-graph" data-tooltip="Decision queue — jeta age dorkar seta age">
                <h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v3M12 18v3M3 12h3M18 12h3M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z"/></svg>Decision graph</h3>
                <p class="dm-note">Approval, quality ar missing update er chap</p>
                @foreach ([['Approvals', $actionCounts['approval'] ?? 0, ''], ['Quality', $actionCounts['quality'] ?? 0, ''], ['Missing update', $actionCounts['missing_daily_update'] ?? 0, 'dm-bar-warn'], ['Urgent msg', $actionCounts['urgent_message'] ?? 0, 'dm-bar-alert']] as [$label, $value, $tone])
                    <div class="dm-bar-row"><span>{{ $label }}</span><span class="dm-bar"><i class="{{ $tone }}" style="width: {{ (int) round($value * 100 / $actionMax) }}%"></i></span><strong>{{ $value }}</strong></div>
                @endforeach
            </article>
        </section>

        {{-- Gold money strip (Step 8): OM all money; others own payslip --}}
        <section class="dm-section dm-money-strip" aria-label="Money">
            <div class="dm-live-head"><h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7h18v10H3zM3 10h18M7 15h4"/></svg>Money</h3><span class="dm-pill dm-pill-gold">{{ $moneyStrip['is_manager'] ? 'Manager' : 'My salary' }}</span></div>
            <div class="dm-grid">
                @if ($moneyStrip['is_manager'])
                    <a class="dm-card dm-decision dm-money-card" href="{{ url('/operations/payments') }}">
                        <span class="dm-label">Payments due</span>
                        <div class="dm-kpi dm-num">{{ $moneyStrip['due_total'] }}</div>
                        <p>{{ $moneyStrip['due_count'] }} payment(s) waiting approve / release.</p>
                        <span class="dm-card-action">Open payments →</span></a>
                    <a class="dm-card dm-decision dm-money-card" href="{{ url('/operations/salary-payroll') }}">
                        <span class="dm-label">Payroll this month</span>
                        <div class="dm-kpi">{{ $moneyStrip['payroll_status'] }}</div>
                        <p>Generate, adjust, approve, release with password.</p>
                        <span class="dm-card-action">Open salary →</span></a>
                    <a class="dm-card dm-decision dm-money-card" href="{{ url('/operations/advances') }}">
                        <span class="dm-label">Advance outstanding</span>
                        <div class="dm-kpi dm-num">{{ $moneyStrip['advance_outstanding'] }}</div>
                        <p>Auto-adjusts from next payroll release.</p>
                        <span class="dm-card-action">Open advances →</span></a>
                @else
                    <a class="dm-card dm-decision dm-money-card" href="{{ url('/operations/salary-payroll') }}">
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
                <h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21a9 9 0 1 1 0-18 9 9 0 0 1 0 18zM12 7v5l3 2"/></svg>My day</h3>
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
            @if (session('attendance_status'))<p class="dm-note">{{ session('attendance_status') }}</p>@endif
            @if (session('attendance_error'))<p class="dm-note dm-note-error">{{ session('attendance_error') }}</p>@endif
            @if (session('task_status'))<p class="dm-note">{{ session('task_status') }}</p>@endif
            @if (session('task_error'))<p class="dm-note dm-note-error">{{ session('task_error') }}</p>@endif
            @if (session('daily_update_status'))<p class="dm-note">{{ session('daily_update_status') }}</p>@endif
            @if (session('approval_status'))<p class="dm-note">{{ session('approval_status') }}</p>@endif
            @if (session('quality_status'))<p class="dm-note">{{ session('quality_status') }}</p>@endif
        </section>

        {{-- Team constellation --}}
        <section class="dm-section" aria-label="Live team">
            <div class="dm-live-head">
                <h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z"/></svg>Live team now</h3>
                <span class="dm-note">{{ $onlineCount }} online · heartbeat every 5 minutes</span>
            </div>
            @if (empty($team))
                <div class="dm-empty">No staff users yet. Add team members and they will appear here with role cards.</div>
            @else
                <div class="dm-team">
                    @foreach ($team as $member)
                        <article class="dm-person dm-constellation dm-presence-card-{{ $member['presence_status'] }}">
                            <span class="dm-avatar" style="background: {{ $member['role_color'] }}; --dm-role: {{ $member['role_color'] }}">
                                @if ($member['photo_url'])
                                    <img src="{{ $member['photo_url'] }}" alt="{{ $member['name'] }}">
                                @else
                                    {{ $member['initials'] }}
                                @endif
                                <span class="dm-avatar-dot dm-dot-{{ $member['presence_status'] }}"></span>
                            </span>
                            <span class="dm-person-body">
                                <strong>{{ $member['name'] }}</strong>
                                <small>{{ $member['designation'] }}</small>
                                <small><span class="dm-dot dm-dot-{{ $member['presence_status'] }}"></span>{{ $member['presence_label'] }} · {{ $member['last_seen'] }}</small>
                                @if ($member['current_task'])
                                    <small class="dm-current-task">{{ $member['current_task'] }}
                                        @if ($member['task_due_label']) · due {{ $member['task_due_label'] }} @endif</small>
                                    <span class="dm-progress"><i style="width: {{ $member['task_progress'] }}%"></i></span>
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
                    <h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12h-6l-2 3h-4l-2-3H2M5 5h14l3 7v7H2v-7z"/></svg>Intake river</h3>
                    <a class="dm-btn" href="{{ url('/operations/work-intake') }}">Assign work</a>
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
                    <div class="dm-empty">River clear — no work waiting. Website quotes and contact messages flow in automatically.</div>
                @endforelse
            </section>

            <section class="dm-section" aria-label="Today timeline">
                <h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16M4 12h10M4 18h13"/></svg>Today timeline</h3>
                @forelse ($timeline as $entry)
                    <div class="dm-timeline-row {{ $entry['overdue'] ? 'dm-overdue' : '' }}">
                        <span class="dm-timeline-time">{{ $entry['time'] }}</span>
                        <span>
                            <strong>{{ $entry['title'] }}</strong>
                            <small>{{ $entry['assignee'] }} · {{ ucwords(str_replace('_', ' ', $entry['status'])) }}</small>
                        </span>
                    </div>
                @empty
                    <div class="dm-empty">No deadlines today. Assign work with a due time and it will appear here in order.</div>
                @endforelse
            </section>
        </div>

        <div class="dm-columns">
            <section class="dm-section" aria-label="Action queue">
                <div class="dm-live-head">
                    <h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2L4 14h6l-1 8 9-12h-6z"/></svg>Action queue</h3>
                    <a class="dm-btn" href="{{ url('/operations/action-centre') }}">All {{ $actionTotal }} actions</a>
                </div>
                @forelse ($actionQueue as $action)
                    <div class="dm-action-row dm-action-{{ $action['tone'] }}">
                        <span class="dm-pill">{{ $action['kind'] }}</span>
                        <span class="dm-action-body"><strong>{{ $action['text'] }}</strong><small>{{ $action['meta'] }}</small></span>
                        <a class="dm-btn" href="{{ $action['link'] }}">{{ $action['action_label'] }} →</a>
                    </div>
                @empty
                    <div class="dm-empty">All clear. Approvals, quality, overdue work, missing updates and urgent messages will surface here first.</div>
                @endforelse
            </section>

            <section class="dm-section dm-conversation-shell" aria-label="Conversation">
                <div class="dm-live-head">
                    <h3><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>Conversation</h3>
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
                        <span class="dm-pill dm-pill-present">{{ $item['unread'] }}</span>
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
