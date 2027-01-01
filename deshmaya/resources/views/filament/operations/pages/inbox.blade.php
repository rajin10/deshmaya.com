<x-filament-panels::page>
    @php $isTeamInbox = request()->segment(1) === 'team'; @endphp
    <style>
        .dm-inbox-columns{grid-template-columns:minmax(240px,.82fr) minmax(0,1.55fr);gap:14px;align-items:start}
        .dm-inbox-columns>.dm-section{min-width:0}
        .dm-inbox-columns .dm-conv-row{align-items:flex-start;padding:12px;border-radius:14px;transition:border-color .15s ease,background .15s ease}
        .dm-inbox-columns .dm-conv-row:hover,.dm-inbox-columns .dm-conv-row:focus-visible{border-color:#86EFAC;background:#F0FDF4}
        .dm-inbox-columns .dm-conv-row:focus-visible{outline:2px solid #15803D;outline-offset:2px}
        .dm-inbox-columns .dm-conv-row>span:first-child{min-width:0;flex:1}
        .dm-inbox-columns .dm-conv-row strong{display:block;overflow-wrap:anywhere;font-size:14px;line-height:1.4}
        .dm-inbox-columns .dm-conv-preview{display:-webkit-box;overflow:hidden;overflow-wrap:anywhere;line-height:1.45;-webkit-box-orient:vertical;-webkit-line-clamp:2}
        .dm-inbox-columns .dm-thread{max-height:min(64vh,640px);min-height:220px;padding:12px;border:1px solid #E2E8F0;border-radius:14px;background:#F8FAFC;overscroll-behavior:contain;scroll-behavior:smooth}
        .dm-inbox-columns .dm-msg{width:100%;max-width:none;margin:0;padding:0;border:0;border-radius:0;background:transparent;box-shadow:none}
        .dm-inbox-columns .dm-msg-content{display:flex;flex:0 1 auto;flex-direction:column;gap:6px;min-width:0;max-width:min(82%,700px)}
        .dm-inbox-columns .dm-msg-body{width:100%;max-width:none;padding:12px 14px;border-radius:14px;color:#1F2937;font-size:15px;line-height:1.6;overflow-wrap:anywhere;box-shadow:0 1px 2px rgba(15,23,42,.05)}
        .dm-inbox-columns .dm-msg-own .dm-msg-body{background:#ECFDF3;border-color:#BBF7D0}
        .dm-inbox-columns .dm-msg-system .dm-msg-body{background:transparent;border-style:dashed;color:#64748B;font-size:13px;box-shadow:none}
        .dm-inbox-columns .dm-msg-body small{color:#64748B;font-size:12px;font-weight:600;line-height:1.5;overflow-wrap:anywhere}
        .dm-inbox-columns .dm-msg-body p{margin:8px 0 2px;font-size:15px;line-height:1.65;white-space:pre-wrap;overflow-wrap:anywhere}
        .dm-inbox-columns .dm-msg-attachment{display:inline-flex;max-width:100%;margin:7px 0;padding:8px 11px;border:1px solid #D8E2EC;border-radius:10px;background:#fff;color:#14532D;font-size:13px;font-weight:600;text-decoration:none;overflow-wrap:anywhere}
        .dm-inbox-columns .dm-msg-image-link{display:inline-block;margin:0;padding:0;border:0;background:transparent}
        .dm-inbox-columns .dm-msg-img{max-width:100%;max-height:360px;object-fit:contain}
        .dm-inbox-columns .dm-msg-body audio{display:block;max-width:100%;margin:8px 0}
        .dm-inbox-columns .dm-msg-actions{display:flex;align-items:center;flex-wrap:wrap;gap:3px;margin:0 4px}
        .dm-inbox-columns .dm-msg-actions>form{display:flex;align-items:center;margin:0}
        .dm-inbox-columns .dm-msg-actions details{display:inline-flex;align-items:center}
        .dm-inbox-columns .dm-msg-actions .dm-msg-action-btn{display:inline-flex;align-items:center;justify-content:center;gap:5px;min-width:32px;min-height:32px;padding:6px;border:1px solid transparent;border-radius:9px;background:transparent;color:#64748B;font-size:12px;font-weight:650;line-height:1.2;text-decoration:none;white-space:nowrap}
        .dm-inbox-columns .dm-msg-actions .dm-msg-action-btn:hover,.dm-inbox-columns .dm-msg-actions .dm-msg-action-btn:focus-visible{border-color:#D1FAE5;background:#F0FDF4;color:#166534}
        .dm-inbox-columns .dm-msg-actions .dm-msg-action-btn svg{width:15px;height:15px;flex:none}
        .dm-inbox-columns .dm-msg-actions .dm-msg-task summary{list-style:none;cursor:pointer}
        .dm-inbox-columns .dm-msg-actions .dm-msg-task summary::-webkit-details-marker{display:none}
        .dm-inbox-columns .dm-msg-actions details[open]{flex:1 1 100%;flex-wrap:wrap}
        .dm-inbox-columns .dm-msg-actions details form{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr) auto;align-items:center;gap:6px;width:100%;margin:4px 0 0}
        .dm-inbox-columns .dm-msg-actions details form .dm-input{width:100%;min-width:0;min-height:34px;padding:6px 8px;border-color:#E2E8F0;border-radius:8px;font-size:12px}
        .dm-inbox-columns .dm-msg-actions details form .dm-btn{grid-column:auto;justify-self:start;min-height:34px;padding:6px 10px;border-radius:8px;font-size:12px}
        .dm-inbox-compose{padding-top:12px;border-top:1px solid #E2E8F0}
        .dm-inbox-compose-entry{display:flex;align-items:stretch;gap:8px}
        .dm-inbox-compose-entry textarea.dm-input{flex:1;width:100%;height:54px;min-height:54px;padding:10px 12px;border:1px solid #CBD5E1;border-radius:12px;background:#fff;color:#17261D;font-size:15px;line-height:1.45;resize:vertical}
        .dm-inbox-send{display:inline-flex;flex:none;align-items:center;justify-content:center;width:46px;min-width:46px;height:46px;min-height:46px;padding:0;border:0;border-radius:13px;background:#14532D;color:#fff;box-shadow:0 5px 14px rgba(20,83,45,.16)}
        .dm-inbox-send:hover{background:#166534}
        .dm-inbox-send svg{width:19px;height:19px}
        .dm-inbox-compose-toolbar{display:flex;align-items:center;flex-wrap:wrap;gap:7px}
        .dm-inbox-compose-toolbar .dm-inbox-tool{position:relative;display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:36px;margin:0;padding:7px 10px;border:1px solid #E2E8F0;border-radius:10px;background:#fff;color:#475569;font-size:12px;font-weight:650;line-height:1.2;cursor:pointer}
        .dm-inbox-compose-toolbar .dm-inbox-tool:hover,.dm-inbox-compose-toolbar .dm-inbox-tool:focus-within{border-color:#BBF7D0;background:#F0FDF4;color:#166534}
        .dm-inbox-compose-toolbar .dm-inbox-tool svg{width:15px;height:15px;flex:none}
        .dm-inbox-compose-toolbar .dm-inbox-attach input{position:absolute;inset:0;width:100%;height:100%;min-height:0;padding:0;opacity:0;cursor:pointer}
        .dm-inbox-compose-toolbar .dm-inbox-file-status{color:#64748B;font-size:11px}
        .dm-inbox-compose-toolbar .dm-inbox-urgent{min-height:36px;margin:0;padding:0 4px;border:0;background:transparent;color:#64748B}
        .dm-inbox-compose-toolbar .dm-inbox-urgent input{accent-color:#15803D}
        .dm-inbox-compose-toolbar .dm-live-actions{display:inline-flex;align-items:center;gap:6px;margin:0}
        .dm-inbox-compose-toolbar .dm-live-actions .dm-note{margin:0;font-size:11px}
        @media(min-width:1024px){
            .dm-footer,.dm-fab-wrap{display:none!important}
            .fi-main{padding-bottom:24px!important}
            .dm-inbox-page-has-open .dm-people-strip{display:none}
            .dm-inbox-columns{align-items:stretch}
            .dm-inbox-columns>.dm-section{height:min(72dvh,680px);min-height:0;overflow:hidden}
            .dm-inbox-columns>.dm-inbox-list{overflow-y:auto}
            .dm-inbox-thread-section{display:flex;flex-direction:column;min-height:0}
            .dm-inbox-thread-section>.dm-live-head{flex:none}
            .dm-inbox-thread-section .dm-inbox-back{display:none}
            .dm-inbox-columns .dm-thread{flex:1;min-height:0;max-height:none;margin:0;overflow-y:auto}
            .dm-inbox-compose{flex:none;gap:7px;margin-top:0;padding-top:10px}
            .dm-inbox-compose-entry textarea.dm-input{height:54px;min-height:54px}
        }
        @media(max-width:900px){
            .dm-inbox-columns{grid-template-columns:minmax(0,1fr)}
            .dm-inbox-has-open .dm-inbox-list{display:none}
            .dm-inbox-columns .dm-thread{max-height:48dvh;min-height:190px;padding:10px}
            .dm-inbox-columns .dm-msg-content{max-width:calc(100% - 42px)}
            .dm-inbox-columns .dm-msg-img{max-height:280px}
        }
        @media(max-width:520px){
            .dm-inbox-columns{gap:10px}
            .dm-inbox-columns>.dm-section{padding:12px}
            .dm-inbox-columns .dm-thread{max-height:42dvh;min-height:170px;padding:8px}
            .dm-inbox-columns .dm-msg-content{max-width:calc(100% - 38px)}
            .dm-inbox-columns .dm-msg-body{padding:10px 12px;font-size:14px}
            .dm-inbox-columns .dm-msg-body p{font-size:14px}
            .dm-inbox-columns .dm-msg-actions details form{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}
            .dm-inbox-columns .dm-msg-actions details form .dm-btn{grid-column:1/-1}
            .dm-inbox-compose-toolbar{gap:6px}
            .dm-inbox-compose-toolbar .dm-inbox-file-status{display:none}
            .dm-inbox-compose{padding-top:10px}
        }
    </style>
    @if ($isTeamInbox)
        <style>
            body:has(.dm-team-inbox){background:#F2F8FD}
            body:has(.dm-team-inbox) .fi-topbar,
            body:has(.dm-team-inbox) .fi-sidebar,
            body:has(.dm-team-inbox) .fi-sidebar-close-overlay,
            body:has(.dm-team-inbox) .fi-layout-sidebar-toggle-btn-ctn,
            body:has(.dm-team-inbox) .fi-header,
            body:has(.dm-team-inbox) .fi-page-header,
            body:has(.dm-team-inbox) .dm-footer,
            body:has(.dm-team-inbox) .dm-bottom-sheet,
            body:has(.dm-team-inbox) .dm-fab-wrap,
            body:has(.dm-team-inbox) .dm-shortcut-help{display:none!important}
            body:has(.dm-team-inbox) .fi-layout{display:block!important}
            body:has(.dm-team-inbox) .fi-main-ctn{display:block!important;width:100%!important;margin:0!important;grid-column:1/-1!important}
            body:has(.dm-team-inbox) .fi-main{max-width:none!important;width:100%!important;margin:0!important;padding:92px 12px calc(96px + env(safe-area-inset-bottom,0px))!important;transform:none!important;animation:none!important}
            body:has(.dm-team-inbox) .fi-page{max-width:960px!important;margin:0 auto!important;padding:0!important}
            body:has(.dm-team-inbox) .dm-global-header{left:50%;right:auto;width:min(960px,calc(100% - 24px));transform:translateX(-50%)}
            .dm-team-inbox{max-width:960px!important;width:100%;margin:0 auto!important;padding:8px 0 20px!important}
            .dm-team-inbox .dm-section{border-color:#DBE8F4;border-radius:18px;box-shadow:0 8px 24px -14px rgba(31,80,50,.25)}
            .dm-team-inbox-nav{position:fixed;left:50%;right:auto;bottom:8px;z-index:100;width:min(460px,calc(100% - 24px));display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:4px;padding:6px 8px calc(6px + env(safe-area-inset-bottom,0px));transform:translateX(-50%);border:1px solid #DBE8F4;border-radius:14px;background:rgba(255,255,255,.97);box-shadow:0 10px 28px rgba(15,31,51,.12);backdrop-filter:blur(12px)}
            .dm-team-inbox-nav a{display:flex;min-width:0;min-height:48px;flex-direction:column;align-items:center;justify-content:center;gap:3px;border-radius:9px;color:#526478;font-size:11px;text-decoration:none}
            .dm-team-inbox-nav a[aria-current=page]{background:#F0FDF4;color:#15803D;font-weight:700}
            .dm-team-inbox-nav svg{width:19px;height:19px;flex:none}
            @media(max-width:640px){.dm-team-inbox{padding-inline:12px!important}.dm-team-inbox-nav{bottom:6px}}
            @media(prefers-reduced-motion:reduce){.dm-team-inbox-nav{backdrop-filter:none}}
        </style>
    @endif
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home dm-inbox-page {{ $open ? 'dm-inbox-page-has-open' : '' }} {{ $isTeamInbox ? 'dm-team-inbox' : '' }}">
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

            <div class="dm-columns dm-inbox-columns {{ $open ? 'dm-inbox-has-open' : '' }}">
                <section class="dm-section dm-inbox-list" aria-label="Conversations">
                    @forelse ($conversations as $c)
                        <a class="dm-conv-row {{ $open && $open['id'] === $c['id'] ? 'dm-conv-open' : '' }}" @if ($open && $open['id'] === $c['id']) aria-current="true" @endif
                           href="{{ url('/'.request()->segment(1).'/'.request()->segment(2).'?conversation='.$c['id'].($search ? '&q='.urlencode($search) : '').($typeFilter ? '&type='.urlencode($typeFilter) : '')) }}">
                            <span>
                                <strong>{{ $c['title'] }}</strong>
                                <small class="dm-conv-preview">{{ ucfirst($c['type']) }} · {{ $c['last_sender'] }}: {{ \Illuminate\Support\Str::limit((string) $c['last_body'], 70) }}</small>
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

                <section class="dm-section dm-inbox-thread-section" aria-label="Open conversation">
                    @if ($open)
                        <div class="dm-live-head">
                            <a class="dm-btn dm-inbox-back" href="{{ url('/'.request()->segment(1).'/'.request()->segment(2)) }}">← Chats</a>
                            <h2>{{ $open['title'] }}</h2>
                            <span class="dm-note">{{ implode(', ', $open['participants']) }}</span>
                        </div>
                        @if (! empty($open['messages_capped']))<p class="dm-note">Showing latest 200 of {{ $open['messages_total'] }} messages.</p>@endif
                        <div class="dm-thread" id="dm-thread" aria-label="Messages">
                            @forelse ($open['messages'] as $m)
                                <article class="dm-msg {{ $m['own'] ? 'dm-msg-own' : '' }} {{ $m['type'] === 'system' ? 'dm-msg-system' : '' }}">
                                    <span class="dm-avatar dm-avatar-sm" style="background: {{ $m['role_color'] }}">{{ $m['initials'] }}</span>
                                    <div class="dm-msg-content">
                                        <div class="dm-msg-body">
                                            <small><strong>{{ $m['sender'] }}</strong> · {{ $m['at'] }}
                                                @if ($m['urgent'])<span class="dm-pill dm-pill-late">Urgent</span>@endif
                                                @if ($m['pinned'])<span class="dm-pill">Pinned</span>@endif
                                                @if ($m['edited'])<span class="dm-note">edited</span>@endif
                                            </small>
                                            @if ($m['body'])<p>{{ $m['body'] }}</p>@endif
                                            @foreach ($m['attachments'] as $a)
                                                @if ($a['is_image'])
                                                    <a class="dm-msg-attachment dm-msg-image-link" href="{{ $a['url'] }}" target="_blank" rel="noopener" aria-label="Open image {{ $a['name'] }} (opens in new tab)"><img class="dm-msg-img" src="{{ $a['url'] }}" alt="{{ $a['name'] }}" loading="lazy" decoding="async"></a>
                                                @elseif ($a['is_audio'])
                                                    <audio controls src="{{ $a['url'] }}"></audio>
                                                @else
                                                    <a class="dm-msg-attachment" href="{{ $a['url'] }}" target="_blank" rel="noopener" aria-label="{{ $a['name'] }} (opens in new tab)">{{ $a['name'] }}</a>
                                                @endif
                                            @endforeach
                                            @if (! empty($m['mentions']))<small>Mentioned: {{ implode(', ', $m['mentions']) }}</small>@endif
                                        </div>
                                        @if (! empty($m['can_pin']) || ($m['own'] && $m['type'] !== 'system') || $isManager)
                                        <div class="dm-msg-actions" aria-label="Message actions">
                                            @if (! empty($m['can_pin']))
                                            <form method="POST" action="{{ route('messages.pin', $m['id']) }}">@csrf
                                                {{-- V121: desired state pathao, double submit e ultabe na. --}}
                                                <input type="hidden" name="is_pinned" value="{{ $m['pinned'] ? 0 : 1 }}">
                                                <button class="dm-btn dm-msg-action-btn" type="submit" title="{{ $m['pinned'] ? 'Unpin' : 'Pin' }}" aria-label="{{ $m['pinned'] ? 'Unpin' : 'Pin' }} message from {{ $m['sender'] }} at {{ $m['at'] }}">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m16 3 5 5-4 1-4 4-1 5-2-2-5 5-2-2 5-5-2-2 5-1 4-4z"/></svg>
                                                    <span class="dm-sr-only">{{ $m['pinned'] ? 'Unpin' : 'Pin' }}</span>
                                                </button></form>
                                            @endif
                                            @if ($m['own'] && $m['type'] !== 'system')
                                                {{-- V109: _form gate — compose/edit fail hole old body sob form e dhukto. --}}
                                                <details @if (old('_form') === 'edit-'.$m['id']) open @endif>
                                                    <summary class="dm-btn dm-msg-action-btn" title="Edit" aria-label="Edit my message at {{ $m['at'] }}">
                                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 5 4 4M4 20l4-.8L19 8a2.1 2.1 0 0 0-3-3L5 16z"/></svg>
                                                    </summary>
                                                    <form method="POST" action="{{ route('messages.update', $m['id']) }}" class="dm-form">
                                                        @csrf
                                                        <input type="hidden" name="_form" value="edit-{{ $m['id'] }}">
                                                        <textarea name="body" rows="2" maxlength="5000" required class="dm-input" aria-label="Edit message">{{ old('_form') === 'edit-'.$m['id'] ? old('body') : $m['body'] }}</textarea>
                                                        <button class="dm-btn dm-btn-primary" type="submit" aria-label="Save edited message at {{ $m['at'] }}">Save</button>
                                                    </form>
                                                </details>
                                                <form method="POST" action="{{ route('messages.delete', $m['id']) }}">@csrf
                                                    <button class="dm-btn dm-msg-action-btn" type="submit" title="Delete" aria-label="Delete my message at {{ $m['at'] }}" onclick="return confirm('Delete this message?')">
                                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M6 7l1 14h10l1-14M9 7V4h6v3"/></svg>
                                                    </button></form>
                                            @endif
                                            @if ($isManager)
                                                @php $dmOldConvert = old('_form') === 'convert-'.$m['id']; @endphp
                                                <details class="dm-msg-task" @if ($dmOldConvert) open @endif>
                                                    <summary class="dm-btn dm-msg-action-btn" title="Create task" aria-label="Create task from message by {{ $m['sender'] }} at {{ $m['at'] }}">
                                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6h11M9 12h11M9 18h7M4 6h.01M4 12h.01M4 18h.01"/><path d="M17 18h5m-2.5-2.5v5"/></svg>
                                                        <span>Task</span>
                                                    </summary>
                                                    <form method="POST" action="{{ route('messages.convert-to-task', $m['id']) }}" class="dm-form dm-form-inline">@csrf
                                                        <input type="hidden" name="_form" value="convert-{{ $m['id'] }}">
                                                        <select name="assigned_to" required class="dm-input" aria-label="Assign to, message by {{ $m['sender'] }} at {{ $m['at'] }}">
                                                            <option value="">Assign to…</option>
                                                            @foreach ($staff as $member)
                                                                <option value="{{ $member['id'] }}" @selected($dmOldConvert && (string) old('assigned_to') === (string) $member['id'])>{{ $member['name'] }}</option>
                                                            @endforeach
                                                        </select>
                                                        <input type="datetime-local" name="due_at" class="dm-input" aria-label="Due date, message by {{ $m['sender'] }} at {{ $m['at'] }}" value="{{ $dmOldConvert ? old('due_at') : '' }}">
                                                        <button class="dm-btn dm-btn-primary" type="submit" aria-label="Make task from message by {{ $m['sender'] }} at {{ $m['at'] }}">Create task</button></form>
                                                </details>
                                            @endif
                                        </div>
                                        @endif
                                    </div>
                                </article>
                            @empty
                                <div class="dm-empty">No message yet.</div>
                            @endforelse
                        </div>
                        <form method="POST" enctype="multipart/form-data"
                              action="{{ route('conversations.messages.store', $open['id']) }}" class="dm-form dm-inbox-compose">
                            @csrf
                            <input type="hidden" name="_form" value="compose">
                            <div class="dm-inbox-compose-entry">
                                <textarea name="body" rows="2" maxlength="5000" class="dm-input" placeholder="Write a message…" aria-label="Message">{{ old('_form') === 'compose' ? old('body') : '' }}</textarea>
                                <button class="dm-btn dm-btn-primary dm-inbox-send" type="submit" aria-label="Send message" title="Send">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                                </button>
                            </div>
                            <div class="dm-inbox-compose-toolbar">
                                <label class="dm-inbox-tool dm-inbox-attach" title="Attach any file type, up to 5 files, 10 MB each">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m8 12.5 7.1-7.1a3.2 3.2 0 0 1 4.5 4.5l-9.2 9.2a5 5 0 0 1-7.1-7.1l9.2-9.2"/></svg>
                                    <span class="dm-inbox-attach-label">Attach</span>
                                    <input type="file" name="attachments[]" aria-label="Attach any file type, up to 5 files, each up to 10 MB" multiple data-dm-max-files="5" data-dm-max-kb="10240">
                                </label>
                                <span class="dm-inbox-file-status" id="dm-attachment-status" role="status">Any file · 10 MB max</span>
                                <span class="dm-live-actions">
                                    <button type="button" class="dm-btn dm-inbox-tool" id="dm-voice-record" title="Record voice">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10a7 7 0 0 0 14 0M12 17v5m-4 0h8"/></svg>
                                        <span>Voice</span>
                                    </button>
                                    <span class="dm-note" id="dm-voice-status" role="status"></span>
                                    <input type="file" name="attachments[]" id="dm-voice-file" accept=".mp3,.wav,.ogg,.m4a,.webm,.mp4,.aac" data-dm-ext="mp3,wav,ogg,m4a,webm,mp4,aac" data-dm-max-files="5" data-dm-max-kb="10240" aria-label="Recorded voice, up to 10 MB" hidden>
                                </span>
                                <label class="dm-inbox-tool dm-inbox-urgent" title="Mark as urgent">
                                    <input type="checkbox" name="is_urgent" value="1" @checked(old('_form') === 'compose' && old('is_urgent'))>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m13 2-9 12h7l-1 8 10-13h-7z"/></svg>
                                    <span>Urgent</span>
                                </label>
                            </div>
                        </form>
                    @else
                        <div class="dm-empty">Choose a chat.</div>
                    @endif
                </section>
            </div>
        @endif
    </div>
    @if ($isTeamInbox)
        <nav class="dm-team-inbox-nav" aria-label="Main">
            <a href="{{ url('/team') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11l9-8 9 8M5 10v10h14V10"/></svg>
                <span>Home</span>
            </a>
            <a href="{{ url('/team/daily-updates') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 4h6v3H9zM7 5H5v16h14V5h-2M8 12h8M8 16h5"/></svg>
                <span>Daily</span>
            </a>
            <a href="{{ url('/team/inbox') }}" aria-current="page">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v16H4zM4 14h5l1 3h4l1-3h5"/></svg>
                <span>Inbox</span>
            </a>
            <a href="{{ url('/team/my-profile') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h2M10 17h10M16 5v4M8 15v4"/></svg>
                <span>Settings</span>
            </a>
        </nav>
    @endif
    <script>
        (function () {
            var thread = document.getElementById('dm-thread');
            if (thread) { thread.scrollTop = thread.scrollHeight; }

            var attachmentPicker = document.querySelector('.dm-inbox-attach input[type="file"]');
            var attachmentStatus = document.getElementById('dm-attachment-status');
            var attachmentLabel = document.querySelector('.dm-inbox-attach-label');
            if (attachmentPicker && attachmentStatus) {
                attachmentPicker.addEventListener('change', function () {
                    var count = attachmentPicker.files ? attachmentPicker.files.length : 0;
                    attachmentStatus.textContent = count
                        ? count + (count === 1 ? ' file selected' : ' files selected')
                        : 'Any file · 10 MB max';
                    if (attachmentLabel) {
                        attachmentLabel.textContent = count
                            ? count + (count === 1 ? ' file' : ' files')
                            : 'Attach';
                    }
                });
            }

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
