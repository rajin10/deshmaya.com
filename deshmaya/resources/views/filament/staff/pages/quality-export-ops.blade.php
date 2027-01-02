<x-filament-panels::page>
    {{-- V153: old input middleware filter kore; blade re-flash old value dhore rakhto. --}}
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home dm-quality-home">
        @if (session('quality_status'))<p class="dm-note" role="status">{{ session('quality_status') }}</p> @endif
        @if (session('quality_error'))<p class="dm-note dm-note-error" role="alert">{{ session('quality_error') }}</p> @endif
        {{-- V104: validation error age ekhane dekha jeto na — form
             faka fire ele user bujhto na ki vul. --}}
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert"> @foreach ($errors->all() as $error)<p>{{ $error }}</p> @endforeach</div> @endif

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
            {{-- V121: destinations note e Other shoho jog total er sathe mile. --}}
            @foreach ([
                ['key' => 'pipeline', 'title' => 'Shipment pipeline', 'sub' => 'Every stage, live count'],
                ['key' => 'qa', 'title' => 'QA decisions · 30 days + undated', 'sub' => $charts['qa']['avg_score'] ? 'Average score '.$charts['qa']['avg_score'].'/5' : 'Approved vs rework'],
                ['key' => 'destinations', 'title' => 'Top destinations', 'sub' => ! $charts['destinations']['demo'] && ($charts['destinations']['total'] ?? 0) > 0 ? 'Showing '.collect($charts['destinations']['rows'])->sum('total').' of '.$charts['destinations']['total'].' shipments' : 'Where shipments go'],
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
            @elseif (($exportProgress['active'] ?? 0) === 0)
                <p class="dm-note">No active shipment now. Add a new shipment to see progress.</p>
            @else
                <p class="dm-note">{{ $exportProgress['active'] }} active shipment average.</p>
            @endif
        </section>

        <section class="dm-card dm-qcard" aria-label="New shipment" style="border-left: 4px solid #0f766e">
            <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg> New shipment</h2>
            @php $oldNewShipment = old('_form') === 'new_shipment'; @endphp
            {{-- V117: create ei delivered hole ar bodlano jay na — confirm. --}}
            <form method="POST" action="{{ route('export.shipments.store') }}" class="dm-form dm-export-form"
                onsubmit="return this.querySelector('[name=status]').value !== 'delivered' || confirm('Mark delivered? Delivered status cannot be changed later.')">
                @csrf
                <input type="hidden" name="_form" value="new_shipment">
                <label>Product <input name="product" required maxlength="180" class="dm-input" placeholder="e.g. Green chilli" value="{{ $oldNewShipment ? old('product') : '' }}"></label>
                <label>Destination <input name="destination" maxlength="100" class="dm-input" placeholder="e.g. United Kingdom" value="{{ $oldNewShipment ? old('destination') : '' }}"></label>
                <label>Origin <input name="origin" maxlength="120" class="dm-input" placeholder="Bangladesh" value="{{ $oldNewShipment ? old('origin') : '' }}"></label>
                <label>Status
                    <select name="status" class="dm-input" aria-label="Shipment status">
                        @foreach (['planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held'] as $st)
                            <option value="{{ $st }}" @selected(($oldNewShipment ? old('status', 'planned') : 'planned') === $st)>{{ ucwords(str_replace('_', ' ', $st)) }}</option>
                        @endforeach
                    </select></label>
                {{-- V182: server er ±2 bochor bound picker ei, submit er pore error na. --}}
                <label>Departure <input name="departure_date" type="date" class="dm-input" min="{{ now('Asia/Dhaka')->subYears(2)->toDateString() }}" max="{{ now('Asia/Dhaka')->addYears(2)->toDateString() }}" value="{{ $oldNewShipment ? old('departure_date') : '' }}"></label>
                <label>Arrival <input name="arrival_date" type="date" class="dm-input" min="{{ now('Asia/Dhaka')->subYears(2)->toDateString() }}" max="{{ now('Asia/Dhaka')->addYears(2)->toDateString() }}" value="{{ $oldNewShipment ? old('arrival_date') : '' }}"></label>
                <label>ETA <input name="eta" type="date" class="dm-input" min="{{ now('Asia/Dhaka')->subYears(2)->toDateString() }}" max="{{ now('Asia/Dhaka')->addYears(2)->toDateString() }}" value="{{ $oldNewShipment ? old('eta') : '' }}"></label>
                <label>Note <input name="note" maxlength="500" class="dm-input" placeholder="Short note" value="{{ $oldNewShipment ? old('note') : '' }}"></label>
                <button type="submit" class="dm-btn dm-btn-primary dm-btn-premium">Add shipment</button>
            </form>
        </section>

        <section class="dm-card dm-qcard" aria-label="Shipments" style="border-left: 4px solid #0284c7">
            <h2><svg class="dm-sec-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 17h18M5 17l1.5-6h11L19 17M12 11V5M8 5h8"/></svg> Shipments &amp; export steps</h2>
            @if (($shipmentsTotal ?? 0) > count($shipments))
                <p class="dm-note">Showing {{ count($shipments) }} of {{ $shipmentsTotal }} shipments. @if (! ($showAllShipments ?? false))<a href="{{ request()->fullUrlWithQuery(['shipments' => 'all']) }}" aria-label="Show more shipments">Show more</a>@endif</p>
            @endif
            @forelse ($shipments as $shipment)
                <article class="dm-shipment">
                    <p class="dm-note">
                        <strong>{{ $shipment['product'] }}</strong> · {{ $shipment['route'] }}
                        · {{ $shipment['status_label'] }} · {{ $shipment['eta_label'] ?? 'ETA' }} {{ $shipment['eta'] }}
                        @if ($shipment['overdue'] ?? false)<span class="dm-pill dm-pill-late">{{ $shipment['eta_label'] ?? 'ETA' }} overdue</span>@endif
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
                                <input type="hidden" name="is_done" value="{{ $step['done'] ? 0 : 1 }}">
                                <input type="hidden" name="expected_updated_at" value="{{ $step['note_updated_at'] ?? '' }}">
                                @php $dmTickLocked = in_array($shipment['status'], ['held', 'delivered'], true); @endphp
                                {{-- V167: shipped/in_transit hole step lock, document khola. --}}
                                @php $dmStepLocked = $dmTickLocked || in_array($shipment['status'], ['shipped', 'in_transit'], true) || str_starts_with((string) $shipment['status'], 'legacy:'); @endphp
                                <button type="submit" class="dm-tick {{ $step['done'] ? 'dm-tick-done' : '' }}" @disabled($dmStepLocked)
                                    aria-pressed="{{ $step['done'] ? 'true' : 'false' }}"
                                    aria-label="{{ $step['label'] }} {{ $dmStepLocked ? 'locked, shipment '.$shipment['status_label'] : ($step['done'] ? 'done, tap to reopen' : 'not done, tap to mark done') }}, {{ $shipment['product'] }}">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"> @if ($step['done'])<path d="M5 13l4 4L19 7"/> @else<circle cx="12" cy="12" r="8"/> @endif</svg>
                                    {{ $step['label'] }}</button>
                            </form>
                            @if ($step['done'] && $step['by'])<small class="dm-tick-meta">{{ $step['label'] }}: {{ $step['by'] }} · {{ $step['when'] }}@if ($step['note'] ?? null) · {{ $step['note'] }}@endif</small>
                            @elseif ($step['note'] ?? null)<small class="dm-tick-meta">{{ $step['label'] }} note: {{ $step['note'] }}</small>@endif
                            {{-- V119: tick note deyar upay chilo na (controller chilo, UI na). --}}
                            @if (! $dmStepLocked)
                            {{-- V124: validation error e typed tick note hariye jeto — old() restore + box open. --}}
                            @php $dmOldTickNote = old('_form') === 'tick-note-'.$shipment['id'].'-step-'.$step['key']; @endphp
                            <details class="dm-tick-note-box" @if ($dmOldTickNote) open @endif>
                                <summary aria-label="Note for {{ $step['label'] }}, {{ $shipment['product'] }}">{{ ($step['note'] ?? null) ? 'Edit note' : 'Add note' }}: {{ $step['label'] }}</summary>
                                <form method="POST" action="{{ route('export.shipments.check', $shipment['id']) }}" class="dm-form dm-form-inline">
                                    @csrf
                                    <input type="hidden" name="_form" value="tick-note-{{ $shipment['id'] }}-step-{{ $step['key'] }}">
                                    <input type="hidden" name="kind" value="step">
                                    <input type="hidden" name="item_key" value="{{ $step['key'] }}">
                                    <input type="hidden" name="expected_updated_at" value="{{ $dmOldTickNote ? old('expected_updated_at', $step['note_updated_at'] ?? '') : ($step['note_updated_at'] ?? '') }}">
                                    {{-- V121: note form e is_done na — stale page er purono tick note save e ferot asto; controller current tick rakhe. --}}
                                    <input name="note" maxlength="500" class="dm-input" placeholder="Short note. No phone or email." aria-label="Note for {{ $step['label'] }}" value="{{ $dmOldTickNote ? old('note') : ($step['note_input'] ?? '') }}">
                                    <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Save note for {{ $step['label'] }}">Save note</button>
                                </form>
                            </details>
                            @endif
                        @endforeach
                    </div>
                    <p class="dm-note"><strong>Documents</strong> · {{ $shipment['documents_percent'] }}% ready</p>
                    <div class="dm-ticks" aria-label="Documents, {{ $shipment['product'] }}">
                        @foreach ($shipment['documents'] as $doc)
                            <form method="POST" action="{{ route('export.shipments.check', $shipment['id']) }}">@csrf
                                <input type="hidden" name="kind" value="document">
                                <input type="hidden" name="item_key" value="{{ $doc['key'] }}">
                                <input type="hidden" name="is_done" value="{{ $doc['done'] ? 0 : 1 }}">
                                <input type="hidden" name="expected_updated_at" value="{{ $doc['note_updated_at'] ?? '' }}">
                                <button type="submit" class="dm-tick dm-tick-doc {{ $doc['done'] ? 'dm-tick-done' : '' }}" @disabled($dmTickLocked)
                                    aria-pressed="{{ $doc['done'] ? 'true' : 'false' }}"
                                    aria-label="{{ $doc['label'] }} {{ $dmTickLocked ? 'locked, shipment '.$shipment['status_label'] : ($doc['done'] ? 'ready, tap to reopen' : 'not ready, tap to mark ready') }}, {{ $shipment['product'] }}">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M7 3h7l4 4v14H7z"/><path d="M14 3v4h4"/></svg>
                                    {{ $doc['label'] }}</button>
                            </form>
                            @if ($doc['done'] && $doc['by'])<small class="dm-tick-meta">{{ $doc['label'] }}: {{ $doc['by'] }} · {{ $doc['when'] }}@if ($doc['note'] ?? null) · {{ $doc['note'] }}@endif</small>
                            @elseif ($doc['note'] ?? null)<small class="dm-tick-meta">{{ $doc['label'] }} note: {{ $doc['note'] }}</small>@endif
                            @if (! $dmTickLocked)
                            @php $dmOldTickNote = old('_form') === 'tick-note-'.$shipment['id'].'-document-'.$doc['key']; @endphp
                            <details class="dm-tick-note-box" @if ($dmOldTickNote) open @endif>
                                <summary aria-label="Note for {{ $doc['label'] }}, {{ $shipment['product'] }}">{{ ($doc['note'] ?? null) ? 'Edit note' : 'Add note' }}: {{ $doc['label'] }}</summary>
                                <form method="POST" action="{{ route('export.shipments.check', $shipment['id']) }}" class="dm-form dm-form-inline">
                                    @csrf
                                    <input type="hidden" name="_form" value="tick-note-{{ $shipment['id'] }}-document-{{ $doc['key'] }}">
                                    <input type="hidden" name="kind" value="document">
                                    <input type="hidden" name="item_key" value="{{ $doc['key'] }}">
                                    <input type="hidden" name="expected_updated_at" value="{{ $dmOldTickNote ? old('expected_updated_at', $doc['note_updated_at'] ?? '') : ($doc['note_updated_at'] ?? '') }}">
                                    {{-- V121: note form e is_done na — stale page er purono tick note save e ferot asto; controller current tick rakhe. --}}
                                    <input name="note" maxlength="500" class="dm-input" placeholder="Short note. No phone or email." aria-label="Note for {{ $doc['label'] }}" value="{{ $dmOldTickNote ? old('note') : ($doc['note_input'] ?? '') }}">
                                    <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Save note for {{ $doc['label'] }}">Save note</button>
                                </form>
                            </details>
                            @endif
                        @endforeach
                    </div>
                    @php $oldEditShipment = old('_form') === 'edit_shipment_'.$shipment['id']; @endphp
                    {{-- V153: delivered shipment edit form dead-end chilo (server sob save reject) — form er bodle note. --}}
                    {{-- V155: OM/admin correction parbe — tader form, Quality ke note. --}}
                    @php $dmCanCorrectDelivered = auth()->user() && (auth()->user()->is_admin || auth()->user()->isOperationManager()); @endphp
                    @if ($shipment['status'] === 'delivered' && ! $dmCanCorrectDelivered)
                    <p class="dm-note">Delivered — ask OM for correction.</p>
                    @else
                    @if ($shipment['status'] === 'delivered')
                    <p class="dm-note">Delivered — OM correction only. Status stays delivered.</p>
                    @endif
                    <details class="dm-edit-box" @if ($oldEditShipment) open @endif>
                        <summary aria-label="Edit shipment: {{ $shipment['product'] }}, {{ $shipment['route'] }}">Edit shipment · {{ $shipment['product'] }}</summary>
                        {{-- V116: delivered ekbar hole status ar bodlano jay na — accidental Save e confirm. --}}
                        <form method="POST" action="{{ route('export.shipments.update', $shipment['id']) }}" class="dm-form dm-export-form"
                            onsubmit="return this.querySelector('[name=status]').value !== 'delivered' || '{{ $shipment['status'] }}' === 'delivered' || confirm('Mark delivered? Delivered status cannot be changed later.')">
                            @csrf
                            <input type="hidden" name="_form" value="edit_shipment_{{ $shipment['id'] }}">
                            <input type="hidden" name="expected_updated_at" value="{{ $oldEditShipment ? old('expected_updated_at', $shipment['updated_at'] ?? '') : ($shipment['updated_at'] ?? '') }}">
                            <label>Product <input name="product" maxlength="180" class="dm-input" placeholder="Product name" value="{{ $oldEditShipment ? old('product', $shipment['product_input'] ?? '') : ($shipment['product_input'] ?? '') }}"></label>
                            {{-- V118: display key masked; input e *_input (contact-like hole faka). --}}
                            <label>Destination <input name="destination" maxlength="100" class="dm-input" value="{{ $oldEditShipment ? old('destination') : ($shipment['destination_input'] ?? $shipment['destination']) }}"></label>
                            <label>Origin <input name="origin" maxlength="120" class="dm-input" value="{{ $oldEditShipment ? old('origin') : ($shipment['origin_input'] ?? $shipment['origin']) }}"></label>
                            <label>Status
                                <select name="status" class="dm-input" aria-label="Shipment status, {{ $shipment['product'] }}">
                                    @if (! in_array($shipment['status'], ['planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held'], true))<option value="{{ $shipment['status'] }}" selected>{{ $shipment['status_label'] }} (current)</option>@endif
                                    @php $dmOrder = ['planned' => 0, 'packing' => 1, 'shipped' => 2, 'in_transit' => 3, 'delivered' => 4]; @endphp
                                    @foreach (['planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held'] as $st)
                                        {{-- V117: server reject korbe emon status option dead chilo.
                                             V118: legacy unknown status = already left;
                                             held/planned/packing option disabled.
                                             V144: faka/null status planned-er motoi
                                             (ber hoy ni) — planned/packing/held cholbe. --}}
                                        @php $dmLegacy = ! in_array($shipment['status'] ?? '', ['', 'planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held'], true); @endphp
                                        @php $dmInvalid = $st !== $shipment['status'] && (in_array($shipment['status'], ['delivered', 'held'], true)
                                            || ($st === 'held' && in_array($shipment['status'], ['shipped', 'in_transit'], true))
                                            || ($dmLegacy && in_array($st, ['planned', 'packing', 'held'], true))
                                            || (isset($dmOrder[$shipment['status']], $dmOrder[$st]) && $dmOrder[$st] < $dmOrder[$shipment['status']])); @endphp
                                        <option value="{{ $st }}" @disabled($dmInvalid) @selected(($oldEditShipment ? old('status', $shipment['status']) : $shipment['status']) === $st)>{{ ucwords(str_replace('_', ' ', $st)) }}</option>
                                    @endforeach
                                </select></label>
                            {{-- V182: edit bound legacy date shoho widen, unchanged save atke na. --}}
                            <label>Departure <input name="departure_date" type="date" class="dm-input" min="{{ ($shipment['departure_input'] ?? '') ? min(now('Asia/Dhaka')->subYears(2)->toDateString(), $shipment['departure_input']) : now('Asia/Dhaka')->subYears(2)->toDateString() }}" max="{{ max(now('Asia/Dhaka')->addYears(2)->toDateString(), $shipment['departure_input'] ?? '') }}" value="{{ $oldEditShipment ? old('departure_date') : $shipment['departure_input'] }}"></label>
                            <label>Arrival <input name="arrival_date" type="date" class="dm-input" min="{{ ($shipment['arrival_input'] ?? '') ? min(now('Asia/Dhaka')->subYears(2)->toDateString(), $shipment['arrival_input']) : now('Asia/Dhaka')->subYears(2)->toDateString() }}" max="{{ max(now('Asia/Dhaka')->addYears(2)->toDateString(), $shipment['arrival_input'] ?? '') }}" value="{{ $oldEditShipment ? old('arrival_date') : $shipment['arrival_input'] }}"></label>
                            <label>ETA <input name="eta" type="date" class="dm-input" min="{{ ($shipment['eta_input'] ?? '') ? min(now('Asia/Dhaka')->subYears(2)->toDateString(), $shipment['eta_input']) : now('Asia/Dhaka')->subYears(2)->toDateString() }}" max="{{ max(now('Asia/Dhaka')->addYears(2)->toDateString(), $shipment['eta_input'] ?? '') }}" value="{{ $oldEditShipment ? old('eta') : $shipment['eta_input'] }}"></label>
                            <label>Note <input name="note" maxlength="500" class="dm-input" value="{{ $oldEditShipment ? old('note') : ($shipment['note_input'] ?? $shipment['note']) }}"></label>
                            <button type="submit" class="dm-btn dm-btn-primary dm-btn-premium">Save shipment</button>
                        </form>
                    </details>
                    @endif
                    {{-- V144: faka/null status eo hold button (server V140). --}}
                    @if (in_array($shipment['status'] ?? '', ['', 'planned', 'packing', 'held'], true))
                    {{-- V121: updated_at stamp o pathao — ABA stale click atkabe. --}}
                    <button type="button" wire:click="toggleHold({{ $shipment['id'] }}, '{{ $shipment['status'] }}', '{{ $shipment['updated_at'] ?? '' }}')"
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
            @php $oldQualityCheck = old('_form') === 'quality_check'; @endphp
            <form method="POST" action="{{ route('export.quality-checks.store') }}" class="dm-form dm-export-form">
                @csrf
                <input type="hidden" name="_form" value="quality_check">
                <label>Product <input name="product" maxlength="180" class="dm-input" placeholder="e.g. Green chilli (or pick shipment)" value="{{ $oldQualityCheck ? old('product') : '' }}"></label>
                <label>Shipment (optional)
                    <select name="shipment_id" class="dm-input" aria-label="Link shipment">
                        <option value="">No shipment link</option>
                        {{-- V157: QC select display cap er baireo jay. --}}
                        @foreach (($qcShipmentOptions ?? $shipments) as $shipment)
                            <option value="{{ $shipment['id'] }}" @selected((string) ($oldQualityCheck ? old('shipment_id') : '') === (string) $shipment['id'])>#{{ $shipment['id'] }} · {{ $shipment['product'] }} · {{ $shipment['route'] }} · {{ $shipment['status_label'] }} · {{ $shipment['eta_label'] ?? 'ETA' }} {{ $shipment['eta'] }}</option>
                        @endforeach
                    </select></label>
                @if (($qcShipmentTotal ?? 0) > count($qcShipmentOptions ?? []))<p class="dm-note">Showing {{ count($qcShipmentOptions ?? []) }} of {{ $qcShipmentTotal }} shipments — earliest ETA first. @if (! ($showAllQcShipments ?? false))<a href="{{ request()->fullUrlWithQuery(['qc_shipments' => 'all']) }}" aria-label="Show more shipments in quality check list">Show more</a>@endif</p>@endif
                <label>Grade <input name="grade" maxlength="60" class="dm-input" placeholder="e.g. A grade" value="{{ $oldQualityCheck ? old('grade') : '' }}"></label>
                <label>Score (1-5)
                    <select name="score" class="dm-input" aria-label="Quality score">
                        <option value="">No score</option>
                        @foreach ([5, 4, 3, 2, 1] as $score)<option value="{{ $score }}" @selected((string) ($oldQualityCheck ? old('score') : '') === (string) $score)>{{ $score }}/5</option> @endforeach
                    </select></label>
                <label>Moisture / defect note <input name="note" maxlength="1000" class="dm-input" placeholder="Short note" value="{{ $oldQualityCheck ? old('note') : '' }}"></label>
                <label>Decision
                    <select name="decision" required class="dm-input" aria-label="Quality decision">
                        <option value="pass" @selected(($oldQualityCheck ? old('decision', 'pass') : 'pass') === 'pass')>Pass</option>
                        <option value="hold" @selected($oldQualityCheck && old('decision') === 'hold')>Hold</option>
                    </select></label>
                <button type="submit" class="dm-btn dm-btn-primary dm-btn-premium">Save quality check</button>
            </form>
            @if (($qualityChecksTotal ?? 0) > count($qualityChecks))
                <p class="dm-note">Latest {{ count($qualityChecks) }} of {{ $qualityChecksTotal }} quality checks. @if (! ($showAllQc ?? false))<a href="{{ request()->fullUrlWithQuery(['qc' => 'all']) }}" aria-label="Show more quality checks">Show more</a>@endif</p>
            @endif
            @forelse ($qualityChecks as $check)
                <p class="dm-note"><strong>{{ $check['product'] }}</strong> — {{ $check['decision'] }}
                    @if ($check['grade']) · {{ $check['grade'] }} @endif
                    @if ($check['score']) · {{ $check['score'] }}/5 @endif
                    · {{ $check['by'] }} · {{ $check['when'] }}
                    @if ($check['shipment_label'] ?? null)<br>Shipment: {{ $check['shipment_label'] }} @endif
                    @if ($check['note'])<br>{{ $check['note'] }} @endif</p>
            @empty
                <p class="dm-note">No quality check yet. First check save korlei ekhane dekhabe.</p>
            @endforelse
        </section>

        <section class="dm-card dm-qcard" aria-label="Recent QA decisions" style="border-left: 4px solid #0284c7">
            <h2>Recent QA decisions</h2>
            @if (($qaTotal ?? 0) > count($qa))<p class="dm-note">Latest {{ count($qa) }} of {{ $qaTotal }} QA decisions. @if (! ($showAllQa ?? false))<a href="{{ request()->fullUrlWithQuery(['qa' => 'all']) }}" aria-label="Show more QA decisions">Show more</a>@endif</p>@endif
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
