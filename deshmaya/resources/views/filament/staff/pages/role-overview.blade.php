<x-filament-panels::page>
    <div class="dm-shell">
        <header class="dm-hero">
            <div class="dm-glass">
                <div class="dm-avatar-lg">{{ $me['initials'] }}</div>
                <h1>{{ $me['name'] }}</h1>
                <p class="dm-designation">{{ strtoupper($me['role']) }} · DESH MAYA</p>
                <p class="dm-focus">{{ $focus }}</p>
            </div>
            <div class="dm-pulse">
                <div><strong>{{ $openTasks }}</strong><span>My tasks</span></div>
                <div><strong>{{ $intakeOpen }}</strong><span>Work needed</span></div>
                <div><strong>{{ $attendance['checked_in'] ?? false ? 'In' : 'Out' }}</strong><span>Check-in</span></div>
            </div>
        </header>
        <section class="dm-card">
            <h3>Aajker kaj</h3>
            @forelse ($myTasks as $task)
                <div class="dm-row"><span>{{ $task['title'] }}</span><small>{{ $task['status'] }} · {{ $task['due'] ?? 'No deadline' }}</small></div>
            @empty
                <p class="dm-note">Ekhon kono kaj nai. Operation Manager kaj dile ekhane asbe.</p>
            @endforelse
        </section>
        <section class="dm-quick">
            <form method="POST" action="{{ route('attendance.check-in') }}">@csrf<button class="dm-btn" type="submit">Check-in</button></form>
            <form method="POST" action="{{ route('attendance.check-out') }}">@csrf<button class="dm-btn dm-btn-ghost" type="submit">Check-out</button></form>
        </section>
    </div>
</x-filament-panels::page>
