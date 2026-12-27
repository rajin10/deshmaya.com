<x-filament-panels::page>
    <div class="dm-home">
        @if (session('approval_status'))<p class="dm-note">{{ session('approval_status') }}</p>@endif
        @if (session('approval_error'))<p class="dm-note dm-note-error">{{ session('approval_error') }}</p>@endif

        @if (! $available)
            <div class="dm-empty">Approvals are starting. They will appear here once the database update runs.</div>
        @else
            @if ($isManager)
                <section class="dm-section" aria-label="Pending approvals">
                    <div class="dm-live-head">
                        <h3>Pending decisions</h3>
                        <span class="dm-note">{{ $pendingCount }} waiting for the Operation Manager</span>
                    </div>
                    @forelse ($pending as $approval)
                        <article class="dm-intake-item">
                            <div class="dm-live-head">
                                <span><strong>{{ $approval['title'] }}</strong>
                                    <small class="dm-note">{{ $approval['type_label'] }} · {{ $approval['requester'] }}
                                        · {{ $approval['designation'] }} · {{ $approval['age'] }}
                                        @if ($approval['amount'] !== null) · Amount {{ $approval['amount'] }} @endif</small></span>
                                <span class="dm-pill dm-pill-pending">Pending</span>
                            </div>
                            @if ($approval['details'])<p class="dm-pre">{{ $approval['details'] }}</p>@endif
                            <form method="POST" action="{{ route('approvals.decide', $approval['id']) }}" class="dm-form dm-form-inline">
                                @csrf
                                <input name="decision_note" class="dm-input" placeholder="Decision note">
                                <button type="submit" name="decision" value="approved" class="dm-btn dm-btn-primary">Approve</button>
                                <button type="submit" name="decision" value="rejected" class="dm-btn">Reject</button>
                            </form>
                        </article>
                    @empty
                        <div class="dm-empty">No pending approvals. Price, publish, payment, salary, leave and overtime requests land here.</div>
                    @endforelse
                </section>
            @endif

            <div class="dm-columns">
                <section class="dm-section" aria-label="New approval request">
                    <h3>New approval request</h3>
                    <form method="POST" action="{{ route('approvals.store') }}" class="dm-form">
                        @csrf
                        <label>Type
                            <select name="type" class="dm-input" required>
                                @foreach (['price', 'publish', 'payment', 'salary', 'delete', 'role', 'other'] as $type)
                                    <option value="{{ $type }}">{{ ucfirst($type) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Title
                            <input name="title" class="dm-input" required maxlength="255" placeholder="What needs approval?">
                        </label>
                        <label>Amount (if money)
                            <input name="amount" type="number" min="0" step="0.01" class="dm-input">
                        </label>
                        <label>Details
                            <textarea name="details" rows="3" class="dm-input dm-textarea"></textarea>
                        </label>
                        <button type="submit" class="dm-btn dm-btn-primary">Send to Operation Manager</button>
                    </form>
                </section>

                <section class="dm-section" aria-label="Leave and overtime">
                    <h3>Leave request</h3>
                    <form method="POST" action="{{ route('leave-requests.store') }}" class="dm-form">
                        @csrf
                        <span class="dm-form-inline">
                            <select name="type" class="dm-input">
                                @foreach (['casual', 'sick', 'earned', 'unpaid', 'other'] as $type)
                                    <option value="{{ $type }}">{{ ucfirst($type) }}</option>
                                @endforeach
                            </select>
                            <input name="from_date" type="date" class="dm-input" required aria-label="Leave from">
                            <input name="to_date" type="date" class="dm-input" aria-label="Leave to">
                        </span>
                        <input name="reason" class="dm-input" placeholder="Reason">
                        <button type="submit" class="dm-btn">Request leave</button>
                    </form>

                    <h3 class="dm-subhead">Overtime request</h3>
                    <form method="POST" action="{{ route('overtime-requests.store') }}" class="dm-form">
                        @csrf
                        <span class="dm-form-inline">
                            <input name="work_date" type="date" class="dm-input" required aria-label="Overtime date">
                            <input name="minutes" type="number" min="1" max="1440" class="dm-input" required placeholder="Minutes">
                        </span>
                        <input name="reason" class="dm-input" placeholder="Reason">
                        <button type="submit" class="dm-btn">Request overtime</button>
                    </form>
                </section>
            </div>

            <section class="dm-section" aria-label="My requests">
                <h3>My requests</h3>
                @if (empty($own) && empty($ownLeave) && empty($ownOvertime))
                    <div class="dm-empty">No requests yet.</div>
                @else
                    <div class="dm-table-wrap">
                        <table class="dm-table">
                            <thead><tr><th>Request</th><th>Type</th><th>Status</th><th>Decision</th></tr></thead>
                            <tbody>
                                @foreach ($own as $approval)
                                    <tr>
                                        <td><strong>{{ $approval['title'] }}</strong><small>{{ $approval['age'] }}</small></td>
                                        <td>{{ $approval['type_label'] }}</td>
                                        <td><span class="dm-pill dm-pill-{{ $approval['status'] }}">{{ ucfirst($approval['status']) }}</span></td>
                                        <td>{{ $approval['decision_note'] ?: '—' }}</td>
                                    </tr>
                                @endforeach
                                @foreach ($ownLeave as $leave)
                                    <tr>
                                        <td><strong>Leave {{ $leave['from'] }} → {{ $leave['to'] }}</strong><small>{{ $leave['days'] }} day(s) · {{ $leave['reason'] }}</small></td>
                                        <td>{{ $leave['type'] }} leave</td>
                                        <td><span class="dm-pill dm-pill-{{ $leave['status'] }}">{{ ucfirst($leave['status']) }}</span></td>
                                        <td>{{ $leave['decision_note'] ?: '—' }}</td>
                                    </tr>
                                @endforeach
                                @foreach ($ownOvertime as $overtime)
                                    <tr>
                                        <td><strong>Overtime {{ $overtime['minutes'] }}m · {{ $overtime['date'] }}</strong><small>{{ $overtime['reason'] }}</small></td>
                                        <td>Overtime</td>
                                        <td><span class="dm-pill dm-pill-{{ $overtime['status'] }}">{{ ucfirst($overtime['status']) }}</span></td>
                                        <td>{{ $overtime['decision_note'] ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endif
    </div>
</x-filament-panels::page>
