<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('conversation_status'))<p class="dm-note" role="status">{{ session('conversation_status') }}</p>@endif
        @if (session('conversation_error'))<p class="dm-note dm-note-error" role="alert">{{ session('conversation_error') }}</p>@endif
        @if (! $available)
            <div class="dm-empty">Broadcast is starting. It will appear after the next deploy migration.</div>
        @else
            <section class="dm-section">
                <h2>Send broadcast</h2>
                <form method="POST" action="{{ route('conversations.broadcast') }}" class="dm-form" id="dm-broadcast-form">
                    @csrf
                    <label>Audience
                        {{-- V118: error re-render e audience/manush/urgent/pin old() theke ferot — na hole audience chupchap bodle jeto. --}}
                        <select name="audience" id="dm-broadcast-audience" class="dm-input" required aria-label="Audience">
                            <option value="" @selected(! old('audience'))>Choose audience…</option>
                            <option value="all" @selected(old('audience') === 'all')>All staff</option>
                            @foreach ($roleOptions as $value => $label)
                                <option value="{{ $value }}" @selected(old('audience') === $value)>Role: {{ $label }}</option>
                            @endforeach
                            <option value="users" @selected(old('audience') === 'users')>Selected people below</option>
                        </select>
                    </label>
                    <fieldset class="dm-people-check" id="dm-broadcast-people">
                        <legend>Selected people (only for “Selected people”)</legend>
                        @forelse ($staff as $member)
                            <label><input type="checkbox" name="user_ids[]" value="{{ $member['id'] }}" @checked(in_array((string) $member['id'], array_map('strval', (array) old('user_ids', [])), true))>
                                <span>{{ $member['name'] }}<small>{{ $member['designation'] }}</small></span></label>
                        @empty
                            <p class="dm-note">No staff yet.</p>
                        @endforelse
                    </fieldset>
                    <label>Title <input name="title" maxlength="255" placeholder="Title (e.g. Announcement)" class="dm-input" aria-label="Title (e.g. Announcement)" value="{{ old('title') }}"></label>
                    <label>Message <textarea name="body" rows="4" maxlength="5000" required class="dm-input" placeholder="Broadcast message…" aria-label="Broadcast message">{{ old('body') }}</textarea></label>
                    <label class="dm-check-row"><input type="checkbox" name="is_urgent" value="1" @checked(old('is_urgent'))> Urgent</label>
                    <label class="dm-check-row"><input type="checkbox" name="pin" value="1" @checked(old('pin'))> Pin as announcement</label>
                    <button class="dm-btn dm-btn-primary" type="submit">Send broadcast</button>
                </form>
                <script>
                (function(){var form=document.getElementById('dm-broadcast-form');if(!form)return;
                var audience=document.getElementById('dm-broadcast-audience');
                var people=document.getElementById('dm-broadcast-people');
                function sync(){var selected=audience.value==='users';
                    people.querySelectorAll('input[type="checkbox"]').forEach(function(box){box.disabled=!selected;});
                    people.style.opacity=selected?'1':'.55';}
                audience.addEventListener('change',sync);sync();
                form.addEventListener('submit',function(event){
                    var label=audience.options[audience.selectedIndex].textContent.trim();
                    var count=people.querySelectorAll('input[type="checkbox"]:checked').length;
                    var message=audience.value==='all'?'Send broadcast to ALL staff?'
                        :(audience.value==='users'?'Send broadcast to '+count+' selected people?'
                        :'Send broadcast to '+label+'?');
                    if(!window.confirm(message))event.preventDefault();});})();
                </script>
            </section>

            <section class="dm-section">
                <h2>Recent broadcasts · read receipts</h2>
                @if (($recentTotal ?? 0) > count($recent))<p class="dm-note">Showing latest {{ count($recent) }} of {{ $recentTotal }} broadcasts.</p>@endif
                @forelse ($recent as $b)
                    <div class="dm-action-row">
                        <span class="dm-pill">{{ $b['read_count'] }}/{{ $b['total'] }} read</span>
                        <span>
                            {{-- V124: title na dile recent list e faka heading. --}}
                            <strong>{{ $b['title'] ?: 'Broadcast' }}</strong>
                            <small>{{ $b['body'] }}</small>
                            <small>{{ $b['at'] }}
                                @if (! empty($b['unread_names'])) · Not read yet: {{ implode(', ', $b['unread_names']) }} @endif
                            </small>
                        </span>
                    </div>
                @empty
                    <div class="dm-empty">No broadcasts yet.</div>
                @endforelse
            </section>
        @endif
    </div>
</x-filament-panels::page>
