<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('task_status'))<p class="dm-note" role="status">{{ session('task_status') }}</p>@endif
        @if (session('task_error'))<p class="dm-note dm-note-error" role="alert">{{ session('task_error') }}</p>@endif
        @if (! $available)
            <div class="dm-empty">Tasks will show after the next update.</div>
        @else
            @if (($tasksTotal ?? 0) > count($tasks))<p class="dm-note">Showing {{ count($tasks) }} of {{ $tasksTotal }} open tasks. Due date first — finish or ask OM about the rest.</p>@endif
            @forelse ($tasks as $task)
                <article class="dm-section dm-my-task">
                    <div class="dm-live-head">
                        <h2>{{ $task['title'] }}</h2>
                        <span class="dm-pill dm-pill-{{ $task['status'] }}">{{ $task['status_label'] }}</span>
                    </div>
                    <p class="dm-note">{{ ucfirst($task['priority']) }} @if ($task['due_label']) · Due {{ $task['due_label'] }} @endif
                        @if ($task['overdue']) · <span class="dm-pill dm-pill-late">Overdue</span>@endif</p>
                    @if ($task['brief'])<p>{{ $task['brief'] }}</p>@endif
                    @if (! empty($task['blocked_reason']))<p class="dm-note dm-note-error">Blocked: {{ $task['blocked_reason'] }}</p>@endif
                    @if (in_array($task['status'], ['submitted', 'qa_review'], true))<p class="dm-note">Sent. Waiting for review. Checklist locked during review.</p>@endif
                    <span class="dm-progress" role="progressbar" aria-valuenow="{{ $task['progress'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Task progress: {{ $task['title'] }}"><i style="width: {{ $task['progress'] }}%"></i></span>
                    <p class="dm-note">Progress {{ $task['progress'] }}%</p>
                    @if (in_array($task['status'], ['accepted', 'in_progress'], true))
                        @php $dmOldProgress = old('_form') === 'progress-'.$task['id'] ? (int) old('progress', $task['progress']) : $task['progress']; @endphp
                        <form method="POST" action="{{ route('tasks.transition', $task['id']) }}" class="dm-form dm-form-inline">@csrf
                            <input type="hidden" name="_form" value="progress-{{ $task['id'] }}">
                            <input type="hidden" name="status" value="in_progress">
                            <label>Update progress
                                <input name="progress" type="range" min="0" max="100" step="10" value="{{ $dmOldProgress }}" aria-label="Progress percent, task: {{ $task['title'] }}"
                                       oninput="this.nextElementSibling.textContent = this.value + '%'">
                                <output>{{ $dmOldProgress }}%</output>
                            </label>
                            <button class="dm-btn" type="submit" aria-label="Save progress, task: {{ $task['title'] }}">Save progress</button>
                        </form>
                    @endif

                    @if (! empty($task['assets']))
                        <h3>Files &amp; links</h3>
                        <ul class="dm-assets">
                            @foreach ($task['assets'] as $asset)
                                <li>
                                    <span class="dm-pill">{{ ucwords(str_replace('_', ' ', $asset['type'])) }}</span>
                                    @if ($asset['url'])<a href="{{ $asset['url'] }}" target="_blank" rel="noopener" aria-label="{{ $asset['title'] }} (opens in new tab)">{{ $asset['title'] }}</a>
                                    @elseif (! empty($asset['download_url']))<a href="{{ $asset['download_url'] }}" aria-label="Download {{ $asset['title'] }}">{{ $asset['title'] }} (download)</a>
                                    @else {{ $asset['title'] }} @endif
                                    @if ($asset['is_required'])<small>required</small>@endif
                                    @if ($asset['note'])<small>{{ $asset['note'] }}</small>@endif
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if (! empty($task['checklist']))
                        <h3>Checklist</h3>
                        <ul class="dm-checklist">
                            @foreach ($task['checklist'] as $item)
                                <li>
                                    @if ($task['can_toggle_checklist'] ?? true)
                                    <form method="POST" action="{{ route('checklist.toggle', $item['id']) }}">@csrf<input type="hidden" name="is_done" value="{{ $item['is_done'] ? 0 : 1 }}">
                                        <button type="submit" class="dm-check {{ $item['is_done'] ? 'dm-check-done' : '' }}"
                                                aria-label="{{ $item['is_done'] ? 'Reopen' : 'Mark done' }}: {{ $item['label'] }}">{{ $item['is_done'] ? '✓' : '' }}</button>
                                    </form>
                                    @else
                                    <span class="dm-check {{ $item['is_done'] ? 'dm-check-done' : '' }}" aria-hidden="true">{{ $item['is_done'] ? '✓' : '' }}</span><span class="dm-sr-only">({{ $item['is_done'] ? 'done' : 'not done' }}, locked during review)</span>
                                    @endif
                                    <span @class(['dm-check-label-done' => $item['is_done']])>{{ $item['label'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if ($task['thread_url'])
                        <p><a class="dm-btn" href="{{ $task['thread_url'] }}" aria-label="Open task thread: {{ $task['title'] }}">Open task thread</a></p>
                    @endif
                    <div class="dm-task-actions">
                        @if ($task['status'] === 'new' || $task['status'] === 'rework')
                            <form method="POST" action="{{ route('tasks.transition', $task['id']) }}">@csrf
                                <input type="hidden" name="status" value="accepted">
                                <button class="dm-btn dm-btn-primary" type="submit" aria-label="Accept task: {{ $task['title'] }}">Accept</button></form>
                        @endif
                        @if (in_array($task['status'], ['accepted', 'blocked', 'rework'], true))
                            <form method="POST" action="{{ route('tasks.transition', $task['id']) }}">@csrf
                                <input type="hidden" name="status" value="in_progress">
                                <button class="dm-btn dm-btn-primary" type="submit" aria-label="Start work on task: {{ $task['title'] }}">Start work</button></form>
                        @endif
                        @if (in_array($task['status'], ['accepted', 'in_progress'], true))
                            @php $dmOldBlocked = old('_form') === 'blocked-'.$task['id']; @endphp
                            <form method="POST" action="{{ route('tasks.transition', $task['id']) }}" class="dm-form dm-form-inline">@csrf
                                <input type="hidden" name="_form" value="blocked-{{ $task['id'] }}">
                                <input type="hidden" name="status" value="blocked">
                                <input name="reason" required placeholder="Blocked reason" class="dm-input" maxlength="500" value="{{ $dmOldBlocked ? old('reason') : '' }}" aria-label="Blocked reason, task: {{ $task['title'] }}">
                                <button class="dm-btn" type="submit" aria-label="Mark task blocked: {{ $task['title'] }}">Blocked</button></form>
                            @php $dmOldSubmit = old('_form') === 'submit-'.$task['id']; @endphp
                            <form method="POST" action="{{ route('tasks.transition', $task['id']) }}" class="dm-form dm-form-inline">@csrf
                                <input type="hidden" name="_form" value="submit-{{ $task['id'] }}">
                                <input type="hidden" name="status" value="submitted">
                                <input name="proof_url" type="url" inputmode="url" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="1000" placeholder="Proof link" class="dm-input" value="{{ $dmOldSubmit ? old('proof_url') : '' }}" aria-label="Proof link, task: {{ $task['title'] }}">
                                <input name="proof_note" maxlength="2000" placeholder="Proof note" class="dm-input" value="{{ $dmOldSubmit ? old('proof_note') : '' }}" aria-label="Proof note, task: {{ $task['title'] }}">
                                <button class="dm-btn dm-btn-primary" type="submit" onclick="if(!this.form.proof_url.value.trim() && !this.form.proof_note.value.trim()){alert('Give proof link or note.');return false}" aria-label="Submit proof for task: {{ $task['title'] }}">Submit proof</button></form>
                        @endif
                    </div>
                </article>
            @empty
                <div class="dm-empty">No task now.</div>
            @endforelse
        @endif
    </div>
</x-filament-panels::page>
