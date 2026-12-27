<x-filament-panels::page>
    <div class="dm-home">
        @if (session('conversation_status'))<p class="dm-note">{{ session('conversation_status') }}</p>@endif
        @if (session('conversation_error'))<p class="dm-note dm-note-error">{{ session('conversation_error') }}</p>@endif
        @if (! $available)
            <div class="dm-empty">Broadcast is starting. It will appear after the next deploy migration.</div>
        @else
            <section class="dm-section">
                <h3>Send broadcast</h3>
                <form method="POST" action="{{ route('conversations.broadcast') }}" class="dm-form">
                    @csrf
                    <label>Audience
                        <select name="audience" class="dm-input" required>
                            <option value="all">All staff</option>
                            @foreach ($roleOptions as $value => $label)
                                <option value="{{ $value }}">Role: {{ $label }}</option>
                            @endforeach
                            <option value="users">Selected people below</option>
                        </select>
                    </label>
                    <label>Selected people (only for “Selected people”)
                        <select name="user_ids[]" multiple class="dm-input">
                            @foreach ($staff as $member)
                                <option value="{{ $member['id'] }}">{{ $member['name'] }} · {{ $member['designation'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <input name="title" placeholder="Title (e.g. Announcement)" class="dm-input">
                    <textarea name="body" rows="4" required class="dm-input" placeholder="Broadcast message…"></textarea>
                    <label class="dm-note"><input type="checkbox" name="is_urgent" value="1"> Urgent</label>
                    <label class="dm-note"><input type="checkbox" name="pin" value="1"> Pin as announcement</label>
                    <button class="dm-btn dm-btn-primary" type="submit">Send broadcast</button>
                </form>
            </section>

            <section class="dm-section">
                <h3>Recent broadcasts · read receipts</h3>
                @forelse ($recent as $b)
                    <div class="dm-action-row">
                        <span class="dm-pill">{{ $b['read_count'] }}/{{ $b['total'] }} read</span>
                        <span>
                            <strong>{{ $b['title'] }}</strong>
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
