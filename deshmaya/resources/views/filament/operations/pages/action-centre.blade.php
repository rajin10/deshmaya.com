<x-filament-panels::page>
    <div class="dm-home">
        <section class="dm-section" aria-label="Action centre">
            <div class="dm-live-head">
                <h3>{{ $isManager ? 'Action Centre' : 'My actions' }}</h3>
                <span class="dm-note">{{ $total }} waiting · sorted by severity, then oldest first</span>
                <a class="dm-btn" href="{{ url()->current() }}">Refresh</a>
            </div>

            <div class="dm-pulse dm-action-counts" role="list" aria-label="Action counts">
                @foreach (['approval' => 'approvals', 'quality' => 'quality', 'overdue' => 'overdue', 'blocked' => 'blocked', 'not_started' => 'not started', 'missing_check_in' => 'missing check-in', 'missing_daily_update' => 'missing update', 'urgent_message' => 'urgent messages', 'intake' => 'new intake'] as $key => $label)
                    @if (($counts[$key] ?? 0) > 0)
                        <span role="listitem"><strong>{{ $counts[$key] }}</strong> {{ $label }}</span>
                    @endif
                @endforeach
            </div>

            @forelse ($items as $item)
                <div class="dm-action-row dm-action-{{ $item['tone'] }}">
                    <span class="dm-pill">{{ ucwords(str_replace('_', ' ', $item['type'])) }}</span>
                    <span class="dm-action-body">
                        <strong>{{ $item['title'] }}</strong>
                        <small>{{ $item['meta'] }} @if ($item['age_label']) · {{ $item['age_label'] }} @endif</small>
                    </span>
                    <a class="dm-btn {{ $item['severity'] === 1 ? 'dm-btn-primary' : '' }}" href="{{ $item['link'] }}">{{ $item['action_label'] }} →</a>
                </div>
            @empty
                <div class="dm-empty">All clear. Approvals, quality, overdue work, missing check-ins/updates, urgent messages and new intake will surface here first.</div>
            @endforelse
        </section>
    </div>
</x-filament-panels::page>
