<x-filament-panels::page>
    <div class="dm-home">
        @if (session('task_status'))<p class="dm-note">{{ session('task_status') }}</p>@endif
        @if (session('task_error'))<p class="dm-note dm-note-error">{{ session('task_error') }}</p>@endif

        @if (! $available)
            <div class="dm-empty">Work intake is starting. It will appear after the next deploy migration.</div>
        @else
            @if ($isManager)
                <section class="dm-section" aria-label="Add intake">
                    <h3>Add work needed</h3>
                    <form method="POST" action="{{ route('intake.store') }}" class="dm-form">
                        @csrf
                        <input name="title" required placeholder="What work is needed?" class="dm-input">
                        <select name="source" class="dm-input">
                            @foreach (['manual','buyer','product_gap','content','social','quality','payment','recurring','system'] as $source)
                                <option value="{{ $source }}">{{ ucwords(str_replace('_', ' ', $source)) }}</option>
                            @endforeach
                        </select>
                        <select name="priority" class="dm-input">
                            <option value="normal">Normal</option><option value="high">High</option>
                            <option value="urgent">Urgent</option><option value="low">Low</option>
                        </select>
                        <input name="due_at" type="datetime-local" class="dm-input">
                        <textarea name="description" placeholder="Details / brief" class="dm-input" rows="2"></textarea>
                        <button type="submit" class="dm-btn dm-btn-primary">Add to intake</button>
                    </form>
                </section>
            @endif

            @forelse ($groups as $group)
                <section class="dm-section" aria-label="Intake {{ $group['label'] }}">
                    <div class="dm-live-head">
                        <h3>{{ $group['label'] }} <span class="dm-pill">{{ $group['count'] }}</span></h3>
                        <span class="dm-note">Oldest {{ $group['oldest_label'] }}</span>
                    </div>
                    @foreach ($group['items'] as $item)
                        <article class="dm-intake-item">
                            <strong>{{ $item['title'] }}</strong>
                            <span class="dm-pill dm-pill-{{ $item['priority'] }}">{{ ucfirst($item['priority']) }}</span>
                            <small>{{ $item['age'] }} @if ($item['due_label']) · Due {{ $item['due_label'] }} @endif</small>
                            @if ($item['description'])<p class="dm-note">{{ $item['description'] }}</p>@endif
                            @if ($isManager)
                                <details class="dm-assign">
                                    <summary class="dm-btn dm-btn-primary">Assign with source assets</summary>
                                    <form method="POST" action="{{ route('intake.assign', $item['id']) }}" class="dm-form">
                                        @csrf
                                        <select name="assigned_to" required class="dm-input">
                                            <option value="">Assign to…</option>
                                            @foreach ($people as $person)
                                                <option value="{{ $person['id'] }}">{{ $person['label'] }}</option>
                                            @endforeach
                                        </select>
                                        <input name="due_at" type="datetime-local" class="dm-input">
                                        <select name="priority" class="dm-input">
                                            <option value="normal">Normal</option><option value="high">High</option>
                                            <option value="urgent">Urgent</option><option value="low">Low</option>
                                        </select>
                                        <textarea name="brief" placeholder="Brief for the assignee" class="dm-input" rows="2"></textarea>
                                        <input name="asset_title" placeholder="Source asset title (required)" class="dm-input">
                                        <input name="asset_url" placeholder="Source link / file URL" class="dm-input">
                                        <select name="asset_type" class="dm-input">
                                            @foreach (['source_link','file','photo','brand','template','sop','example','claim_note'] as $type)
                                                <option value="{{ $type }}">{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                                            @endforeach
                                        </select>
                                        <textarea name="asset_note" placeholder="Asset note / SOP / claim-safety note" class="dm-input" rows="2"></textarea>
                                        <input name="proof_requirement" placeholder="Proof required (e.g. live link + screenshot)" class="dm-input">
                                        <textarea name="checklist" placeholder="Checklist, one per line" class="dm-input" rows="3"></textarea>
                                        <input name="override_reason" placeholder="Override reason (only if asset missing)" class="dm-input">
                                        <button type="submit" class="dm-btn dm-btn-primary">Assign task</button>
                                    </form>
                                </details>
                            @endif
                        </article>
                    @endforeach
                </section>
            @empty
                <div class="dm-empty">Intake clear. New website quotes and contact messages will arrive here automatically.</div>
            @endforelse
        @endif
    </div>
</x-filament-panels::page>
