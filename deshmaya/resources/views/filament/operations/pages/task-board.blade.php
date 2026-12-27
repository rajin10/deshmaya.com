<x-filament-panels::page>
    <div class="dm-home">
        @if (session('task_status'))<p class="dm-note">{{ session('task_status') }}</p>@endif
        @if (session('task_error'))<p class="dm-note dm-note-error">{{ session('task_error') }}</p>@endif
        @if (! $available)
            <div class="dm-empty">Assign board is starting. It will appear after the next deploy migration.</div>
        @else
            @if ($isManager)
                <form method="GET" class="dm-form dm-form-inline">
                    <select name="person" class="dm-input">
                        <option value="0">Everyone</option>
                        @foreach ($people as $person)
                            <option value="{{ $person['id'] }}">{{ $person['name'] }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="dm-btn">Filter</button>
                </form>
            @endif
            <div class="dm-board" role="list" aria-label="Tasks by status">
                @foreach ($columns as $column)
                    <section class="dm-column" aria-label="{{ $column['label'] }}">
                        <h4>{{ $column['label'] }} <span class="dm-pill">{{ count($column['tasks']) }}</span></h4>
                        @forelse ($column['tasks'] as $task)
                            <article class="dm-task-card {{ $task['overdue'] ? 'dm-overdue' : '' }}">
                                <strong>{{ $task['title'] }}</strong>
                                <small>{{ $task['assignee'] }} · {{ ucfirst($task['priority']) }} · {{ $task['assets'] }} asset(s)</small>
                                @if ($task['due_label'])<small>Due {{ $task['due_label'] }} @if ($task['overdue']) · Overdue @endif</small>@endif
                                @if ($task['blocked_reason'])<small>Blocked: {{ $task['blocked_reason'] }}</small>@endif
                                <span class="dm-progress"><i style="width: {{ $task['progress'] }}%"></i></span>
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
