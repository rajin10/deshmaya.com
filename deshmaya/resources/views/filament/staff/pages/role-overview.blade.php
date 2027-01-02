<x-filament-panels::page>
    {{-- V153: old input middleware filter kore; blade re-flash old value dhore rakhto. --}}
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-shell">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('task_status'))<p class="dm-note" role="status">{{ session('task_status') }}</p>@endif
        @if (session('task_error'))<p class="dm-note dm-note-error" role="alert">{{ session('task_error') }}</p>@endif
        @if (session('attendance_status'))<p class="dm-note" role="status">{{ session('attendance_status') }}</p>@endif
        @if (session('attendance_error'))<p class="dm-note dm-note-error" role="alert">{{ session('attendance_error') }}</p>@endif

        <header class="dm-hero">
            <div class="dm-glass">
                @if (! empty($me['name']))<p class="dm-note"><strong>{{ $me['name'] }}</strong>@if (! empty($me['role'])) · {{ $me['role'] }}@endif</p>@endif
                <p class="dm-focus">{{ $focus }}</p><p class="dm-note">Your tasks, check-in and updates. Tap a task button to update.</p>
            </div>
            <div class="dm-pulse">
                <span><strong>{{ $openTasks }}</strong> To do</span>
                <span @class(['dm-pulse-alert' => $overdueTasks > 0])><strong>{{ $overdueTasks }}</strong> Late</span>
                <span><strong>{{ $waitingTasks }}</strong> In review</span>
                <span><strong>{{ $attendance['checked_in'] ? 'In' : ($attendance['checked_out'] ? 'Done' : 'Out') }}</strong> Check-in</span>
            </div>
            @if ($nextDue)<p class="dm-note dm-next-due">{{ ($nextDueLate ?? false) ? 'Late deadline' : 'Next deadline' }}: {{ $nextDue }}</p>@endif
        </header>

        @php $dmBase = '/'.request()->segment(1); @endphp
        <nav class="dm-quick-links" aria-label="Quick links">
            <a class="dm-ql dm-ql-green" href="{{ url($dmBase.'/inbox') }}"><strong>Inbox</strong><small>Team chat</small></a>
            <a class="dm-ql dm-ql-blue" href="{{ url($dmBase.'/daily-updates') }}"><strong>Daily update</strong><small>Today's work</small></a>
            <a class="dm-ql dm-ql-amber" href="{{ url($dmBase.'/attendance') }}"><strong>Attendance</strong><small>My time</small></a>
        </nav>

        <section class="dm-card" aria-label="New simple task" style="border-left: 4px solid #0f766e">
            <h2>New task</h2>
            <form method="POST" action="{{ route('tasks.quick') }}" class="dm-form dm-form-inline">
                @csrf
                <input name="title" required maxlength="255" class="dm-input" placeholder="Task title"
                    aria-label="Task title" value="{{ old('title') }}">
                <select name="assigned_to" required class="dm-input" aria-label="Give task to">
                    <option value="">Give to…</option>
                    @foreach ($people as $person)
                        <option value="{{ $person['id'] }}" @selected((string) old('assigned_to') === (string) $person['id'])>{{ $person['name'] }}</option>
                    @endforeach
                </select>
                <button type="submit" class="dm-btn dm-btn-primary">Add task</button>
            </form>
        </section>

        <section class="dm-card" id="dm-tasks">
            <h2>My tasks</h2>
            @forelse ($myTasks as $task)
                <article @class(['dm-row', 'dm-row-late' => $task['overdue']])>
                    <div>
                        <strong>{{ $task['title'] }}</strong>
                        @if ($task['brief'])<p class="dm-note dm-clamp">{{ $task['brief'] }}</p>@endif
                        <small><i class="dm-status-pill">{{ $task['status_label'] }}</i>
                            {{ $task['priority'] }} · {{ $task['due'] ?? 'No deadline' }}{{ $task['overdue'] ? ' · Late' : '' }}</small>
                        <span class="dm-progress" role="progressbar" aria-valuenow="{{ $task['progress'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Task progress: {{ $task['title'] }}"><i style="width: {{ $task['progress'] }}%"></i></span>
                        <small>Progress {{ $task['progress'] }}%</small>
                        @if (! empty($task['checklist']))
                            <ul class="dm-checklist">
                                @foreach ($task['checklist'] as $item)
                                    <li>
                                        {{-- V120: review te tick dead chilo (submit ei error) — sudhu label. --}}
                                        @if (in_array($task['status'], ['submitted', 'qa_review'], true))
                                            <span class="dm-check {{ $item['is_done'] ? 'dm-check-done' : '' }}" aria-hidden="true">{{ $item['is_done'] ? '✓' : '' }}</span><span class="dm-sr-only">({{ $item['is_done'] ? 'done' : 'not done' }})</span>
                                        @else
                                        <form method="POST" action="{{ route('checklist.toggle', $item['id']) }}">@csrf<input type="hidden" name="is_done" value="{{ $item['is_done'] ? 0 : 1 }}">
                                            <button type="submit" class="dm-check {{ $item['is_done'] ? 'dm-check-done' : '' }}"
                                                    aria-label="{{ $item['is_done'] ? 'Reopen' : 'Mark done' }}: {{ $item['label'] }}">{{ $item['is_done'] ? '✓' : '' }}</button>
                                        </form>
                                        @endif
                                        <span @class(['dm-check-label-done' => $item['is_done']])>{{ $item['label'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        <div class="dm-task-actions">
                            @if (in_array($task['status'], ['new', 'rework'], true))
                                <form method="POST" action="{{ route('tasks.transition', $task['id']) }}">@csrf
                                    <input type="hidden" name="status" value="accepted">
                                    <button class="dm-btn dm-btn-primary" type="submit" aria-label="Accept task: {{ $task['title'] }}">Accept</button></form>
                            @endif
                            @if (in_array($task['status'], ['accepted', 'blocked', 'rework'], true))
                                <form method="POST" action="{{ route('tasks.transition', $task['id']) }}">@csrf
                                    <input type="hidden" name="status" value="in_progress">
                                    <button class="dm-btn dm-btn-primary" type="submit" aria-label="Start task: {{ $task['title'] }}">Start</button></form>
                            @endif
                            @if (in_array($task['status'], ['accepted', 'in_progress'], true))
                                {{-- V109: _form diye old() sudhu ei row tei fire ashe, onno task e na. --}}
                                <form method="POST" action="{{ route('tasks.transition', $task['id']) }}" class="dm-form dm-form-inline">@csrf
                                    <input type="hidden" name="_form" value="task-{{ $task['id'] }}-blocked">
                                    <input type="hidden" name="status" value="blocked">
                                    <input name="reason" required maxlength="500" placeholder="Why blocked?" class="dm-input" aria-label="Blocked reason, task: {{ $task['title'] }}" value="{{ old('_form') === 'task-'.$task['id'].'-blocked' ? old('reason') : '' }}">
                                    <button class="dm-btn" type="submit" aria-label="Mark task blocked: {{ $task['title'] }}">Blocked</button></form>
                                <form method="POST" enctype="multipart/form-data" action="{{ route('tasks.submit-proof', $task['id']) }}" class="dm-form dm-form-inline">@csrf
                                    <input type="hidden" name="_form" value="task-{{ $task['id'] }}-proof">
                                    <input name="proof_url" type="url" inputmode="url" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="1000" placeholder="Proof link" class="dm-input" aria-label="Proof link, task: {{ $task['title'] }}" value="{{ old('_form') === 'task-'.$task['id'].'-proof' ? old('proof_url') : '' }}">
                                    <input name="proof_note" maxlength="2000" placeholder="Proof note" class="dm-input" aria-label="Proof note, task: {{ $task['title'] }}" value="{{ old('_form') === 'task-'.$task['id'].'-proof' ? old('proof_note') : '' }}">
                                    <label class="dm-note">Photo proof
                                        <input type="file" name="proof_photo" accept=".jpg,.jpeg,.png,.gif,.webp,.bmp" data-dm-ext="jpg,jpeg,png,gif,webp,bmp" data-dm-max-kb="5120" aria-label="Photo proof, JPG, PNG, GIF, WebP or BMP up to 5 MB, task: {{ $task['title'] }}">
                                    </label>
                                    <button class="dm-btn dm-btn-primary" type="submit" onclick="if(!this.form.proof_url.value.trim() && !this.form.proof_note.value.trim() && !this.form.proof_photo.files.length){alert('Give proof photo, link or note.');return false}" aria-label="Submit proof for task: {{ $task['title'] }}">Submit</button></form>
                            @endif
                            @if (in_array($task['status'], ['submitted', 'qa_review'], true))
                                <small class="dm-note">Sent. Waiting for review.</small>
                            @endif
                            @if (! empty($task['legacy_status']))
                                <small class="dm-note">Ask OM to fix this task status.</small>
                            @endif
                        </div>
                    </div>
                </article>
            @empty
                <p class="dm-note">No task now. New work will show here.</p>
            @endforelse
            @if ($totalTasks > count($myTasks))
                @if ($showingAllTasks)
                    <p class="dm-note">Showing {{ count($myTasks) }} of {{ $totalTasks }} tasks.</p>
                @else
                    <p><a class="dm-btn" href="{{ url()->current() }}?all=1#dm-tasks">Show all {{ $totalTasks }} tasks</a></p>
                @endif
            @endif
        </section>

        <section class="dm-quick" id="dm-checkin">
            @if ($attendance['checked_out'])
                <p class="dm-note">Checked out {{ $attendance['out_at'] }}. See you tomorrow.</p>
            @elseif ($attendance['checked_in'])
                <p class="dm-note">Checked in {{ $attendance['in_at'] }}.@if (! empty($attendance['open_prior'])) Still open from {{ $attendance['open_since_label'] }} — check out first.@endif</p>
                <form method="POST" action="{{ route('attendance.check-out') }}">@csrf<button class="dm-btn" type="submit">Check-out</button></form>
            @else
                <form method="POST" action="{{ route('attendance.check-in') }}">@csrf<button class="dm-btn dm-btn-primary" type="submit">Check-in</button></form>
            @endif
        </section>
    </div>
</x-filament-panels::page>
