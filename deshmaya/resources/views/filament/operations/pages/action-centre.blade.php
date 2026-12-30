<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <section class="dm-section" aria-label="Action centre">
            <div class="dm-live-head">
                <h2>{{ $isManager ? 'Action Centre' : 'My actions' }}</h2>
                <span class="dm-note">{{ $total }} waiting · sorted by severity, then oldest first</span>
                <a class="dm-btn" href="{{ url()->current() }}">Refresh</a>
            </div>

            <nav class="dm-chip-row" aria-label="Filter actions">
                <a class="dm-chip {{ $typeFilter === '' ? 'dm-chip-on' : '' }}" @if ($typeFilter === '') aria-current="true" @endif href="{{ url()->current() }}">All {{ $total }}</a>
                @foreach (['approval' => 'Approvals', 'quality' => 'Quality', 'overdue' => 'Overdue', 'blocked' => 'Blocked', 'not_started' => 'Not started', 'missing_check_in' => 'Check-in', 'missing_daily_update' => 'Update', 'urgent_message' => 'Urgent', 'intake' => 'Intake', 'payment_due' => 'Payments', 'payroll_draft' => 'Payroll'] as $key => $label)
                    @if (($counts[$key] ?? 0) > 0)
                        <a class="dm-chip {{ $typeFilter === $key ? 'dm-chip-on' : '' }}" @if ($typeFilter === $key) aria-current="true" @endif href="{{ url()->current() }}?type={{ $key }}">{{ $label }} {{ $counts[$key] }}</a>
                    @endif
                @endforeach
            </nav>

            <div class="dm-pulse dm-action-counts" role="list" aria-label="Action counts">
                @foreach (['approval' => 'approvals', 'quality' => 'quality', 'overdue' => 'overdue', 'blocked' => 'blocked', 'not_started' => 'not started', 'missing_check_in' => 'missing check-in', 'missing_daily_update' => 'missing update', 'urgent_message' => 'urgent messages', 'intake' => 'new intake', 'payment_due' => 'payments due', 'payroll_draft' => 'payroll waiting'] as $key => $label)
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
                    <a class="dm-btn {{ $item['severity'] === 1 ? 'dm-btn-primary' : '' }}" href="{{ $item['link'] }}" aria-label="{{ $item['action_label'] }}: {{ $item['title'] }}">{{ $item['action_label'] }} →</a>
                </div>
            @empty
                {{-- V124: filter e kichu na thakle "All clear" bhul — onno type e kaj thakte pare. --}}
                <div class="dm-empty">@if ($typeFilter !== '' && $total > 0)Nothing in this filter. {{ $total }} waiting in other types — tap All. @else All clear. Approvals, quality, overdue work, missing check-ins/updates, urgent messages, new intake, payments and payroll will surface here first.@endif</div>
            @endforelse
            @php $shownOf = ($typeFilter ?? '') === '' ? ($total ?? 0) : ($counts[$typeFilter] ?? 0); @endphp
            @if ($shownOf > count($items))<p class="dm-note">Showing {{ count($items) }} of {{ $shownOf }} waiting. Oldest first — clear some, then refresh.</p>@endif
        </section>
    </div>
</x-filament-panels::page>
