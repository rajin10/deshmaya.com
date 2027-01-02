<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('conversation_status'))<p class="dm-note" role="status">{{ session('conversation_status') }}</p>@endif
        @if (session('conversation_error'))<p class="dm-note dm-note-error" role="alert">{{ session('conversation_error') }}</p>@endif
        @if (! $available)
            <div class="dm-empty">Conversation is starting. It will appear after the next deploy migration.</div>
        @else
            <div class="dm-live-head">
                <p class="dm-note">Pick a chat, write below, tap Send.</p><h2>Inbox @if ($unreadTotal > 0)<span class="dm-pill dm-pill-late">{{ $unreadTotal }} unread</span>@endif</h2>
                <form method="GET" class="dm-form dm-form-inline" aria-label="Inbox search and filters">
                    <input name="q" type="search" autocomplete="off" value="{{ $search }}" placeholder="Search messages" class="dm-input" aria-label="Search messages" maxlength="80">
                    <select name="type" class="dm-input" aria-label="Chat type">
                        <option value="">All</option>
                        @foreach (['task' => 'Task threads', 'direct' => 'Direct', 'team' => 'Team', 'broadcast' => 'Broadcast'] as $value => $label)
                            <option value="{{ $value }}" @selected($typeFilter === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <button class="dm-btn" type="submit">Search</button>
                </form>
            </div>

            <div class="dm-people-strip" aria-label="Employees">
                @foreach ($staff as $member)
                    <form method="POST" action="{{ route('conversations.direct') }}">
                        @csrf
                        <input type="hidden" name="user_id" value="{{ $member['id'] }}">
                        <button class="dm-person" type="submit" title="Message {{ $member['name'] }} ({{ $member['presence'] }})" aria-label="Message {{ $member['name'] }}, {{ $member['presence'] }}">
                            <span class="dm-person-photo" style="background: {{ $member['role_color'] }}">
                                @if ($member['photo_url'])<img src="{{ $member['photo_url'] }}" alt="{{ $member['name'] }}" loading="lazy" decoding="async">@else{{ $member['initials'] }}@endif
                                <i class="dm-dot dm-dot-{{ $member['presence'] }}" aria-hidden="true"></i>
                            </span>
                            <small>{{ $member['name'] }}</small>
                        </button>
                    </form>
                @endforeach
            </div>

            <div class="dm-columns dm-inbox-columns">
                <section class="dm-section" aria-label="Conversations">
                    @forelse ($conversations as $c)
                        <a class="dm-conv-row {{ $open && $open['id'] === $c['id'] ? 'dm-conv-open' : '' }}" @if ($open && $open['id'] === $c['id']) aria-current="true" @endif
                           href="{{ url('/'.request()->segment(1).'/'.request()->segment(2).'?conversation='.$c['id'].($search ? '&q='.urlencode($search) : '').($typeFilter ? '&type='.urlencode($typeFilter) : '')) }}">
                            <span>
                                <strong>{{ $c['title'] }}</strong>
                                <small>{{ ucfirst($c['type']) }} · {{ $c['last_sender'] }}: {{ \Illuminate\Support\Str::limit((string) $c['last_body'], 70) }}</small>
                                <small>{{ $c['last_at'] }}
                                    @foreach ($c['participants'] as $p)
                                        <span class="dm-dot dm-dot-{{ $p['presence'] }}" title="{{ $p['name'] }} · {{ $p['presence'] }}" aria-hidden="true"></span><span class="dm-sr-only">{{ $p['name'] }} {{ $p['presence'] }}. </span>
                                    @endforeach
                                </small>
                            </span>
                            @if ($c['urgent'])<span class="dm-pill dm-pill-late">Urgent</span>@endif
                            @if ($c['unread'] > 0)<span class="dm-pill dm-pill-present"><span aria-hidden="true">{{ $c['unread'] }}</span><span class="dm-sr-only">{{ $c['unread'] }} unread</span></span>@endif
                        </a>
                    @empty
                        {{-- V124: search/filter e na mille "yet" bhul message. --}}
                        <div class="dm-empty">@if ($search !== '' || $typeFilter !== '')No chat matches this search/filter. Clear it to see all chats. @else No conversations yet. Start a 1:1 above, or assign a task — its thread appears here.@endif</div>
                    @endforelse
                    @if (($conversationsTotal ?? 0) > count($conversations))<p class="dm-note">Showing {{ count($conversations) }} of {{ $conversationsTotal }} chats.@if (empty($search)) Search to find older.@endif</p>@endif
                </section>

                <section class="dm-section" aria-label="Open conversation">
                    @if ($open)
                        <div class="dm-live-head">
                            <a class="dm-btn" href="{{ url('/'.request()->segment(1).'/'.request()->segment(2)) }}">← Chats</a>
                            <h2>{{ $open['title'] }}</h2>
                            <span class="dm-note">{{ implode(', ', $open['participants']) }}</span>
                        </div>
                        @if (! empty($open['messages_capped']))<p class="dm-note">Showing latest 200 of {{ $open['messages_total'] }} messages.</p>@endif
                        <div class="dm-thread" id="dm-thread" aria-label="Messages">
                            @forelse ($open['messages'] as $m)
                                <article class="dm-msg {{ $m['own'] ? 'dm-msg-own' : '' }} {{ $m['type'] === 'system' ? 'dm-msg-system' : '' }}">
                                    <span class="dm-avatar dm-avatar-sm" style="background: {{ $m['role_color'] }}">{{ $m['initials'] }}</span>
                                    <span class="dm-msg-body">
                                        <small><strong>{{ $m['sender'] }}</strong> · {{ $m['at'] }}
                                            @if ($m['urgent'])<span class="dm-pill dm-pill-late">Urgent</span>@endif
                                            @if ($m['pinned'])<span class="dm-pill">Pinned</span>@endif
                                            @if ($m['edited'])<span class="dm-note">edited</span>@endif
                                        </small>
                                        @if ($m['body'])<p>{{ $m['body'] }}</p>@endif
                                        @foreach ($m['attachments'] as $a)
                                            @if ($a['is_image'])
                                                <a href="{{ $a['url'] }}" target="_blank" rel="noopener" aria-label="Open image {{ $a['name'] }} (opens in new tab)"><img class="dm-msg-img" src="{{ $a['url'] }}" alt="{{ $a['name'] }}" loading="lazy" decoding="async"></a>
                                            @elseif ($a['is_audio'])
                                                <audio controls src="{{ $a['url'] }}"></audio>
                                            @else
                                                <a href="{{ $a['url'] }}" target="_blank" rel="noopener" aria-label="{{ $a['name'] }} (opens in new tab)">{{ $a['name'] }}</a>
                                            @endif
                                        @endforeach
                                        @if (! empty($m['mentions']))<small>Mentioned: {{ implode(', ', $m['mentions']) }}</small>@endif
                                        <span class="dm-msg-actions">
                                            @if (! empty($m['can_pin']))
                                            <form method="POST" action="{{ route('messages.pin', $m['id']) }}">@csrf
                                                {{-- V121: desired state pathao, double submit e ultabe na. --}}
                                                <input type="hidden" name="is_pinned" value="{{ $m['pinned'] ? 0 : 1 }}">
                                                <button class="dm-btn" type="submit" aria-label="{{ $m['pinned'] ? 'Unpin' : 'Pin' }} message from {{ $m['sender'] }} at {{ $m['at'] }}">{{ $m['pinned'] ? 'Unpin' : 'Pin' }}</button></form>
                                            @endif
                                            @if ($m['own'] && $m['type'] !== 'system')
                                                {{-- V109: _form gate — compose/edit fail hole old body sob form e dhukto. --}}
                                                <details @if (old('_form') === 'edit-'.$m['id']) open @endif>
                                                    <summary class="dm-btn" aria-label="Edit my message at {{ $m['at'] }}">Edit</summary>
                                                    <form method="POST" action="{{ route('messages.update', $m['id']) }}" class="dm-form">
                                                        @csrf
                                                        <input type="hidden" name="_form" value="edit-{{ $m['id'] }}">
                                                        <textarea name="body" rows="2" maxlength="5000" required class="dm-input" aria-label="Edit message">{{ old('_form') === 'edit-'.$m['id'] ? old('body') : $m['body'] }}</textarea>
                                                        <button class="dm-btn dm-btn-primary" type="submit" aria-label="Save edited message at {{ $m['at'] }}">Save</button>
                                                    </form>
                                                </details>
                                                <form method="POST" action="{{ route('messages.delete', $m['id']) }}">@csrf
                                                    <button class="dm-btn" type="submit" aria-label="Delete my message at {{ $m['at'] }}" onclick="return confirm('Delete this message?')">Delete</button></form>
                                            @endif
                                            @if ($isManager)
                                                <form method="POST" action="{{ route('messages.convert-to-task', $m['id']) }}" class="dm-form dm-form-inline">@csrf
                                                    <input type="hidden" name="_form" value="convert-{{ $m['id'] }}">
                                                    @php $dmOldConvert = old('_form') === 'convert-'.$m['id']; @endphp
                                                    <select name="assigned_to" required class="dm-input" aria-label="Assign to, message by {{ $m['sender'] }} at {{ $m['at'] }}">
                                                        <option value="">Assign to…</option>
                                                        @foreach ($assignableStaff ?? $staff as $member)
                                                            <option value="{{ $member['id'] }}" @selected($dmOldConvert && (string) old('assigned_to') === (string) $member['id'])>{{ $member['name'] }}</option>
                                                        @endforeach
                                                    </select>
                                                    <input type="datetime-local" name="due_at" class="dm-input" aria-label="Due date, message by {{ $m['sender'] }} at {{ $m['at'] }}" value="{{ $dmOldConvert ? old('due_at') : '' }}">
                                                    <button class="dm-btn" type="submit" aria-label="Make task from message by {{ $m['sender'] }} at {{ $m['at'] }}">Make task</button></form>
                                            @endif
                                        </span>
                                    </span>
                                </article>
                            @empty
                                <div class="dm-empty">No message yet.</div>
                            @endforelse
                        </div>
                        <form method="POST" enctype="multipart/form-data"
                              action="{{ route('conversations.messages.store', $open['id']) }}" class="dm-form">
                            @csrf
                            <input type="hidden" name="_form" value="compose">
                            <textarea name="body" rows="3" maxlength="5000" class="dm-input" placeholder="Write a message…" aria-label="Message">{{ old('_form') === 'compose' ? old('body') : '' }}</textarea>
                            <label class="dm-note">Attach file / photo / voice
                                <input type="file" name="attachments[]" aria-label="Attach files, photo, audio, PDF, doc, sheet, text or zip, up to 5 files, each up to 10 MB" multiple data-dm-max-files="5" data-dm-max-kb="10240" data-dm-ext="jpg,jpeg,png,gif,webp,pdf,mp3,wav,ogg,m4a,webm,mp4,aac,doc,docx,xls,xlsx,txt,zip" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.mp3,.wav,.ogg,.m4a,.webm,.mp4,.aac,.doc,.docx,.xls,.xlsx,.txt,.zip">
                            </label>
                            <span class="dm-live-actions">
                                <button type="button" class="dm-btn" id="dm-voice-record">Record voice</button>
                                <span class="dm-note" id="dm-voice-status" role="status"></span>
                                <input type="file" name="attachments[]" id="dm-voice-file" accept=".mp3,.wav,.ogg,.m4a,.webm,.mp4,.aac" data-dm-ext="mp3,wav,ogg,m4a,webm,mp4,aac" data-dm-max-files="5" data-dm-max-kb="10240" aria-label="Recorded voice, up to 10 MB" hidden>
                            </span>
                            <label class="dm-note"><input type="checkbox" name="is_urgent" value="1" @checked(old('_form') === 'compose' && old('is_urgent'))> Urgent — goes to action centre</label>
                            <button class="dm-btn dm-btn-primary" type="submit">Send</button>
                        </form>
                    @else
                        <div class="dm-empty">Choose a chat.</div>
                    @endif
                </section>
            </div>
        @endif
    </div>
    <script>
        (function () {
            var thread = document.getElementById('dm-thread');
            if (thread) { thread.scrollTop = thread.scrollHeight; }

            var recordBtn = document.getElementById('dm-voice-record');
            var voiceFile = document.getElementById('dm-voice-file');
            var voiceStatus = document.getElementById('dm-voice-status');
            if (!recordBtn || !voiceFile) { return; }
            if (!navigator.mediaDevices || !window.MediaRecorder) {
                recordBtn.disabled = true;
                if (voiceStatus) { voiceStatus.textContent = 'Recording not supported here. Attach a voice file instead.'; }
                return;
            }
            var recorder = null;
            var chunks = [];
            recordBtn.addEventListener('click', function () {
                if (recorder && recorder.state === 'recording') {
                    recorder.stop();
                    return;
                }
                navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
                    chunks = [];
                    recorder = new MediaRecorder(stream);
                    recorder.ondataavailable = function (event) {
                        if (event.data && event.data.size) { chunks.push(event.data); }
                    };
                    recorder.onstop = function () {
                        stream.getTracks().forEach(function (track) { track.stop(); });
                        var type = recorder.mimeType || 'audio/webm';
                        var ext = type.indexOf('mp4') !== -1 ? 'mp4' : (type.indexOf('ogg') !== -1 ? 'ogg' : 'webm');
                        var file = new File(chunks, 'voice-note.' + ext, { type: type });
                        // V122: boro voice Send e reject hoye
                        // recording hariye jeto — agei bolo.
                        if (file.size > 10240 * 1024) {
                            voiceFile.value = '';
                            recordBtn.textContent = 'Record again';
                            if (voiceStatus) { voiceStatus.textContent = 'Voice too long. Record a shorter one.'; }
                            return;
                        }
                        var transfer = new DataTransfer();
                        transfer.items.add(file);
                        voiceFile.files = transfer.files;
                        recordBtn.textContent = 'Record again';
                        if (voiceStatus) { voiceStatus.textContent = 'Voice ready. Tap Send.'; }
                    };
                    recorder.start();
                    recordBtn.textContent = 'Stop recording';
                    if (voiceStatus) { voiceStatus.textContent = 'Recording…'; }
                }).catch(function () {
                    if (voiceStatus) { voiceStatus.textContent = 'Microphone blocked. Attach a voice file instead.'; }
                });
            });
        })();
    </script>
</x-filament-panels::page>
