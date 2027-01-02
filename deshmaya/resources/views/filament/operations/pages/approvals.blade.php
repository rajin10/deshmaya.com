<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('approval_status'))<p class="dm-note" role="status">{{ session('approval_status') }}</p>@endif
        @if (session('approval_error'))<p class="dm-note dm-note-error" role="alert">{{ session('approval_error') }}</p>@endif

        @if (! $available)
            <div class="dm-empty">Coming soon.</div>
        @else
            @if ($isManager)
                <section class="dm-section" aria-label="Pending approvals">
                    <div class="dm-live-head">
                        <h2>Pending decisions</h2>
                        <span class="dm-note">{{ $pendingCount }} waiting</span>
                    </div>
                    @forelse ($pending as $approval)
                        <article class="dm-intake-item">
                            <div class="dm-live-head">
                                <span><strong>{{ $approval['title'] }}</strong>
                                    <small class="dm-note">{{ $approval['type_label'] }} · {{ $approval['requester'] }}
                                        · {{ $approval['designation'] }} · {{ $approval['age'] }}
                                        @if ($approval['amount'] !== null) · BDT {{ number_format((float) $approval['amount'], 2) }} @endif</small></span>
                                <span class="dm-pill dm-pill-pending">Pending</span>
                            </div>
                            @if ($approval['details'])<p class="dm-pre">{{ $approval['details'] }}</p>@endif
                            <form method="POST" action="{{ route('approvals.decide', $approval['id']) }}" class="dm-form dm-form-inline">
                                @csrf
                                {{-- V118: _form gate — ek form er old onno form e dhukbe na. --}}
                                <input type="hidden" name="_form" value="decide-{{ $approval['id'] }}">
                                <input name="decision_note" class="dm-input" placeholder="Decision note" maxlength="1000" aria-label="Decision note for: {{ $approval['title'] }}" value="{{ old('_form') === 'decide-'.$approval['id'] ? old('decision_note') : '' }}">
                                <button type="submit" name="decision" value="approved" class="dm-btn dm-btn-primary" aria-label="Approve: {{ $approval['title'] }}">Approve</button>
                                <button type="submit" name="decision" value="rejected" class="dm-btn" aria-label="Reject: {{ $approval['title'] }}" onclick="if(!this.form.decision_note.value.trim()){alert('Write reason first.');this.form.decision_note.focus();return false}">Reject</button>
                            </form>
                        </article>
                    @empty
                        <div class="dm-empty">All clear. No pending decision.</div>
                    @endforelse
                    @if ($pendingCount > count($pending))<p class="dm-note">Showing {{ count($pending) }} of {{ $pendingCount }} waiting. Oldest first — decide some, then refresh.</p>@endif
                </section>
            @endif

            <div class="dm-columns">
                <section class="dm-section" aria-label="New approval request">
                    <h2>New approval request</h2>
                    <form method="POST" action="{{ route('approvals.store') }}" class="dm-form">
                        @csrf
                        {{-- V118: type shoho sob field _form gate e old() restore — error e type chupchap bodlabe na. --}}
                        <input type="hidden" name="_form" value="approval-create">
                        @php $dmOldApproval = old('_form') === 'approval-create'; @endphp
                        <label>Type
                            <select name="type" class="dm-input" required aria-label="Type">
                                @foreach (['price', 'publish', 'payment', 'salary', 'delete', 'role', 'other'] as $type)
                                    <option value="{{ $type }}" @selected($dmOldApproval && old('type') === $type)>{{ ucfirst($type) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Title
                            <input name="title" class="dm-input" required maxlength="255" placeholder="What needs approval?" aria-label="What needs approval?" value="{{ $dmOldApproval ? old('title') : '' }}">
                        </label>
                        <label>Amount (if money)
                            <input name="amount" type="number" inputmode="decimal" min="0" max="9999999999.99" step="0.01" class="dm-input" aria-label="Amount" value="{{ $dmOldApproval ? old('amount') : '' }}">
                        </label>
                        <label>Details
                            <textarea name="details" rows="3" class="dm-input dm-textarea" maxlength="5000" aria-label="Details">{{ $dmOldApproval ? old('details') : '' }}</textarea>
                        </label>
                        <button type="submit" class="dm-btn dm-btn-primary">Send to Operation Manager</button>
                    </form>
                </section>

                <section class="dm-section" aria-label="Leave and overtime">
                    <h2>Leave request</h2>
                    <form method="POST" action="{{ route('leave-requests.store') }}" class="dm-form">
                        @csrf
                        <input type="hidden" name="_form" value="leave-create">
                        @php $dmOldLeave = old('_form') === 'leave-create'; @endphp
                        <span class="dm-form-inline">
                            <select name="type" class="dm-input" aria-label="Type">
                                @foreach (['casual', 'sick', 'earned', 'unpaid', 'other'] as $type)
                                    <option value="{{ $type }}" @selected($dmOldLeave && old('type') === $type)>{{ ucfirst($type) }}</option>
                                @endforeach
                            </select>
                            <input name="from_date" type="date" class="dm-input" required aria-label="Leave from" value="{{ $dmOldLeave ? old('from_date') : '' }}">
                            <input name="to_date" type="date" class="dm-input" aria-label="Leave to" value="{{ $dmOldLeave ? old('to_date') : '' }}">
                        </span>
                        <input name="reason" class="dm-input" placeholder="Reason" maxlength="500" aria-label="Reason" value="{{ $dmOldLeave ? old('reason') : '' }}">
                        <button type="submit" class="dm-btn">Request leave</button>
                    </form>

                    <h2 class="dm-subhead">Overtime request</h2>
                    <form method="POST" action="{{ route('overtime-requests.store') }}" class="dm-form">
                        @csrf
                        <input type="hidden" name="_form" value="overtime-create">
                        @php $dmOldOvertime = old('_form') === 'overtime-create'; @endphp
                        <span class="dm-form-inline">
                            <input name="work_date" type="date" class="dm-input" required aria-label="Overtime date" value="{{ $dmOldOvertime ? old('work_date') : '' }}">
                            <input name="minutes" type="number" inputmode="numeric" min="1" max="1440" class="dm-input" required placeholder="Minutes" aria-label="Minutes" value="{{ $dmOldOvertime ? old('minutes') : '' }}">
                        </span>
                        <input name="reason" class="dm-input" placeholder="Reason" maxlength="500" aria-label="Reason" value="{{ $dmOldOvertime ? old('reason') : '' }}">
                        <button type="submit" class="dm-btn">Request overtime</button>
                    </form>
                </section>
            </div>

            <section class="dm-section" aria-label="My requests">
                <h2>My requests</h2>
                @if (empty($own) && empty($ownLeave) && empty($ownOvertime))
                    <div class="dm-empty">No requests yet.</div>
                @else
                    <div class="dm-table-wrap">
                        <table class="dm-table"><caption class="dm-sr-only">My requests list</caption>
                            <thead><tr><th scope="col">Request</th><th scope="col">Type</th><th scope="col">Status</th><th scope="col">Decision</th></tr></thead>
                            <tbody>
                                @foreach ($own as $approval)
                                    <tr>
                                        <td data-label="Request"><strong>{{ $approval['title'] }}</strong><small>{{ $approval['age'] }}</small></td>
                                        <td data-label="Type">{{ $approval['type_label'] }}</td>
                                        <td data-label="Status"><span class="dm-pill dm-pill-{{ $approval['status'] }}">{{ ucfirst($approval['status']) }}</span></td>
                                        <td data-label="Decision">{{ $approval['decision_note'] ?: '—' }}</td>
                                    </tr>
                                @endforeach
                                @foreach ($ownLeave as $leave)
                                    <tr>
                                        <td data-label="Request"><strong>Leave {{ $leave['from'] }} → {{ $leave['to'] }}</strong><small>{{ $leave['days'] }} day(s) · {{ $leave['reason'] }}</small></td>
                                        <td data-label="Type">{{ $leave['type'] }} leave</td>
                                        <td data-label="Status"><span class="dm-pill dm-pill-{{ $leave['status'] }}">{{ ucfirst($leave['status']) }}</span></td>
                                        <td data-label="Decision">{{ $leave['decision_note'] ?: '—' }}</td>
                                    </tr>
                                @endforeach
                                @foreach ($ownOvertime as $overtime)
                                    <tr>
                                        <td data-label="Request"><strong>Overtime {{ $overtime['minutes'] }}m · {{ $overtime['date'] }}</strong><small>{{ $overtime['reason'] }}</small></td>
                                        <td data-label="Type">Overtime</td>
                                        <td data-label="Status"><span class="dm-pill dm-pill-{{ $overtime['status'] }}">{{ ucfirst($overtime['status']) }}</span></td>
                                        <td data-label="Decision">{{ $overtime['decision_note'] ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if (($ownTotal ?? 0) > count($own) || ($ownLeaveTotal ?? 0) > count($ownLeave) || ($ownOvertimeTotal ?? 0) > count($ownOvertime))<p class="dm-note">Showing latest {{ count($own) }} of {{ $ownTotal }} requests, {{ count($ownLeave) }} of {{ $ownLeaveTotal }} leave, {{ count($ownOvertime) }} of {{ $ownOvertimeTotal }} overtime — older rows are not shown.</p>@endif
                @endif
            </section>
        @endif
    </div>
</x-filament-panels::page>
