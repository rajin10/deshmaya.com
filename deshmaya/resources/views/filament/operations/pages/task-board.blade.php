<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('task_status'))<p class="dm-note" role="status">{{ session('task_status') }}</p>@endif
        @if (session('task_error'))<p class="dm-note dm-note-error" role="alert">{{ session('task_error') }}</p>@endif
        @if (! $available)
            <div class="dm-empty">Coming soon.</div>
        @else
            @if ($isManager)
                <section class="dm-section" aria-label="Create task">
                    <h2>Create task</h2>
                    <form method="POST" action="{{ route('tasks.store') }}" class="dm-form">
                        @csrf
                        <input name="title" required maxlength="255" value="{{ old('title') }}" placeholder="Task title" class="dm-input" aria-label="Task title">
                        <select name="assigned_to" required class="dm-input" aria-label="Assign to">
                            <option value="">Assign to…</option>
                            @foreach ($people as $person)
                                <option value="{{ $person['id'] }}">{{ $person['name'] }}</option>
                            @endforeach
                        </select>
                        <select name="template_id" class="dm-input" aria-label="SOP template (optional)">
                            <option value="">SOP template (optional)…</option>
                            @foreach ($templates as $template)
                                <option value="{{ $template['id'] }}" @selected((string) old('template_id') === (string) $template['id'])>{{ $template['name'] }}</option>
                            @endforeach
                        </select>
                        <input name="due_at" type="datetime-local" class="dm-input" aria-label="Due date (optional)">
                        <select name="priority" class="dm-input" aria-label="Priority">
                            <option value="normal">Normal</option><option value="high">High</option>
                            <option value="urgent">Urgent</option><option value="low">Low</option>
                        </select>
                        <details class="dm-extra"><summary>+ Extra options (optional)</summary>
                            <textarea name="brief" placeholder="Short brief (optional)" class="dm-input" rows="2" maxlength="5000" aria-label="Short brief">{{ old('brief') }}</textarea>
                            <input name="asset_url" type="url" inputmode="url" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="1000" placeholder="Link (optional)" class="dm-input" aria-label="Link" value="{{ old('asset_url') }}">
                            <input name="proof_requirement" placeholder="Proof needed (optional)" class="dm-input" maxlength="1000" aria-label="Proof needed" value="{{ old('proof_requirement') }}">
                            <textarea name="checklist" placeholder="Checklist — one per line (optional)" class="dm-input" rows="3" maxlength="5000" aria-label="Checklist — one per line">{{ old('checklist') }}</textarea>
                        </details>
                        <button type="submit" class="dm-btn dm-btn-primary">Assign task</button>
                    </form>
                </section>
            @endif
            @if ($isManager)
                <form method="GET" class="dm-form dm-form-inline" aria-label="Task filters">
                    <select name="person" class="dm-input" aria-label="Person">
                        <option value="0">Everyone</option>
                        @foreach ($people as $person)
                            <option value="{{ $person['id'] }}" @selected($person['id'] === $personFilter)>{{ $person['name'] }}</option>
                        @endforeach
                    </select>
                    <select name="status" class="dm-input" aria-label="Status">
                        <option value="">All status</option>
                        @foreach (['new','accepted','in_progress','blocked','submitted','qa_review','rework','approved'] as $st)
                            <option value="{{ $st }}" @selected($st === $statusFilter)>{{ ucwords(str_replace('_', ' ', $st)) }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="dm-btn">Filter</button>
                </form>
            @endif
            <div class="dm-board" role="list" aria-label="Tasks by status">
                @foreach ($columns as $column)
                    <section class="dm-column" aria-label="{{ $column['label'] }}">
                        <h3>{{ $column['label'] }} <span class="dm-pill">{{ count($column['tasks']) }}</span></h3>
                        @forelse ($column['tasks'] as $task)
                            <article class="dm-task-card {{ $task['overdue'] ? 'dm-overdue' : '' }}">
                                <strong>{{ $task['title'] }}</strong>
                                <small>{{ $task['assignee'] }} · {{ ucfirst($task['priority']) }} · {{ $task['assets'] }} asset(s)</small>
                                @if ($task['due_label'])<small>Due {{ $task['due_label'] }} @if ($task['overdue']) · Overdue @endif</small>@endif
                                @if ($task['blocked_reason'])<small>Blocked: {{ $task['blocked_reason'] }}</small>@endif
                                @if ($isManager)
                                    <details class="dm-extra"><summary aria-label="Edit task {{ $task['title'] }}">Edit</summary>
                                        <form method="POST" action="{{ route('tasks.reassign', $task['id']) }}" class="dm-form">
                                            @csrf
                                            <select name="assigned_to" class="dm-input" aria-label="Assign to, task: {{ $task['title'] }}">
                                                @foreach ($people as $person)
                                                    <option value="{{ $person['id'] }}" @selected($person['id'] === $task['assigned_to'])>{{ $person['name'] }}</option>
                                                @endforeach
                                            </select>
                                            <input name="due_at" type="datetime-local" value="{{ $task['due_value'] }}" class="dm-input" aria-label="Due date, task: {{ $task['title'] }}">
                                            <select name="priority" class="dm-input" aria-label="Priority, task: {{ $task['title'] }}">
                                                @foreach (['low','normal','high','urgent'] as $priority)
                                                    <option value="{{ $priority }}" @selected($priority === $task['priority'])>{{ ucfirst($priority) }}</option>
                                                @endforeach
                                            </select>
                                            <input name="reason" placeholder="Reason (optional)" class="dm-input" maxlength="500" aria-label="Reason, task: {{ $task['title'] }}">
                                            <button type="submit" class="dm-btn dm-btn-primary" aria-label="Save task changes: {{ $task['title'] }}">Save</button>
                                        </form>
                                    </details>
                                @endif
                                <span class="dm-progress" role="progressbar" aria-valuenow="{{ $task['progress'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Task progress: {{ $task['title'] }}"><i style="width: {{ $task['progress'] }}%"></i></span>
                                <small>Progress {{ $task['progress'] }}%</small>
                            </article>
                        @empty
                            <div class="dm-empty dm-empty-small">No tasks</div>
                        @endforelse
                    </section>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-panels::page>
