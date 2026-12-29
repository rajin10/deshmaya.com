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
            <a class="dm-qtile dm-qt-violet" href="{{ url($dmBase.'/my-profile') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4.2-6 8-6s7 2 8 6"/></svg>
                <strong>My Profile</strong><small>Photo, phone, password</small></a>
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

        <section class="dm-card dm-qcard" aria-label="Export progress" style="border-left: 4px solid #65a30d">
            <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 19V5M4 15c3-2 5 1 8-1s5 1 8-1V5c-3 2-5-1-8 1S7 5 4 7"/></svg>
                Export progress @if ($exportProgress['demo'])<span class="dm-demo-badge">Demo</span> @endif</h2>
            <div class="dm-bar-row"><span>Steps done</span>
                <span class="dm-bar" role="progressbar" aria-valuenow="{{ $exportProgress['steps_percent'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Export steps done percent"><i style="width: {{ $exportProgress['steps_percent'] }}%"></i></span>
                <strong>{{ $exportProgress['steps_percent'] }}%</strong></div>
            <div class="dm-bar-row"><span>Documents ready</span>
                <span class="dm-bar" role="progressbar" aria-valuenow="{{ $exportProgress['documents_percent'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Documents ready percent"><i class="dm-bar-warn" style="width: {{ $exportProgress['documents_percent'] }}%"></i></span>
                <strong>{{ $exportProgress['documents_percent'] }}%</strong></div>
            @if ($exportProgress['demo'])
                <p class="dm-note dm-demo-note">Demo data — real shipment ele auto bodle jabe.</p>
            @else
                <p class="dm-note">{{ $exportProgress['active'] }} active shipment average.</p>
            @endif
        </section>

        <section class="dm-card dm-qcard" aria-label="New shipment" style="border-left: 4px solid #0f766e">
            <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg> New shipment</h2>
            <form method="POST" action="{{ route('export.shipments.store') }}" class="dm-form dm-export-form">
                @csrf
                <label>Product <input name="product" required maxlength="160" class="dm-input" placeholder="e.g. Green chilli" value="{{ old('product') }}"></label>
                <label>Destination <input name="destination" maxlength="120" class="dm-input" placeholder="e.g. United Kingdom" value="{{ old('destination') }}"></label>
                <label>Origin <input name="origin" maxlength="120" class="dm-input" placeholder="Bangladesh" value="{{ old('origin') }}"></label>
                <label>Status
                    <select name="status" class="dm-input" aria-label="Shipment status">
                        @foreach (['planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held'] as $st)
                            <option value="{{ $st }}">{{ ucwords(str_replace('_', ' ', $st)) }}</option>
                        @endforeach
                    </select></label>
                <label>Departure <input name="departure_date" type="date" class="dm-input" value="{{ old('departure_date') }}"></label>
                <label>Arrival <input name="arrival_date" type="date" class="dm-input" value="{{ old('arrival_date') }}"></label>
                <label>ETA <input name="eta" type="date" class="dm-input" value="{{ old('eta') }}"></label>
                <label>Note <input name="note" maxlength="500" class="dm-input" placeholder="Short note" value="{{ old('note') }}"></label>
                <button type="submit" class="dm-btn dm-btn-primary dm-btn-premium">Add shipment</button>
            </form>
        </section>

        <section class="dm-card dm-qcard" aria-label="Shipments" style="border-left: 4px solid #0284c7">
            <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 17h18M5 17l1.5-6h11L19 17M12 11V5M8 5h8"/></svg> Shipments &amp; export steps</h2>
            @forelse ($shipments as $shipment)
                <article class="dm-shipment">
                    <p class="dm-note">
                        <strong>{{ $shipment['product'] }}</strong> · {{ $shipment['route'] }}
                        · {{ $shipment['status_label'] }} · ETA {{ $shipment['eta'] }}
                        @if ($shipment['note'])<br>{{ $shipment['note'] }} @endif
                    </p>
                    <div class="dm-bar-row"><span>Steps</span>
                        <span class="dm-bar" role="progressbar" aria-valuenow="{{ $shipment['steps_percent'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Steps done, {{ $shipment['product'] }}"><i style="width: {{ $shipment['steps_percent'] }}%"></i></span>
                        <strong>{{ $shipment['steps_percent'] }}%</strong></div>
                    <div class="dm-ticks" aria-label="Export steps, {{ $shipment['product'] }}">
                        @foreach ($shipment['steps'] as $step)
                            <form method="POST" action="{{ route('export.shipments.check', $shipment['id']) }}">@csrf
                                <input type="hidden" name="kind" value="step">
                                <input type="hidden" name="item_key" value="{{ $step['key'] }}">
                                <button type="submit" class="dm-tick {{ $step['done'] ? 'dm-tick-done' : '' }}"
                                    aria-pressed="{{ $step['done'] ? 'true' : 'false' }}"
                                    aria-label="{{ $step['label'] }} {{ $step['done'] ? 'done, tap to reopen' : 'not done, tap to mark done' }}, {{ $shipment['product'] }}">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"> @if ($step['done'])<path d="M5 13l4 4L19 7"/> @else<circle cx="12" cy="12" r="8"/> @endif</svg>
                                    {{ $step['label'] }}</button>
                            </form>
                            @if ($step['done'] && $step['by'])<small class="dm-tick-meta">{{ $step['label'] }}: {{ $step['by'] }} · {{ $step['when'] }}</small> @endif
                        @endforeach
                    </div>
                    <p class="dm-note"><strong>Documents</strong> · {{ $shipment['documents_percent'] }}% ready</p>
                    <div class="dm-ticks" aria-label="Documents, {{ $shipment['product'] }}">
                        @foreach ($shipment['documents'] as $doc)
                            <form method="POST" action="{{ route('export.shipments.check', $shipment['id']) }}">@csrf
                                <input type="hidden" name="kind" value="document">
                                <input type="hidden" name="item_key" value="{{ $doc['key'] }}">
                                <button type="submit" class="dm-tick dm-tick-doc {{ $doc['done'] ? 'dm-tick-done' : '' }}"
                                    aria-pressed="{{ $doc['done'] ? 'true' : 'false' }}"
                                    aria-label="{{ $doc['label'] }} {{ $doc['done'] ? 'ready, tap to reopen' : 'not ready, tap to mark ready' }}, {{ $shipment['product'] }}">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M7 3h7l4 4v14H7z"/><path d="M14 3v4h4"/></svg>
                                    {{ $doc['label'] }}</button>
                            </form>
                        @endforeach
                    </div>
                    <details class="dm-edit-box">
                        <summary>Edit shipment</summary>
                        <form method="POST" action="{{ route('export.shipments.update', $shipment['id']) }}" class="dm-form dm-export-form">
                            @csrf
                            <label>Product <input name="product" required maxlength="160" class="dm-input" value="{{ $shipment['product'] }}"></label>
                            <label>Destination <input name="destination" maxlength="120" class="dm-input" value="{{ $shipment['destination'] }}"></label>
                            <label>Origin <input name="origin" maxlength="120" class="dm-input" value="{{ $shipment['origin'] }}"></label>
                            <label>Status
                                <select name="status" class="dm-input" aria-label="Shipment status, {{ $shipment['product'] }}">
                                    @foreach (['planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held'] as $st)
                                        <option value="{{ $st }}" @selected($shipment['status'] === $st)>{{ ucwords(str_replace('_', ' ', $st)) }}</option>
                                    @endforeach
                                </select></label>
                            <label>Departure <input name="departure_date" type="date" class="dm-input" value="{{ $shipment['departure_input'] }}"></label>
                            <label>Arrival <input name="arrival_date" type="date" class="dm-input" value="{{ $shipment['arrival_input'] }}"></label>
                            <label>ETA <input name="eta" type="date" class="dm-input" value="{{ $shipment['eta_input'] }}"></label>
                            <label>Note <input name="note" maxlength="500" class="dm-input" value="{{ $shipment['note'] }}"></label>
                            <button type="submit" class="dm-btn dm-btn-primary dm-btn-premium">Save shipment</button>
                        </form>
                    </details>
                    @if (in_array($shipment['status'], ['planned', 'packing', 'held'], true))
                    <button type="button" wire:click="toggleHold({{ $shipment['id'] }})"
                        wire:confirm="{{ $shipment['status'] === 'held' ? 'Release quality hold for '.$shipment['product'].'?' : 'Put '.$shipment['product'].' on quality hold?' }}"
                        aria-label="{{ $shipment['status'] === 'held' ? 'Release hold' : 'Quality hold' }}: {{ $shipment['product'] }}"
                        class="dm-btn dm-btn-premium {{ $shipment['status'] === 'held' ? 'dm-btn-primary' : 'dm-btn-hold' }}">
                        {{ $shipment['status'] === 'held' ? 'Release hold' : 'Quality hold' }}
                    </button>
                    @endif
                </article>
            @empty
                <p class="dm-note">No shipment yet. Add the first shipment above, then tick grading to handover step by step.</p>
            @endforelse
        </section>

        <section class="dm-card dm-qcard" aria-label="Quality check" style="border-left: 4px solid #7c3aed">
            <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 3l7 3v5c0 4.5-3 8.5-7 10-4-1.5-7-5.5-7-10V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg> Quality check</h2>
            <form method="POST" action="{{ route('export.quality-checks.store') }}" class="dm-form dm-export-form">
                @csrf
                <label>Product <input name="product" required maxlength="160" class="dm-input" placeholder="e.g. Green chilli" value="{{ old('product') }}"></label>
                <label>Shipment (optional)
                    <select name="shipment_id" class="dm-input" aria-label="Link shipment">
                        <option value="">No shipment link</option>
                        @foreach ($shipments as $shipment)
                            <option value="{{ $shipment['id'] }}">{{ $shipment['product'] }} · {{ $shipment['route'] }}</option>
                        @endforeach
                    </select></label>
                <label>Grade <input name="grade" maxlength="60" class="dm-input" placeholder="e.g. A grade" value="{{ old('grade') }}"></label>
                <label>Score (1-5)
                    <select name="score" class="dm-input" aria-label="Quality score">
                        <option value="">No score</option>
                        @foreach ([5, 4, 3, 2, 1] as $score)<option value="{{ $score }}">{{ $score }}/5</option> @endforeach
                    </select></label>
                <label>Moisture / defect note <input name="note" maxlength="1000" class="dm-input" placeholder="Short note" value="{{ old('note') }}"></label>
                <label>Decision
                    <select name="decision" required class="dm-input" aria-label="Quality decision">
                        <option value="pass">Pass</option>
                        <option value="hold">Hold</option>
                    </select></label>
                <button type="submit" class="dm-btn dm-btn-primary dm-btn-premium">Save quality check</button>
            </form>
            @forelse ($qualityChecks as $check)
                <p class="dm-note"><strong>{{ $check['product'] }}</strong> — {{ $check['decision'] }}
                    @if ($check['grade']) · {{ $check['grade'] }} @endif
                    @if ($check['score']) · {{ $check['score'] }}/5 @endif
                    · {{ $check['by'] }} · {{ $check['when'] }}
                    @if ($check['note'])<br>{{ $check['note'] }} @endif</p>
            @empty
                <p class="dm-note">No quality check yet. First check save korlei ekhane dekhabe.</p>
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

    </div>
</x-filament-panels::page>
</x:parameter>
</atem:invoke>
</atem:function_calls>