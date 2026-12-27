<x-filament-panels::page>
    <div class="dm-home dm-theatre">
        {{-- Muse-style compact profile header --}}
        <div class="dm-profile-bar" data-tooltip="Tomar profile">
            <button type="button" class="dm-menu-btn" aria-label="Menu" onclick="document.querySelector('.fi-topbar button')?.click()">☰</button>
            <span class="dm-profile-avatar">
                @if ($identity['media_url'] && $identity['media_type'] !== 'video')
                    <img src="{{ $identity['media_url'] }}" alt="{{ $identity['name'] }}">
                @elseif ($identity['fallback_url'])
                    <img src="{{ $identity['fallback_url'] }}" alt="{{ $identity['name'] }}">
                @else
                    {{ $identity['initials'] }}
                @endif
                <i class="dm-presence dm-presence-{{ $ownPresence }}"></i>
            </span>
            <span class="dm-profile-meta">
                <strong>{{ $identity['name'] }}</strong>
                <small>{{ $identity['designation'] }} · Desh Maya · {{ ucfirst($ownPresence) }}</small>
            </span>
            <span class="dm-logo-mini">🌿 Desh Maya</span>
        </div>

        <section class="dm-quick" aria-label="Quick task">
            <div class="dm-status-card dm-notify">
                <span class="dm-status-dot"></span>
                <span class="dm-status-text"><span>Infinity watching…</span><span>{{ ($taskCounts['intake_open'] ?? 0) + ($taskCounts['moving'] ?? 0) + ($taskCounts['qa'] ?? 0) }} total tasks</span><span>{{ $onlineCount }} active now</span><span>{{ $actionTotal }} need attention</span></span>
                <button type="button" class="dm-beep" id="dm-beep" aria-label="Sound on off">🔔</button>
            </div>
            <a class="dm-btn dm-btn-primary" href="{{ url('/operations/assign-board') }}" data-tooltip="Notun kaj baniye team ke daw">+ Create &amp; assign task</a>
            <a class="dm-btn" href="{{ url('/operations/work-intake') }}" data-tooltip="Jekhane kaj dorkar, age dekho">See work needed</a>
        </section>

        {{-- Command Theatre hero: aurora glass, identity medallion,
             team presence orbit (Step 5 main-view elevation) --}}
        <header class="dm-identity dm-hero" id="dm-identity-header" style="--dm-ring: {{ $identity['ring_color'] }}; --dm-glass-opacity: {{ $identity['glass_opacity'] }}">
            @if ($identity['media_url'] && $identity['media_type'] === 'video')
                <video class="dm-hero-bg" src="{{ $identity['media_url'] }}" poster="{{ $identity['fallback_url'] }}" autoplay muted loop playsinline aria-hidden="true"></video>
                <span class="dm-hero-shade" aria-hidden="true"></span>
            @endif
            <div class="dm-glass">
                <div class="dm-name">{{ $identity['name'] }}</div>
                <div class="dm-designation">{{ $identity['designation'] }} · Desh Maya</div>
                <div class="dm-badges">
                    <span class="dm-badge dm-badge-soft">Team {{ count($team) }} · {{ $onlineCount }} online</span>
                </div>
            </div>
            <div class="dm-pulse" role="list" aria-label="Live pulse">
                <span role="listitem"><strong>{{ $onlineCount }}</strong> online now</span>
                <span role="listitem"><strong>{{ $checkedInCount }}</strong> checked in</span>
                <span role="listitem"><strong>{{ $taskCounts['moving'] ?? 0 }}</strong> tasks moving</span>
                <span role="listitem" class="{{ ($taskCounts['overdue'] ?? 0) > 0 ? 'dm-pulse-alert' : '' }}"><strong>{{ $taskCounts['overdue'] ?? 0 }}</strong> overdue</span>
                <span role="listitem"><strong>{{ $taskCounts['intake_open'] ?? 0 }}</strong> in intake</span>
                <span role="listitem" class="{{ ($actionCounts['approval'] ?? 0) > 0 ? 'dm-pulse-alert' : '' }}"><strong>{{ $actionCounts['approval'] ?? 0 }}</strong> approvals</span>
                <span role="listitem" class="{{ $urgentMessages > 0 ? 'dm-pulse-alert' : '' }}"><strong>{{ $urgentMessages }}</strong> urgent unread</span>
            </div>
        </header>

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
            $demoGraph = (($taskCounts['intake_open'] ?? 0) + ($taskCounts['moving'] ?? 0) + ($taskCounts['qa'] ?? 0)) === 0;
            $graphMax = $demoGraph ? 7 : max(1, $taskCounts['intake_open'] ?? 0, $taskCounts['moving'] ?? 0, $taskCounts['qa'] ?? 0, $taskCounts['blocked'] ?? 0, $taskCounts['overdue'] ?? 0);
            $teamTotal = max(1, count($team));
            $onlinePct = (int) round($onlineCount * 100 / $teamTotal);
            $checkedPct = (int) round($checkedInCount * 100 / $teamTotal);
            $actionMax = max(1, $actionCounts['approval'] ?? 0, $actionCounts['quality'] ?? 0, $actionCounts['missing_daily_update'] ?? 0, $actionCounts['urgent_message'] ?? 0);
        @endphp
        <section class="dm-graphs" aria-label="Important graphs">
            <article class="dm-card dm-graph" data-tooltip="Live work flow — tap Assign Board to act">
                <h3>Work flow graph</h3>
                <p class="dm-note">Intake theke quality porjonto ekhon kothay kaj ache @if ($demoGraph) · <strong>Demo data — animation check</strong> @endif</p>
                @foreach ($demoGraph ? [['Intake', 7, ''], ['Moving', 5, ''], ['Quality', 3, ''], ['Blocked', 2, 'dm-bar-warn'], ['Overdue', 1, 'dm-bar-alert']] : [['Intake', $taskCounts['intake_open'] ?? 0, ''], ['Moving', $taskCounts['moving'] ?? 0, ''], ['Quality', $taskCounts['qa'] ?? 0, ''], ['Blocked', $taskCounts['blocked'] ?? 0, 'dm-bar-warn'], ['Overdue', $taskCounts['overdue'] ?? 0, 'dm-bar-alert']] as [$label, $value, $tone])
                    <div class="dm-bar-row"><span>{{ $label }}</span><span class="dm-bar"><i class="{{ $tone }}" style="width: {{ (int) round($value * 100 / $graphMax) }}%"></i></span><strong>{{ $value }}</strong></div>
                @endforeach
            </article>
            <article class="dm-card dm-graph" data-tooltip="Team activity — online ar checked-in ek nojore">
                <h3>Team activity</h3>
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
                <h3>Decision graph</h3>
                <p class="dm-note">Approval, quality ar missing update er chap</p>
                @foreach ([['Approvals', $actionCounts['approval'] ?? 0, ''], ['Quality', $actionCounts['quality'] ?? 0, ''], ['Missing update', $actionCounts['missing_daily_update'] ?? 0, 'dm-bar-warn'], ['Urgent msg', $actionCounts['urgent_message'] ?? 0, 'dm-bar-alert']] as [$label, $value, $tone])
                    <div class="dm-bar-row"><span>{{ $label }}</span><span class="dm-bar"><i class="{{ $tone }}" style="width: {{ (int) round($value * 100 / $actionMax) }}%"></i></span><strong>{{ $value }}</strong></div>
                @endforeach
            </article>
        </section>

        {{-- Gold money strip (Step 8): OM all money; others own payslip --}}
        <section class="dm-section dm-money-strip" aria-label="Money">
            <div class="dm-live-head"><h3>Money</h3><span class="dm-pill dm-pill-gold">{{ $moneyStrip['is_manager'] ? 'OM 100% control' : 'My salary' }}</span></div>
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
                <h3>My day</h3>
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
                <h3>Live team now</h3>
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
                    <h3>Intake river</h3>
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
                <h3>Today timeline</h3>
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
                    <h3>Action queue</h3>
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
                    <h3>Conversation</h3>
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
        <div class="dm-fab-wrap">
            <div class="dm-fab-menu" id="dm-fab-menu">
                <a href="{{ url('/operations/assign-board') }}">+ Create task</a>
                <a href="{{ url('/operations/work-intake') }}">Work needed</a>
                <a href="{{ url('/operations/inbox') }}">Inbox</a>
                <a href="{{ url('/operations/attendance') }}">Check-in</a>
            </div>
            <button type="button" class="dm-fab" aria-label="Quick actions" onclick="document.getElementById('dm-fab-menu').classList.toggle('dm-open')">+</button>
        </div>
        <script>
        (function(){var on=false,last={{ $onlineCount }};
        function beep(){try{var c=new (window.AudioContext||window.webkitAudioContext)(),o=c.createOscillator(),g=c.createGain();o.frequency.value=880;g.gain.value=.08;o.connect(g);g.connect(c.destination);o.start();o.stop(c.currentTime+.18);}catch(e){}}
        var b=document.getElementById('dm-beep');
        if(b){b.addEventListener('click',function(){on=!on;b.textContent=on?'🔔':'🔕';if(on)beep();});}
        setInterval(function(){fetch(window.location.href).then(function(r){return r.text();}).then(function(t){var m=t.match(/(\d+) active now/);if(m&&on&&parseInt(m[1])>last){beep();}if(m)last=parseInt(m[1]);}).catch(function(){});},60000);
        })();
        </script>
</x-filament-panels::page>
