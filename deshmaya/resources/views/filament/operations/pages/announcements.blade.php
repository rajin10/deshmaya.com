<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                @if (! $available)
            <div class="dm-empty">Announcements are starting. They will appear after the next deploy migration.</div>
        @else
            @forelse ($items as $item)
                <article class="dm-section">
                    <div class="dm-live-head">
                        <h2>{{ $item['title'] ?: 'Announcement' }}</h2>
                        @if ($item['urgent'])<span class="dm-pill dm-pill-late">Urgent</span>@endif
                    </div>
                    <p>{{ $item['body'] }}</p>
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
