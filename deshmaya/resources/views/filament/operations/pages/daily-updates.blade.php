<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('daily_update_status'))<p class="dm-note" role="status">{{ session('daily_update_status') }}</p>@endif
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
            @elseif (($today['status'] ?? null) === 'approved')
                <div class="dm-empty">Approved by {{ $today['reviewer'] ?? 'the Operation Manager' }}. This update is locked.</div>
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
                <form method="POST" action="{{ route('daily-updates.store') }}" class="dm-form" id="dm-daily-form" data-work-date="{{ $workDate }}">
                    @csrf
                    <label>Today's plan
                        <textarea name="plan" rows="3" class="dm-input dm-textarea" maxlength="5000" aria-label="Today's plan">{{ old('plan', $form['plan']) }}</textarea>
                    </label>
                    <label>Done today
                        <textarea name="done" rows="4" class="dm-input dm-textarea" maxlength="5000" aria-label="Done today">{{ old('done', $form['done']) }}</textarea>
                    </label>
                    <label>Blockers
                        <textarea name="blockers" rows="2" class="dm-input dm-textarea" placeholder="Anything stopping work?" maxlength="5000" aria-label="Blockers">{{ old('blockers', $form['blockers']) }}</textarea>
                    </label>
                    <label>Tomorrow
                        <textarea name="tomorrow" rows="3" class="dm-input dm-textarea" maxlength="5000" aria-label="Tomorrow">{{ old('tomorrow', $form['tomorrow']) }}</textarea>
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
                        @if ($row['update'])
                            <div class="dm-update-grid">
                                <div><h3>Done</h3><p class="dm-pre">{{ $row['update']['done'] ?: '—' }}</p></div>
                                <div><h3>Blockers</h3><p class="dm-pre">{{ $row['update']['blockers'] ?: '—' }}</p></div>
                                <div><h3>Tomorrow</h3><p class="dm-pre">{{ $row['update']['tomorrow'] ?: '—' }}</p></div>
                            </div>
                            @if ($row['update']['status'] === 'submitted')
                                <form method="POST" action="{{ route('daily-updates.review', $row['update']['id']) }}" class="dm-form dm-form-inline">
                                    @csrf
                                    <input name="review_note" class="dm-input" placeholder="Review note (required for correction)" maxlength="1000" aria-label="Review note for {{ $row['name'] }} (required for correction)">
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
                                    <td data-label="Review">{{ $row['review_note'] ?: '—' }}</td>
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
            var key = 'dm-daily-draft-' + (form.dataset.workDate || 'today');
            var fields = ['plan', 'done', 'blockers', 'tomorrow'];
            var note = document.getElementById('dm-draft-note');
            try {
                var saved = JSON.parse(window.localStorage.getItem(key) || 'null');
                if (saved) {
                    var restored = false;
                    fields.forEach(function (name) {
                        var field = form.elements[name];
                        if (field && saved[name] && saved[name] !== field.value) {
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
            form.addEventListener('submit', function () {
                try { window.localStorage.removeItem(key); } catch (e) { /* ignore */ }
            });
        })();
    </script>
</x-filament-panels::page>
