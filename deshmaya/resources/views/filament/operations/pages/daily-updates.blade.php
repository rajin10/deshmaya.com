<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('daily_update_status'))<p class="dm-note" role="status">{{ session('daily_update_status') }}</p>@endif
        @if (session('daily_update_review_status'))<p class="dm-note" role="status">{{ session('daily_update_review_status') }}</p>@endif
        @if (session('daily_update_error'))<p class="dm-note dm-note-error" role="alert">{{ session('daily_update_error') }}</p>@endif

        <section class="dm-section" aria-label="My daily update">
            <div class="dm-live-head">
                <h2>My daily update · {{ $workDate }}</h2>
                <span class="dm-note">
                    Submit by {{ $cutoffLabel }}. Auto-filled: {{ $form['completed_count'] }} completed ·
                    {{ $form['open_count'] }} open · {{ $form['hours_label'] }} worked
                    @if ($today) · <span class="dm-pill dm-pill-{{ $today['status'] }}">{{ $today['status_label'] }}</span>@endif
                </span>
            </div>

            @if (! $available)
                <div class="dm-empty">Coming soon.</div>
            @elseif (in_array($today['status'] ?? null, ['approved', 'submitted'], true))
                {{-- V110: submitted eo editable form dekhato, kintu
                     service save nito na — lekha hariye jeto.
                     Ekhon read-only, waiting note shoho. --}}
                <div class="dm-empty">@if (($today['status'] ?? null) === 'approved')Approved by {{ $today['reviewer'] ?? 'the Operation Manager' }}. This update is locked.@else Submitted. Waiting for OM review — ask OM if you need a correction.@endif</div>
                <div class="dm-update-grid">
                    <div><h3>Plan</h3><p class="dm-pre">{{ $today['plan'] ?? '—' }}</p></div>
                    <div><h3>Done</h3><p class="dm-pre">{{ $today['done'] ?: '—' }}</p></div>
                    <div><h3>Blockers</h3><p class="dm-pre">{{ $today['blockers'] ?? '—' }}</p></div>
                    <div><h3>Tomorrow</h3><p class="dm-pre">{{ $today['tomorrow'] ?: '—' }}</p></div>
                </div>
            @else
                @if (($today['status'] ?? null) === 'needs_correction')
                    <p class="dm-note dm-note-error">Needs correction: {{ $today['review_note'] }}</p>
                @endif
                {{-- V180: purono correction resubmit fail hole lekha
                     ajker form e boshto — _form gate diye alada. --}}
                @php $dmOldToday = old('_form') === null || old('_form') === 'today'; @endphp
                <form method="POST" action="{{ route('daily-updates.store') }}" class="dm-form" id="dm-daily-form" data-work-date="{{ $workDate }}" data-user-id="{{ auth()->id() }}" data-saved="{{ session('daily_update_status') ? '1' : '' }}">
                    @csrf
                    <input type="hidden" name="_form" value="today">
                    {{-- V120: moddho-rater age khola form pore submit hole porer din er update hoye jeto na — date form ei lock, past hole server reject. --}}
                    <input type="hidden" name="work_date" value="{{ $workDate }}">
                    <label>Today's plan
                        <textarea name="plan" rows="3" class="dm-input dm-textarea" maxlength="5000" aria-label="Today's plan">{{ $dmOldToday ? old('plan', $form['plan']) : $form['plan'] }}</textarea>
                    </label>
                    <label>Done today
                        <textarea name="done" rows="4" class="dm-input dm-textarea" maxlength="5000" aria-label="Done today">{{ $dmOldToday ? old('done', $form['done']) : $form['done'] }}</textarea>
                    </label>
                    <label>Blockers
                        <textarea name="blockers" rows="2" class="dm-input dm-textarea" placeholder="Anything stopping work?" maxlength="5000" aria-label="Blockers">{{ $dmOldToday ? old('blockers', $form['blockers']) : $form['blockers'] }}</textarea>
                    </label>
                    <label>Tomorrow
                        <textarea name="tomorrow" rows="3" class="dm-input dm-textarea" maxlength="5000" aria-label="Tomorrow">{{ $dmOldToday ? old('tomorrow', $form['tomorrow']) : $form['tomorrow'] }}</textarea>
                    </label>
                    <p class="dm-note" id="dm-draft-note" role="status" hidden>Draft restored from this device.</p>
                    <span class="dm-live-actions">
                        <button type="submit" name="status" value="submitted" class="dm-btn dm-btn-primary">Submit update</button>
                        <button type="submit" name="status" value="draft" class="dm-btn">Save draft</button>
                    </span>
                </form>
            @endif
        </section>

        @if ($isManager)
            <section class="dm-section" aria-label="Team daily updates today">
                <div class="dm-live-head">
                    <h2>Team today</h2>
                    <span class="dm-note">
                        {{ $counts['submitted'] ?? 0 }} submitted ·
                        {{ $counts['approved'] ?? 0 }} approved ·
                        {{ $counts['needs_correction'] ?? 0 }} needs correction
                        @if ($cutoffPassed) · <span class="dm-pill dm-pill-late">{{ $counts['missing'] ?? 0 }} missing after cut-off</span>@endif
                    </span>
                </div>
                @forelse ($team as $row)
                    <article class="dm-intake-item">
                        <div class="dm-live-head">
                            <span><strong>{{ $row['name'] }}</strong>
                                <small class="dm-note">{{ $row['designation'] }}</small></span>
                            <span class="dm-pill dm-pill-{{ $row['status'] }}">{{ ucwords(str_replace('_', ' ', $row['status'])) }}</span>
                        </div>
                        @if (($row['update']['status'] ?? null) === 'draft')
                            <p class="dm-note">Draft saved — not submitted yet</p>
                        @elseif ($row['update'])
                            {{-- V179: OM Plan + submit time o dekhbe — age blind review hoto. --}}
                            @if ($row['update']['submitted_at'])<p class="dm-note">Submitted {{ $row['update']['submitted_at'] }}</p>@endif
                            <div class="dm-update-grid">
                                <div><h3>Plan</h3><p class="dm-pre">{{ $row['update']['plan'] ?: '—' }}</p></div>
                                <div><h3>Done</h3><p class="dm-pre">{{ $row['update']['done'] ?: '—' }}</p></div>
                                <div><h3>Blockers</h3><p class="dm-pre">{{ $row['update']['blockers'] ?: '—' }}</p></div>
                                <div><h3>Tomorrow</h3><p class="dm-pre">{{ $row['update']['tomorrow'] ?: '—' }}</p></div>
                            </div>
                            @if ($row['update']['status'] === 'submitted')
                                <form method="POST" action="{{ route('daily-updates.review', $row['update']['id']) }}" class="dm-form dm-form-inline">
                                    @csrf
                                    {{-- V124: review fail hole note hariye jeto — _form gate e old restore. --}}
                                    <input type="hidden" name="_form" value="review-{{ $row['update']['id'] }}">
                                    {{-- V173: content stamp — resubmit hole purono page approve korte parbe na. --}}
                                    <input type="hidden" name="expected_stamp" value="{{ $row['update']['stamp'] ?? '' }}">
                                    <input name="review_note" class="dm-input" placeholder="Review note (required for correction)" maxlength="1000" aria-label="Review note for {{ $row['name'] }} (required for correction)" value="{{ old('_form') === 'review-'.$row['update']['id'] ? old('review_note') : '' }}">
                                    <button type="submit" name="decision" value="approved" class="dm-btn dm-btn-primary" aria-label="Approve daily update of {{ $row['name'] }}">Approve</button>
                                    <button type="submit" name="decision" value="needs_correction" class="dm-btn" aria-label="Needs correction, daily update of {{ $row['name'] }}" onclick="if(!this.form.review_note.value.trim()){alert('Write correction note first.');this.form.review_note.focus();return false}">Needs correction</button>
                                </form>
                            @elseif ($row['update']['review_note'])
                                <p class="dm-note">Review: {{ $row['update']['review_note'] }}</p>
                            @endif
                        @else
                            <p class="dm-note">No update submitted yet today.</p>
                        @endif
                    </article>
                @empty
                    <div class="dm-empty">No staff users yet.</div>
                @endforelse
                {{-- V118: team list cap thakle asol total bolo. --}}
                @if (($teamTotal ?? 0) > count($team))<p class="dm-note">Showing {{ count($team) }} of {{ $teamTotal }} staff.</p>@endif
            </section>
        @endif

        @if ($isManager && ! empty($pendingOlder))
            {{-- V179: ager diner pending review — midnight pore hariye jeto. --}}
            <section class="dm-section" aria-label="Pending review from earlier days">
                <div class="dm-live-head">
                    <h2>Pending review (earlier days)</h2>
                    <span class="dm-note">{{ $pendingOlderTotal }} waiting</span>
                </div>
                @foreach ($pendingOlder as $row)
                    <article class="dm-intake-item">
                        <div class="dm-live-head">
                            <span><strong>{{ $row['name'] }}</strong>
                                <small class="dm-note">{{ $row['designation'] }} · {{ $row['update']['date'] }}</small></span>
                            <span class="dm-pill dm-pill-submitted">Submitted</span>
                        </div>
                        @if ($row['update']['submitted_at'])<p class="dm-note">Submitted {{ $row['update']['submitted_at'] }}</p>@endif
                        <div class="dm-update-grid">
                            <div><h3>Plan</h3><p class="dm-pre">{{ $row['update']['plan'] ?: '—' }}</p></div>
                            <div><h3>Done</h3><p class="dm-pre">{{ $row['update']['done'] ?: '—' }}</p></div>
                            <div><h3>Blockers</h3><p class="dm-pre">{{ $row['update']['blockers'] ?: '—' }}</p></div>
                            <div><h3>Tomorrow</h3><p class="dm-pre">{{ $row['update']['tomorrow'] ?: '—' }}</p></div>
                        </div>
                        <form method="POST" action="{{ route('daily-updates.review', $row['update']['id']) }}" class="dm-form dm-form-inline">
                            @csrf
                            <input type="hidden" name="_form" value="review-{{ $row['update']['id'] }}">
                            <input type="hidden" name="expected_stamp" value="{{ $row['update']['stamp'] ?? '' }}">
                            <input name="review_note" class="dm-input" placeholder="Review note (required for correction)" maxlength="1000" aria-label="Review note for {{ $row['name'] }} (required for correction)" value="{{ old('_form') === 'review-'.$row['update']['id'] ? old('review_note') : '' }}">
                            <button type="submit" name="decision" value="approved" class="dm-btn dm-btn-primary" aria-label="Approve daily update of {{ $row['name'] }}">Approve</button>
                            <button type="submit" name="decision" value="needs_correction" class="dm-btn" aria-label="Needs correction, daily update of {{ $row['name'] }}" onclick="if(!this.form.review_note.value.trim()){alert('Write correction note first.');this.form.review_note.focus();return false}">Needs correction</button>
                        </form>
                    </article>
                @endforeach
                @if (($pendingOlderTotal ?? 0) > count($pendingOlder))<p class="dm-note">Showing {{ count($pendingOlder) }} of {{ $pendingOlderTotal }} pending.</p>@endif
            </section>
        @endif

        @if (empty($history))
            <section class="dm-section" aria-label="My update history"><h2>My history</h2><div class="dm-empty">No past update yet.</div></section>
        @endif
        @if (! empty($history))
            <section class="dm-section" aria-label="My update history">
                <h2>My history</h2>
                <div class="dm-table-wrap">
                    <table class="dm-table"><caption class="dm-sr-only">My daily update history</caption>
                        <thead><tr><th scope="col">Date</th><th scope="col">Status</th><th scope="col">Done</th><th scope="col">Review</th></tr></thead>
                        <tbody>
                            @foreach ($history as $row)
                                <tr>
                                    <td data-label="Date">{{ $row['date'] }}</td>
                                    <td data-label="Status"><span class="dm-pill dm-pill-{{ $row['status'] }}">{{ $row['status_label'] }}</span></td>
                                    <td class="dm-pre" data-label="Done">{{ $row['done'] ?: '—' }}</td>
                                    <td data-label="Review">{{ $row['review_note'] ?: '—' }}
                                        {{-- V179: purono correction resubmit — age dead-end chilo. --}}
                                        @if (($row['status'] === 'needs_correction' || ($row['correction_draft'] ?? false)) && ($row['work_date'] ?? '') !== $workDate)
                                            @php $dmOldResubmit = old('_form') === 'resubmit-'.$row['work_date']; @endphp
                                            <details @if ($dmOldResubmit) open @endif>
                                                <summary>Fix and resubmit</summary>
                                                <form method="POST" action="{{ route('daily-updates.store') }}" class="dm-form">
                                                    @csrf
                                                    <input type="hidden" name="_form" value="resubmit-{{ $row['work_date'] }}">
                                                    <input type="hidden" name="work_date" value="{{ $row['work_date'] }}">
                                                    <input type="hidden" name="status" value="submitted">
                                                    <label>Plan<textarea name="plan" rows="2" class="dm-input dm-textarea" maxlength="5000" aria-label="Plan for {{ $row['date'] }}">{{ $dmOldResubmit ? old('plan', $row['plan']) : $row['plan'] }}</textarea></label>
                                                    <label>Done<textarea name="done" rows="3" class="dm-input dm-textarea" maxlength="5000" aria-label="Done for {{ $row['date'] }}">{{ $dmOldResubmit ? old('done', $row['done']) : $row['done'] }}</textarea></label>
                                                    <label>Blockers<textarea name="blockers" rows="2" class="dm-input dm-textarea" maxlength="5000" aria-label="Blockers for {{ $row['date'] }}">{{ $dmOldResubmit ? old('blockers', $row['blockers']) : $row['blockers'] }}</textarea></label>
                                                    <label>Tomorrow<textarea name="tomorrow" rows="2" class="dm-input dm-textarea" maxlength="5000" aria-label="Tomorrow for {{ $row['date'] }}">{{ $dmOldResubmit ? old('tomorrow', $row['tomorrow']) : $row['tomorrow'] }}</textarea></label>
                                                    <button type="submit" class="dm-btn dm-btn-primary">Resubmit</button>
                                                </form>
                                            </details>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
    <script>
        (function () {
            var form = document.getElementById('dm-daily-form');
            if (!form || !window.localStorage) { return; }
            // V115: shared browser e onno user er draft asto —
            // key te user id. Save success holei clear, submit
            // er somoy na (reject hole lekha hariye jeto).
            var key = 'dm-daily-draft-' + (form.dataset.userId || 'me')
                + '-' + (form.dataset.workDate || 'today');
            if (form.dataset.saved) {
                try { window.localStorage.removeItem(key); } catch (e) {}
            }
            var fields = ['plan', 'done', 'blockers', 'tomorrow'];
            var note = document.getElementById('dm-draft-note');
            try {
                var saved = JSON.parse(window.localStorage.getItem(key) || 'null');
                if (saved) {
                    var restored = false;
                    fields.forEach(function (name) {
                        var field = form.elements[name];
                        // V124: clear kora field (faka string) o draft —
                        // na hole auto-fill abar fire asto.
                        if (field && Object.prototype.hasOwnProperty.call(saved, name)
                            && typeof saved[name] === 'string' && saved[name] !== field.value) {
                            field.value = saved[name];
                            restored = true;
                        }
                    });
                    if (restored && note) { note.hidden = false; }
                }
            } catch (e) { /* draft is best-effort */ }
            form.addEventListener('input', function () {
                try {
                    var data = {};
                    fields.forEach(function (name) {
                        if (form.elements[name]) { data[name] = form.elements[name].value; }
                    });
                    window.localStorage.setItem(key, JSON.stringify(data));
                } catch (e) { /* storage full/blocked: ignore */ }
            });
            // Submit e clear na — server success flash ele
            // porer load e clear hobe (upore).
        })();
    </script>
</x-filament-panels::page>
