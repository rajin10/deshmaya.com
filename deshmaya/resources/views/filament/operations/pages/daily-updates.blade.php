<x-filament-panels::page>
    <div class="dm-home">
        @if (session('daily_update_status'))<p class="dm-note">{{ session('daily_update_status') }}</p>@endif
        @if (session('daily_update_error'))<p class="dm-note dm-note-error">{{ session('daily_update_error') }}</p>@endif

        <section class="dm-section" aria-label="My daily update">
            <div class="dm-live-head">
                <h3>My daily update · {{ $workDate }}</h3>
                <span class="dm-note">
                    Auto-filled from real work: {{ $form['completed_count'] }} completed ·
                    {{ $form['open_count'] }} open · {{ $form['hours_label'] }} worked
                    @if ($today) · <span class="dm-pill dm-pill-{{ $today['status'] }}">{{ $today['status_label'] }}</span>@endif
                </span>
            </div>

            @if (! $available)
                <div class="dm-empty">Daily updates are starting. They will appear here once the database update runs.</div>
            @elseif (($today['status'] ?? null) === 'approved')
                <div class="dm-empty">Approved by {{ $today['reviewer'] ?? 'the Operation Manager' }}. This update is locked.</div>
                <div class="dm-update-grid">
                    <div><h4>Done</h4><p class="dm-pre">{{ $today['done'] ?: '—' }}</p></div>
                    <div><h4>Tomorrow</h4><p class="dm-pre">{{ $today['tomorrow'] ?: '—' }}</p></div>
                </div>
            @else
                @if (($today['status'] ?? null) === 'needs_correction')
                    <p class="dm-note dm-note-error">Needs correction: {{ $today['review_note'] }}</p>
                @endif
                <form method="POST" action="{{ route('daily-updates.store') }}" class="dm-form">
                    @csrf
                    <label>Today's plan
                        <textarea name="plan" rows="3" class="dm-input dm-textarea">{{ $form['plan'] }}</textarea>
                    </label>
                    <label>Done today
                        <textarea name="done" rows="4" class="dm-input dm-textarea">{{ $form['done'] }}</textarea>
                    </label>
                    <label>Blockers
                        <textarea name="blockers" rows="2" class="dm-input dm-textarea" placeholder="Anything stopping work?">{{ $form['blockers'] }}</textarea>
                    </label>
                    <label>Tomorrow
                        <textarea name="tomorrow" rows="3" class="dm-input dm-textarea">{{ $form['tomorrow'] }}</textarea>
                    </label>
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
                    <h3>Team today</h3>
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
                                <div><h4>Done</h4><p class="dm-pre">{{ $row['update']['done'] ?: '—' }}</p></div>
                                <div><h4>Blockers</h4><p class="dm-pre">{{ $row['update']['blockers'] ?: '—' }}</p></div>
                                <div><h4>Tomorrow</h4><p class="dm-pre">{{ $row['update']['tomorrow'] ?: '—' }}</p></div>
                            </div>
                            @if ($row['update']['status'] === 'submitted')
                                <form method="POST" action="{{ route('daily-updates.review', $row['update']['id']) }}" class="dm-form dm-form-inline">
                                    @csrf
                                    <input name="review_note" class="dm-input" placeholder="Review note (required for correction)">
                                    <button type="submit" name="decision" value="approved" class="dm-btn dm-btn-primary">Approve</button>
                                    <button type="submit" name="decision" value="needs_correction" class="dm-btn">Needs correction</button>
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

        @if (! empty($history))
            <section class="dm-section" aria-label="My update history">
                <h3>My history</h3>
                <div class="dm-table-wrap">
                    <table class="dm-table">
                        <thead><tr><th>Date</th><th>Status</th><th>Done</th><th>Review</th></tr></thead>
                        <tbody>
                            @foreach ($history as $row)
                                <tr>
                                    <td>{{ $row['date'] }}</td>
                                    <td><span class="dm-pill dm-pill-{{ $row['status'] }}">{{ $row['status_label'] }}</span></td>
                                    <td class="dm-pre">{{ $row['done'] ?: '—' }}</td>
                                    <td>{{ $row['review_note'] ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
