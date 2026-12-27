<x-filament-panels::page>
    <div class="dm-home">
        @if (session('task_status'))<p class="dm-note">{{ session('task_status') }}</p>@endif
        @if (session('task_error'))<p class="dm-note dm-note-error">{{ session('task_error') }}</p>@endif
        @if (! $available)
            <div class="dm-empty">My tasks is starting. It will appear after the next deploy migration.</div>
        @else
            @forelse ($tasks as $task)
                <article class="dm-section dm-my-task">
                    <div class="dm-live-head">
                        <h3>{{ $task['title'] }}</h3>
                        <span class="dm-pill dm-pill-{{ $task['status'] }}">{{ $task['status_label'] }}</span>
                    </div>
                    <p class="dm-note">{{ ucfirst($task['priority']) }} @if ($task['due_label']) · Due {{ $task['due_label'] }} @endif
                        @if ($task['overdue']) · <span class="dm-pill dm-pill-late">Overdue</span>@endif</p>
                    @if ($task['brief'])<p>{{ $task['brief'] }}</p>@endif
                    <span class="dm-progress"><i style="width: {{ $task['progress'] }}%"></i></span>

                    @if (! empty($task['assets']))
                        <h4>Source assets</h4>
                        <ul class="dm-assets">
                            @foreach ($task['assets'] as $asset)
                                <li>
                                    <span class="dm-pill">{{ ucwords(str_replace('_', ' ', $asset['type'])) }}</span>
                                    @if ($asset['url'])<a href="{{ $asset['url'] }}" target="_blank" rel="noopener">{{ $asset['title'] }}</a>
                                    @else {{ $asset['title'] }} @endif
                                    @if ($asset['is_required'])<small>required</small>@endif
                                    @if ($asset['note'])<small>{{ $asset['note'] }}</small>@endif
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if (! empty($task['checklist']))
                        <h4>Checklist</h4>
                        <ul class="dm-assets">
                            @foreach ($task['checklist'] as $item)
                                <li>{{ $item['is_done'] ? 'Done' : 'Pending' }} — {{ $item['label'] }}</li>
                            @endforeach
                        </ul>
                    @endif

                    @if ($task['thread_url'])
                        <p><a class="dm-btn" href="{{ $task['thread_url'] }}">Open task thread</a></p>
                    @endif
                    <div class="dm-task-actions">
                        @if ($task['status'] === 'new' || $task['status'] === 'rework')
                            <form method="POST" action="{{ route('tasks.transition', $task['id']) }}">@csrf
                                <input type="hidden" name="status" value="accepted">
                                <button class="dm-btn dm-btn-primary" type="submit">Accept</button></form>
                        @endif
                        @if (in_array($task['status'], ['accepted', 'blocked', 'rework'], true))
                            <form method="POST" action="{{ route('tasks.transition', $task['id']) }}">@csrf
                                <input type="hidden" name="status" value="in_progress">
                                <button class="dm-btn dm-btn-primary" type="submit">Start work</button></form>
                        @endif
                        @if (in_array($task['status'], ['accepted', 'in_progress'], true))
                            <form method="POST" action="{{ route('tasks.transition', $task['id']) }}" class="dm-form dm-form-inline">@csrf
                                <input type="hidden" name="status" value="blocked">
                                <input name="reason" required placeholder="Blocked reason" class="dm-input">
                                <button class="dm-btn" type="submit">Blocked</button></form>
                            <form method="POST" action="{{ route('tasks.transition', $task['id']) }}" class="dm-form dm-form-inline">@csrf
                                <input type="hidden" name="status" value="submitted">
                                <input name="proof_url" placeholder="Proof link" class="dm-input">
                                <input name="proof_note" placeholder="Proof note" class="dm-input">
                                <button class="dm-btn dm-btn-primary" type="submit">Submit proof</button></form>
                        @endif
                    </div>
                </article>
            @empty
                <div class="dm-empty">No open tasks assigned to you right now.</div>
            @endforelse
        @endif
    </div>
</x-filament-panels::page>
