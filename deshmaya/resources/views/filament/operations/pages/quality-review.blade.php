<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('quality_status'))<p class="dm-note" role="status">{{ session('quality_status') }}</p>@endif
        @if (session('quality_error'))<p class="dm-note dm-note-error" role="alert">{{ session('quality_error') }}</p>@endif

        @if (! $available)
            <div class="dm-empty">Quality review is starting. It will appear here once the database update runs.</div>
        @elseif ($isManager)
            <section class="dm-section" aria-label="Quality queue">
                <div class="dm-live-head">
                    <h2>Quality queue</h2>
                    <span class="dm-note">{{ count($queue) }} submitted proof waiting, oldest first</span>
                </div>
                @forelse ($queue as $task)
                    <article class="dm-intake-item">
                        <div class="dm-live-head">
                            <span><strong>{{ $task['title'] }}</strong>
                                <small class="dm-note">{{ $task['assignee'] }} · {{ $task['designation'] }} · submitted {{ $task['submitted_at'] }}</small></span>
                            <span class="dm-pill dm-pill-{{ $task['status'] }}">{{ ucwords(str_replace('_', ' ', $task['status'])) }}</span>
                        </div>
                        @if ($task['brief'])<p>{{ $task['brief'] }}</p>@endif
                        <p class="dm-note">Proof:
                            @if ($task['proof_url'])
                                <a href="{{ $task['proof_url'] }}" target="_blank" rel="noopener" aria-label="Proof link for {{ $task['title'] }} (opens in new tab)">{{ $task['proof_url'] }}</a>
                            @endif
                            @if ($task['proof_note']) · {{ $task['proof_note'] }} @endif
                            @if (! $task['proof_url'] && ! $task['proof_note']) — @endif
                        </p>
                        @if (! empty($task['assets']))
                            <ul class="dm-assets">
                                @foreach ($task['assets'] as $asset)
                                    <li><span class="dm-pill">{{ ucwords(str_replace('_', ' ', $asset['type'])) }}</span>
                                        @if ($asset['url'])<a href="{{ $asset['url'] }}" target="_blank" rel="noopener" aria-label="{{ $asset['title'] }} (opens in new tab)">{{ $asset['title'] }}</a>
                                        @else {{ $asset['title'] }} @endif
                                        @if ($asset['note'])<small>{{ $asset['note'] }}</small>@endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        @if (! empty($task['past_reviews']))
                            <p class="dm-note">Past reviews:
                                @foreach ($task['past_reviews'] as $review)
                                    {{ ucfirst($review['decision']) }} @if ($review['score']) ({{ $review['score'] }}/5) @endif
                                    @if ($review['defect_reason']) — {{ $review['defect_reason'] }} @endif
                                    · {{ $review['at'] }} @if (! $loop->last); @endif
                                @endforeach
                            </p>
                        @endif
                        <form method="POST" action="{{ route('tasks.qa-review', $task['id']) }}" class="dm-form">
                            @csrf
                            @if (! empty($task['checklist']))
                                <fieldset class="dm-checklist">
                                    <legend>QA checklist</legend>
                                    @foreach ($task['checklist'] as $item)
                                        <label>
                                            <input type="checkbox" name="checklist[]" value="{{ $item['label'] }}"
                                                @checked($item['is_done'])>
                                            {{ $item['label'] }}
                                        </label>
                                    @endforeach
                                </fieldset>
                            @endif
                            <span class="dm-form-inline">
                                <label>Score
                                    <select name="score" class="dm-input" aria-label="Score for {{ $task['title'] }}">
                                        <option value="">No score</option>
                                        @for ($score = 5; $score >= 1; $score--)
                                            <option value="{{ $score }}">{{ $score }} / 5</option>
                                        @endfor
                                    </select>
                                </label>
                                <input name="defect_reason" class="dm-input" placeholder="Defect reason (for rework)" maxlength="500" aria-label="Defect reason for {{ $task['title'] }} (for rework)">
                                <input name="note" class="dm-input" placeholder="Review note" maxlength="1000" aria-label="Review note for {{ $task['title'] }}">
                            </span>
                            <span class="dm-live-actions">
                                <button type="submit" name="decision" value="approved" class="dm-btn dm-btn-primary" aria-label="Approve quality: {{ $task['title'] }}">Approve quality</button>
                                <button type="submit" name="decision" value="rework" class="dm-btn" aria-label="Send rework: {{ $task['title'] }}" onclick="if(!this.form.defect_reason.value.trim()){alert('Write defect reason first.');this.form.defect_reason.focus();return false}">Send rework</button>
                            </span>
                        </form>
                    </article>
                @empty
                    <div class="dm-empty">All clear.</div>
                @endforelse
            </section>

            <section class="dm-section" aria-label="Team quality stats">
                <h2>Person quality</h2>
                <div class="dm-table-wrap">
                    <table class="dm-table"><caption class="dm-sr-only">Person quality summary</caption>
                        <thead><tr><th scope="col">Person</th><th scope="col">Reviewed tasks</th><th scope="col">First-time-right</th><th scope="col">Rework</th><th scope="col">Average score</th></tr></thead>
                        <tbody>
                            @foreach ($teamStats as $row)
                                <tr>
                                    <td data-label="Person"><strong>{{ $row['name'] }}</strong><small>{{ $row['designation'] }}</small></td>
                                    <td data-label="Reviewed tasks">{{ $row['stats']['reviewed_tasks'] }}</td>
                                    <td data-label="First-time-right">{{ $row['stats']['first_time_right_percent'] !== null ? $row['stats']['first_time_right_percent'].'%' : '—' }}</td>
                                    <td data-label="Rework">{{ $row['stats']['rework_count'] }}</td>
                                    <td data-label="Average score">{{ $row['stats']['average_score'] !== null ? $row['stats']['average_score'].' / 5' : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @else
            <section class="dm-section" aria-label="My quality">
                <h2>My quality</h2>
                <div class="dm-grid">
                    <div class="dm-card"><span class="dm-label">Reviewed tasks</span><div class="dm-kpi">{{ $ownStats['reviewed_tasks'] ?? 0 }}</div></div>
                    <div class="dm-card"><span class="dm-label">First-time-right</span><div class="dm-kpi">{{ ($ownStats['first_time_right_percent'] ?? null) !== null ? $ownStats['first_time_right_percent'].'%' : '—' }}</div></div>
                    <div class="dm-card"><span class="dm-label">Rework</span><div class="dm-kpi">{{ $ownStats['rework_count'] ?? 0 }}</div></div>
                    <div class="dm-card"><span class="dm-label">Average score</span><div class="dm-kpi">{{ ($ownStats['average_score'] ?? null) !== null ? $ownStats['average_score'] : '—' }}</div></div>
                </div>
                <p class="dm-note">Submitted proof is reviewed by the Operation Manager. Rework reasons arrive in your task thread.</p>
            </section>
        @endif
    </div>
</x-filament-panels::page>
