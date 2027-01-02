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
                <section class="dm-section" aria-label="Add intake">
                    <h2>Add work needed</h2>
                    <form method="POST" action="{{ route('intake.store') }}" class="dm-form">
                        @csrf
                        {{-- V124: error e source/priority/due chupchap reset hoto — _form gate e old restore. --}}
                        <input type="hidden" name="_form" value="intake-create">
                        @php $dmOldIntake = old('_form') === 'intake-create'; @endphp
                        <input name="title" required maxlength="255" value="{{ $dmOldIntake ? old('title') : '' }}" placeholder="Work title" aria-label="Work title" class="dm-input">
                        <select name="source" class="dm-input" aria-label="Source">
                            @foreach (['manual','buyer','product_gap','content','social','quality','payment','recurring','system'] as $source)
                                <option value="{{ $source }}" @selected($dmOldIntake && old('source') === $source)>{{ ucwords(str_replace('_', ' ', $source)) }}</option>
                            @endforeach
                        </select>
                        <select name="priority" class="dm-input" aria-label="Priority">
                            @foreach (['normal','high','urgent','low'] as $priority)
                                <option value="{{ $priority }}" @selected($dmOldIntake && old('priority') === $priority)>{{ ucfirst($priority) }}</option>
                            @endforeach
                        </select>
                        <input name="due_at" type="datetime-local" class="dm-input" aria-label="Due At" value="{{ $dmOldIntake ? old('due_at') : '' }}">
                        <textarea name="description" placeholder="Short details (optional)" aria-label="Details" class="dm-input" rows="2" maxlength="5000">{{ $dmOldIntake ? old('description') : '' }}</textarea>
                        <button type="submit" class="dm-btn dm-btn-primary">Add to intake</button>
                    </form>
                </section>
            @endif

            @if (! $isManager)<div class="dm-empty">Manager only. Your tasks are in My Tasks.</div>@endif
            @forelse ($groups as $group)
                <section class="dm-section" aria-label="Intake {{ $group['label'] }}">
                    <div class="dm-live-head">
                        <h2>{{ $group['label'] }} <span class="dm-pill">{{ $group['count'] }}</span></h2>
                        <span class="dm-note">Oldest {{ $group['oldest_label'] }}</span>
                    </div>
                    @if (($group['shown'] ?? count($group['items'])) < $group['count'])<p class="dm-note">Showing {{ $group['shown'] ?? count($group['items']) }} of {{ $group['count'] }} — oldest first. Assign these, then refresh for the rest.</p>@endif
                    {{-- V187: assign picker cap-200 silent chilo. --}}
                    @if ($isManager && ($peopleTotal ?? 0) > count($people))<p class="dm-note">Showing first {{ count($people) }} of {{ $peopleTotal }} people (A–Z) in the assign list.</p>@endif
                    @foreach ($group['items'] as $item)
                        <article class="dm-intake-item">
                            <strong>{{ $item['title'] }}</strong>
                            <span class="dm-pill dm-pill-{{ $item['priority'] }}">{{ ucfirst($item['priority']) }}</span>
                            <small>{{ $item['age'] }} @if ($item['due_label']) · Due {{ $item['due_label'] }} @endif</small>
                            @if ($item['description'])<p class="dm-note">{{ $item['description'] }}</p>@endif
                            @if ($isManager)
                                @php $dmOldAssign = old('_form') === 'assign-'.$item['id']; @endphp
                                <details class="dm-assign" @if ($dmOldAssign) open @endif>
                                    <summary class="dm-btn dm-btn-primary" aria-label="Assign {{ $item['title'] }}">Assign</summary>
                                    <form method="POST" action="{{ route('intake.assign', $item['id']) }}" class="dm-form">
                                        @csrf
                                        <input type="hidden" name="_form" value="assign-{{ $item['id'] }}">
                                        <select name="assigned_to" required class="dm-input" aria-label="Assign to, work: {{ $item['title'] }}">
                                            <option value="">Assign to…</option>
                                            @foreach ($people as $person)
                                                <option value="{{ $person['id'] }}" @selected($dmOldAssign && (string) old('assigned_to') === (string) $person['id'])>{{ $person['label'] }}</option>
                                            @endforeach
                                        </select>
                                        <input name="due_at" type="datetime-local" value="{{ $dmOldAssign ? old('due_at') : $item['due_value'] }}" class="dm-input" aria-label="Due date (optional), work: {{ $item['title'] }}">
                                        <select name="priority" aria-label="Priority, work: {{ $item['title'] }}" class="dm-input">
                                            {{-- V186: unknown legacy priority list e na thakle Normal auto-select hoye bodle jeto (TaskBoard V124 er moto). --}}
                                            @if (! in_array($item['priority'], ['low','normal','high','urgent'], true))
                                                <option value="" @selected(! $dmOldAssign || ! old('priority'))>{{ ucfirst($item['priority']) }} (current)</option>
                                            @endif
                                            @foreach (['normal','high','urgent','low'] as $priority)
                                                <option value="{{ $priority }}" @selected(($dmOldAssign ? old('priority', $item['priority']) : $item['priority']) === $priority)>{{ ucfirst($priority) }}</option>
                                            @endforeach
                                        </select>
                                        <details class="dm-extra"><summary>+ Extra options (optional)</summary><textarea name="brief" placeholder="Short brief (optional)" class="dm-input" rows="2" maxlength="5000" aria-label="Short brief, work: {{ $item['title'] }}">{{ $dmOldAssign ? old('brief') : '' }}</textarea>
                                        <input name="asset_title" placeholder="File / link title (optional)" class="dm-input" maxlength="255" aria-label="File / link title, work: {{ $item['title'] }}" value="{{ $dmOldAssign ? old('asset_title') : '' }}">
                                        <input name="asset_url" type="url" inputmode="url" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="1000" placeholder="Link (optional)" class="dm-input" aria-label="Link, work: {{ $item['title'] }}" value="{{ $dmOldAssign ? old('asset_url') : '' }}">
                                        <select name="asset_type" class="dm-input" aria-label="Asset type, work: {{ $item['title'] }}">
                                            @foreach (['source_link','file','photo','brand','template','sop','example','claim_note'] as $type)
                                                <option value="{{ $type }}" @selected($dmOldAssign && old('asset_type') === $type)>{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                                            @endforeach
                                        </select>
                                        <textarea name="asset_note" placeholder="Note (optional)" class="dm-input" rows="2" maxlength="1000" aria-label="Note, work: {{ $item['title'] }}">{{ $dmOldAssign ? old('asset_note') : '' }}</textarea>
                                        <input name="proof_requirement" placeholder="Proof needed (optional)" class="dm-input" maxlength="1000" aria-label="Proof needed, work: {{ $item['title'] }}" value="{{ $dmOldAssign ? old('proof_requirement') : '' }}">
                                        <textarea name="checklist" placeholder="Checklist — one per line (optional)" class="dm-input" rows="3" maxlength="5000" aria-label="Checklist — one per line, work: {{ $item['title'] }}">{{ $dmOldAssign ? old('checklist') : '' }}</textarea>
                                        <input name="override_reason" placeholder="No file? Write reason (optional)" class="dm-input" maxlength="500" aria-label="No file? Write reason, work: {{ $item['title'] }}" value="{{ $dmOldAssign ? old('override_reason') : '' }}">
                                        </details>
                                        <button type="submit" class="dm-btn dm-btn-primary" aria-label="Assign task: {{ $item['title'] }}">Assign task</button>
                                    </form>
                                </details>
                            @endif
                        </article>
                    @endforeach
                </section>
            @empty
                <div class="dm-empty">All clear. New quotes will show here.</div>
            @endforelse
        @endif
    </div>
</x-filament-panels::page>
