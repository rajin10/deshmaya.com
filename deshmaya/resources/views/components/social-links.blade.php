@php
    $networks = [
        'facebook' => ['label' => 'Facebook', 'path' => 'M13.5 21v-7h2.4l.4-3h-2.8V9.1c0-.9.3-1.5 1.6-1.5h1.3V4.9c-.3 0-1.1-.1-2-.1-2 0-3.4 1.2-3.4 3.5V11H8.5v3H11v7h2.5Z'],
        'instagram' => ['label' => 'Instagram', 'path' => 'M12 8.8A3.2 3.2 0 1 0 12 15.2 3.2 3.2 0 0 0 12 8.8Zm0-2.1a5.3 5.3 0 1 1 0 10.6 5.3 5.3 0 0 1 0-10.6Zm6.9-.3a1.2 1.2 0 1 1-2.4 0 1.2 1.2 0 0 1 2.4 0ZM12 4.2c2.5 0 2.8 0 3.8.1 2.6.1 3.8 1.3 3.9 3.9 0 1 .1 1.3.1 3.8s0 2.8-.1 3.8c-.1 2.6-1.3 3.8-3.9 3.9-1 .1-1.3.1-3.8.1s-2.8 0-3.8-.1c-2.6-.1-3.8-1.3-3.9-3.9C4.2 14.8 4.2 14.5 4.2 12s0-2.8.1-3.8C4.4 5.6 5.6 4.4 8.2 4.3 9.2 4.2 9.5 4.2 12 4.2Z'],
        'linkedin' => ['label' => 'LinkedIn', 'path' => 'M6.9 8.6H4.2V20h2.7V8.6ZM5.5 7.3a1.6 1.6 0 1 0 0-3.2 1.6 1.6 0 0 0 0 3.2ZM20 13.4c0-3-1.6-4.9-4.2-4.9-1.5 0-2.4.7-3 1.4V8.6H10V20h2.8v-5.9c0-1.3.6-2.1 1.8-2.1 1.1 0 1.7.7 1.7 2.1V20H20v-6.6Z'],
        'youtube' => ['label' => 'YouTube', 'path' => 'M21.6 7.2a2.5 2.5 0 0 0-1.8-1.8C18.2 5 12 5 12 5s-6.2 0-7.8.4A2.5 2.5 0 0 0 2.4 7.2 26 26 0 0 0 2 12a26 26 0 0 0 .4 4.8 2.5 2.5 0 0 0 1.8 1.8c1.6.4 7.8.4 7.8.4s6.2 0 7.8-.4a2.5 2.5 0 0 0 1.8-1.8A26 26 0 0 0 22 12a26 26 0 0 0-.4-4.8ZM10 15.2V8.8L15.5 12 10 15.2Z'],
        'x' => ['label' => 'X', 'path' => 'M17.8 4h2.7l-6 6.8L21.5 20h-5.5l-4.3-5.6L6.7 20H4l6.4-7.3L3.7 4h5.7l3.9 5.1L17.8 4Zm-1 14.4h1.5L8.6 5.5H7l9.8 12.9Z'],
        'tiktok' => ['label' => 'TikTok', 'path' => 'M16.6 4c.4 2 1.7 3.4 3.9 3.7v3c-1.5 0-2.8-.5-3.9-1.3v6.4c0 3.4-2.4 5.7-5.6 5.7A5.4 5.4 0 0 1 5.5 16c0-3.2 2.7-5.6 6-5.3v3.1c-1.6-.4-3 .7-3 2.2 0 1.4 1.1 2.5 2.5 2.5 1.5 0 2.6-1.1 2.6-2.9V4h3Z'],
    ];
@endphp
<div {{ $attributes->merge(['class' => 'social-links']) }}>
    @foreach($networks as $network => $social)
        @if($url = setting("social.$network", config("site-settings.groups.social.values.$network")))
            <a href="{{ $url }}" data-network="{{ $network }}" target="_blank" rel="noopener noreferrer" aria-label="Follow Desh Maya on {{ $social['label'] }}" title="{{ $social['label'] }}">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="{{ $social['path'] }}"/></svg>
            </a>
        @endif
    @endforeach
</div>
