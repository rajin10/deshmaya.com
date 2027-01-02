<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (! $available)
            <div class="dm-empty">Announcements are starting. They will appear after the next deploy migration.</div>
        @else
            {{-- V187: cap-50 silent chilo. --}}
            @if (($itemsTotal ?? 0) > count($items))<p class="dm-note">Showing latest {{ count($items) }} of {{ $itemsTotal }} announcements. Unpin old ones to see the rest.</p>@endif
            @forelse ($items as $item)
                <article class="dm-section">
                    <div class="dm-live-head">
                        <h2>{{ $item['title'] ?: 'Announcement' }}</h2>
                        @if ($item['urgent'])<span class="dm-pill dm-pill-late">Urgent</span>@endif
                    </div>
                    @if ($item['body'])<p>{{ $item['body'] }}</p>@endif
                    @foreach ($item['attachments'] ?? [] as $a)
                        @if ($a['is_image'])
                            <a href="{{ $a['url'] }}" target="_blank" rel="noopener" aria-label="Open image {{ $a['name'] }} (opens in new tab)"><img class="dm-msg-img" src="{{ $a['url'] }}" alt="{{ $a['name'] }}" loading="lazy" decoding="async"></a>
                        @elseif ($a['is_audio'])
                            <audio controls src="{{ $a['url'] }}"></audio>
                        @else
                            <a href="{{ $a['url'] }}" target="_blank" rel="noopener" aria-label="{{ $a['name'] }} (opens in new tab)">{{ $a['name'] }}</a>
                        @endif
                    @endforeach
                    <p class="dm-note">{{ $item['sender'] }} · {{ $item['at'] }} ·
                        {{-- V137: hardcoded /operations Team/Quality panel e 403 dito — inbox.blade er moto current panel segment. --}}
                        <a href="{{ url('/'.request()->segment(1).'/inbox?conversation='.$item['conversation_id']) }}" aria-label="Open thread: {{ $item['title'] ?: 'Announcement' }}">Open thread</a></p>
                    @if ($isManager)
                        <form method="POST" action="{{ route('messages.pin', $item['id']) }}">
                            @csrf
                            {{-- V121: desired state (unpin = 0) pathao. --}}
                            <input type="hidden" name="is_pinned" value="0">
                            <button class="dm-btn" type="submit" aria-label="Unpin announcement: {{ $item['title'] ?: 'Announcement' }}" onclick="return confirm('Unpin this announcement?')">Unpin</button>
                        </form>
                    @endif
                </article>
            @empty
                <div class="dm-empty">No pinned announcements yet. The Operation Manager pins a broadcast and it stays here.</div>
            @endforelse
        @endif
    </div>
</x-filament-panels::page>
