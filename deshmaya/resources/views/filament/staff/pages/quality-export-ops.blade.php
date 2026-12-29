<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home dm-quality-home">
        @if (session('quality_status'))<p class="dm-note" role="status">{{ session('quality_status') }}</p> @endif

        @php $dmBase = '/'.request()->segment(1); @endphp
        <nav class="dm-qtiles" aria-label="Quick access">
            <a class="dm-qtile dm-qt-green" href="{{ url($dmBase.'/quality-export-ops') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 3l7 3v5c0 4.5-3 8.5-7 10-4-1.5-7-5.5-7-10V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg>
                <strong>Quality &amp; Export</strong><small>Hold / release</small></a>
            <a class="dm-qtile dm-qt-blue" href="{{ url($dmBase.'/quality-review') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3M8.5 11l2 2 3.5-3.5"/></svg>
                <strong>Quality Review</strong><small>My QA score</small></a>
            <a class="dm-qtile dm-qt-violet" href="{{ url($dmBase.'/sop-assets') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 5a2 2 0 012-2h13v16H6a2 2 0 00-2 2V5z"/><path d="M4 19a2 2 0 012-2h13"/></svg>
                <strong>SOP &amp; Assets</strong><small>Checklist, files</small></a>
            <a class="dm-qtile dm-qt-teal" href="{{ url($dmBase.'/inbox') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M21 12a8 8 0 01-8 8H4l2-3a8 8 0 1115-5z"/></svg>
                <strong>Inbox</strong><small>Team chat</small></a>
            <a class="dm-qtile dm-qt-sky" href="{{ url($dmBase.'/team-channel') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.2 3.4-5 6.5-5s5.7 1.8 6.5 5M16 5.5a3.5 3.5 0 010 6M18.5 15.3c1.6.7 2.7 2.3 3 4.7"/></svg>
                <strong>Team Channel</strong><small>All together</small></a>
            <a class="dm-qtile dm-qt-amber" href="{{ url($dmBase.'/announcements') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 11v3l4 1 2 5h2l-1.8-5.2L21 18V5L7 10H3v1z"/><path d="M21 5v13"/></svg>
                <strong>Announcements</strong><small>Office news</small></a>
            <a class="dm-qtile dm-qt-rose" href="{{ url($dmBase.'/daily-updates') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M5 4h14v16H5z"/><path d="M9 9h6M9 13h6M9 17h4"/></svg>
                <strong>Daily Update</strong><small>Today's work</small></a>
            <a class="dm-qtile dm-qt-lime" href="{{ url($dmBase.'/attendance') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                <strong>Attendance</strong><small>My time</small></a>
            <a class="dm-qtile dm-qt-gold" href="{{ url($dmBase.'/my-payslip') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/></svg>
                <strong>My Payslip</strong><small>Only mine</small></a>
        </nav>

        <section class="dm-card dm-qcard" aria-label="Quality pulse" style="border-left: 4px solid #145a32">
            <h2>Quality pulse</h2>
            <div class="dm-pulse">
                <span><strong>{{ $pulse['held'] }}</strong> On hold</span>
                <span><strong>{{ $pulse['packing'] }}</strong> Packing</span>
                <span><strong>{{ $pulse['in_transit'] }}</strong> Shipped / in transit</span>
                <span><strong>{{ $pulse['qa_waiting'] }}</strong> Waiting QA</span>
                <span><strong>{{ $pulse['my_open'] }}</strong> My open tasks</span>
                <span><strong>{{ $pulse['products'] }}</strong> Products</span>
            </div>
            <p class="dm-note">Real numbers only. Hold a shipment here if quality is not ready — Operation Manager sees it at once.</p>
        </section>

        <div class="dm-graphs dm-qgraphs">
            @foreach ([
                ['key' => 'pipeline', 'title' => 'Shipment pipeline', 'sub' => 'Every stage, live count'],
                ['key' => 'qa', 'title' => 'QA decisions · 30 days', 'sub' => $charts['qa']['avg_score'] ? 'Average score '.$charts['qa']['avg_score'].'/5' : 'Approved vs rework'],
                ['key' => 'destinations', 'title' => 'Top destinations', 'sub' => 'Where shipments go'],
                ['key' => 'week', 'title' => 'Shipments · last 7 days', 'sub' => 'New shipment per day'],
                ['key' => 'tasks', 'title' => 'My tasks', 'sub' => 'By status'],
            ] as $chart)
                <section class="dm-card dm-graph dm-qcard" aria-label="{{ $chart['title'] }}">
                    <h2>{{ $chart['title'] }}
                        @if ($charts[$chart['key']]['demo'])<span class="dm-demo-badge">Demo</span> @endif
                    </h2>
                    <p class="dm-note">{{ $chart['sub'] }}</p>
                    @foreach ($charts[$chart['key']]['rows'] as $row)
                        <div class="dm-bar-row">
                            <span>{{ $row['label'] }}</span>
                            <span class="dm-bar" role="img" aria-label="{{ $row['label'] }}: {{ $row['total'] }}"><i class="{{ $row['class'] }}" style="width: {{ $row['percent'] }}%"></i></span>
                            <strong>{{ $row['total'] }}</strong>
                        </div>
                    @endforeach
                    @if ($charts[$chart['key']]['demo'])
                        <p class="dm-note dm-demo-note">Demo data — real shipment/QA ele auto bodle jabe.</p>
                    @endif
                </section>
            @endforeach
        </div>

        <section class="dm-card dm-qcard" aria-label="Shipments" style="border-left: 4px solid #0f766e">
            <h2>Shipments</h2>
            @forelse ($shipments as $shipment)
                <p class="dm-note">
                    <strong>{{ $shipment['product'] }}</strong> · {{ $shipment['route'] }}
                    · {{ $shipment['status_label'] }} · ETA {{ $shipment['eta'] }}
                    @if ($shipment['note'])<br>{{ $shipment['note'] }} @endif
                </p>
                @if (in_array($shipment['status'], ['planned', 'packing', 'held'], true))
                <button type="button" wire:click="toggleHold({{ $shipment['id'] }})"
                    wire:confirm="{{ $shipment['status'] === 'held' ? 'Release quality hold for '.$shipment['product'].'?' : 'Put '.$shipment['product'].' on quality hold?' }}"
                    aria-label="{{ $shipment['status'] === 'held' ? 'Release hold' : 'Quality hold' }}: {{ $shipment['product'] }}"
                    class="dm-btn {{ $shipment['status'] === 'held' ? 'dm-btn-primary' : '' }}">
                    {{ $shipment['status'] === 'held' ? 'Release hold' : 'Quality hold' }}
                </button>
                @endif
            @empty
                <p class="dm-note">No shipment yet. Operation Manager creates shipments; they will show here for quality check.</p>
            @endforelse
        </section>

        <section class="dm-card dm-qcard" aria-label="Recent QA decisions" style="border-left: 4px solid #0284c7">
            <h2>Recent QA decisions</h2>
            @forelse ($qa as $review)
                <p class="dm-note"><strong>{{ $review['task'] }}</strong> — {{ $review['decision'] }}
                    @if ($review['score']) · {{ $review['score'] }}/5 @endif
                    · {{ $review['reviewer'] }} · {{ $review['when'] }}</p>
            @empty
                <p class="dm-note">No QA decision yet.</p>
            @endforelse
        </section>

        <section class="dm-card dm-qcard" aria-label="Export checklist" style="border-left: 4px solid #d97706">
            <h2>Export ready checklist</h2>
            <p class="dm-note">Grading done · Export carton labelled · Documents ready · Cold chain checked · Buyer informed</p>
            <p class="dm-note">Anything not ready? Put the shipment on quality hold and write the reason in your daily update.</p>
        </section>
    </div>
</x-filament-panels::page>
</x:parameter>
</atem:invoke>
</atem:function_calls>