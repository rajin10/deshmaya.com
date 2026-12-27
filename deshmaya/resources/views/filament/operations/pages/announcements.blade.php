<x-filament-panels::page>
    <div class="dm-home">
        @if (! $available)
            <div class="dm-empty">Announcements are starting. They will appear after the next deploy migration.</div>
        @else
            @forelse ($items as $item)
                <article class="dm-section">
                    <div class="dm-live-head">
                        <h3>{{ $item['title'] ?: 'Announcement' }}</h3>
                        @if ($item['urgent'])<span class="dm-pill dm-pill-late">Urgent</span>@endif
                    </div>
                    <p>{{ $item['body'] }}</p>
                    <p class="dm-note">{{ $item['sender'] }} · {{ $item['at'] }} ·
                        <a href="{{ url('/operations/inbox?conversation='.$item['conversation_id']) }}">Open thread</a></p>
                </article>
            @empty
                <div class="dm-empty">No pinned announcements yet. The Operation Manager pins a broadcast and it stays here.</div>
            @endforelse
        @endif
    </div>
</x-filament-panels::page>
