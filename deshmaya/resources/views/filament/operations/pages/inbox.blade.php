<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (session('conversation_status'))<p class="dm-note">{{ session('conversation_status') }}</p>@endif
        @if (session('conversation_error'))<p class="dm-note dm-note-error">{{ session('conversation_error') }}</p>@endif
        @if (! $available)
            <div class="dm-empty">Conversation is starting. It will appear after the next deploy migration.</div>
        @else
            <div class="dm-live-head">
                <p class="dm-note">Pick a chat, write below, tap Send.</p><h3>Inbox @if ($unreadTotal > 0)<span class="dm-pill dm-pill-late">{{ $unreadTotal }} unread</span>@endif</h3>
                <form method="GET" class="dm-form dm-form-inline">
                    <input name="q" value="{{ $search }}" placeholder="Search messages" class="dm-input" aria-label="Search messages" maxlength="80">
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
                        <button class="dm-person" type="submit" title="Message {{ $member['name'] }}">
                            <span class="dm-person-photo" style="background: {{ $member['role_color'] }}">
                                @if ($member['photo_url'])<img src="{{ $member['photo_url'] }}" alt="{{ $member['name'] }}">@else{{ $member['initials'] }}@endif
                                <i class="dm-dot dm-dot-{{ $member['presence'] }}"></i>
                            </span>
                            <small>{{ $member['name'] }}</small>
                        </button>
                    </form>
                @endforeach
            </div>

            <div class="dm-columns dm-inbox-columns">
                <section class="dm-section" aria-label="Conversations">
                    @forelse ($conversations as $c)
                        <a class="dm-conv-row {{ $open && $open['id'] === $c['id'] ? 'dm-conv-open' : '' }}"
                           href="{{ url('/'.request()->segment(1).'/'.request()->segment(2).'?conversation='.$c['id'].(request('q') ? '&q='.urlencode(request('q')) : '').(request('type') ? '&type='.urlencode(request('type')) : '')) }}">
                            <span>
                                <strong>{{ $c['title'] }}</strong>
                                <small>{{ ucfirst($c['type']) }} · {{ $c['last_sender'] }}: {{ \Illuminate\Support\Str::limit((string) $c['last_body'], 70) }}</small>
                                <small>{{ $c['last_at'] }}
                                    @foreach ($c['participants'] as $p)
                                        <span class="dm-dot dm-dot-{{ $p['presence'] }}" title="{{ $p['name'] }} · {{ $p['presence'] }}"></span>
                                    @endforeach
                                </small>
                            </span>
                            @if ($c['urgent'])<span class="dm-pill dm-pill-late">Urgent</span>@endif
                            @if ($c['unread'] > 0)<span class="dm-pill dm-pill-present">{{ $c['unread'] }}</span>@endif
                        </a>
                    @empty
                        <div class="dm-empty">No conversations yet. Start a 1:1 above, or assign a task — its thread appears here.</div>
                    @endforelse
                </section>

                <section class="dm-section" aria-label="Open conversation">
                    @if ($open)
                        <div class="dm-live-head">
                            <a class="dm-btn" href="{{ url('/'.request()->segment(1).'/'.request()->segment(2)) }}">← Chats</a>
                            <h3>{{ $open['title'] }}</h3>
                            <span class="dm-note">{{ implode(', ', $open['participants']) }}</span>
                        </div>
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
                                                <a href="{{ $a['url'] }}" target="_blank" rel="noopener"><img class="dm-msg-img" src="{{ $a['url'] }}" alt="{{ $a['name'] }}"></a>
                                            @elseif ($a['is_audio'])
                                                <audio controls src="{{ $a['url'] }}"></audio>
                                            @else
                                                <a href="{{ $a['url'] }}" target="_blank" rel="noopener">{{ $a['name'] }}</a>
                                            @endif
                                        @endforeach
                                        @if (! empty($m['mentions']))<small>Mentioned: {{ implode(', ', $m['mentions']) }}</small>@endif
                                        <span class="dm-msg-actions">
                                            <form method="POST" action="{{ route('messages.pin', $m['id']) }}">@csrf
                                                <button class="dm-btn" type="submit">{{ $m['pinned'] ? 'Unpin' : 'Pin' }}</button></form>
                                            @if ($m['own'] && $m['type'] !== 'system')
                                                <details>
                                                    <summary class="dm-btn">Edit</summary>
                                                    <form method="POST" action="{{ route('messages.update', $m['id']) }}" class="dm-form">
                                                        @csrf
                                                        <textarea name="body" rows="2" maxlength="5000" required class="dm-input" aria-label="Edit message">{{ old('body', $m['body']) }}</textarea>
                                                        <button class="dm-btn dm-btn-primary" type="submit">Save</button>
                                                    </form>
                                                </details>
                                                <form method="POST" action="{{ route('messages.delete', $m['id']) }}">@csrf
                                                    <button class="dm-btn" type="submit" onclick="return confirm('Delete this message?')">Delete</button></form>
                                            @endif
                                            @if ($isManager)
                                                <form method="POST" action="{{ route('messages.convert-to-task', $m['id']) }}" class="dm-form dm-form-inline">@csrf
                                                    <select name="assigned_to" required class="dm-input" aria-label="Assign to">
                                                        <option value="">Assign to…</option>
                                                        @foreach ($staff as $member)
                                                            <option value="{{ $member['id'] }}">{{ $member['name'] }}</option>
                                                        @endforeach
                                                    </select>
                                                    <input type="datetime-local" name="due_at" class="dm-input" aria-label="Due date">
                                                    <button class="dm-btn" type="submit">Make task</button></form>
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
                            <textarea name="body" rows="3" maxlength="5000" class="dm-input" placeholder="Write a message…" aria-label="Message">{{ old('body') }}</textarea>
                            <label class="dm-note">Attach file / photo / voice
                                <input type="file" name="attachments[]" aria-label="Attach files" multiple accept="image/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.txt,.zip">
                            </label>
                            <span class="dm-live-actions">
                                <button type="button" class="dm-btn" id="dm-voice-record">Record voice</button>
                                <span class="dm-note" id="dm-voice-status" role="status"></span>
                                <input type="file" name="attachments[]" id="dm-voice-file" accept="audio/*" aria-label="Recorded voice" hidden>
                            </span>
                            <label class="dm-note"><input type="checkbox" name="is_urgent" value="1"> Urgent — goes to action centre</label>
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
