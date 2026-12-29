<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if (session('bd_status'))<p class="dm-note" role="status">{{ session('bd_status') }}</p>@endif
        @if (session('bd_error'))<p class="dm-note dm-note-error" role="alert">{{ session('bd_error') }}</p>@endif
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif

        <nav class="dm-chip-row" aria-label="Time range">
            @foreach ([7, 30, 90] as $d)
                <a class="dm-chip {{ $d === $days && $from === '' ? 'dm-chip-on' : '' }}" @if ($d === $days && $from === '') aria-current="true" @endif href="{{ request()->fullUrlWithQuery(['days' => $d, 'from' => null, 'to' => null]) }}">{{ $d }} days</a>
            @endforeach
        </nav>

        <form method="GET" action="{{ url()->current() }}" class="dm-form" aria-label="Market filters">
            <span class="dm-form-inline">
                <input type="date" name="from" value="{{ $from }}" class="dm-input" aria-label="From date">
                <input type="date" name="to" value="{{ $to }}" class="dm-input" aria-label="To date">
                <select name="source" class="dm-input" aria-label="Enquiry source">
                    <option value="all" @selected($source === 'all')>All source</option>
                    <option value="quote" @selected($source === 'quote')>Quote only</option>
                    <option value="contact" @selected($source === 'contact')>Message only</option>
                </select>
                <select name="buyer_type" class="dm-input" aria-label="Buyer type">
                    <option value="">All buyer type</option>
                    @foreach ($buyerTypes as $type)
                        <option value="{{ $type }}" @selected($buyerType === $type)>{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                    @endforeach
                </select>
                @if ($country)<input type="hidden" name="country" value="{{ $country }}">@endif
                <input type="hidden" name="days" value="{{ $days }}">
                <button type="submit" class="dm-btn">Filter</button>
                <a class="dm-btn dm-btn-ghost" href="{{ url()->current() }}">Clear</a>
            </span>
        </form>

        <p class="dm-note">Real enquiries only. Company and contact details hidden here. Sales replies to buyers.</p>
        <div class="dm-pulse">
            @foreach ($cards as $card)
                <span><strong>{{ $card['value'] }}</strong> {{ $card['label'] }}</span>
            @endforeach
        </div>

        <section class="dm-card" aria-label="Follow-up due">
            <h2>Follow-up due</h2>
            @forelse ($followUps as $row)
                <div class="dm-row {{ $row['overdue'] ? 'dm-row-late' : '' }}">
                    <span>{{ $row['product'] ?? 'Product?' }} · {{ $row['country'] ?? '' }}</span>
                    <small>{{ $row['date'] }}{{ $row['overdue'] ? ' · overdue' : '' }} · {{ ucfirst($row['status']) }} @if ($row['assignee']) · {{ $row['assignee'] }} @endif</small>
                </div>
                {{-- V102: ekhan thekei assign/date bodlano ba clear.
                     Clear form e assigned_to nai, tai owner lock e
                     atkabe na; save form e same owner pre-selected. --}}
                <form method="POST" action="{{ route('bd.quotes.assign', $row['id']) }}" class="dm-form">
                    @csrf
                    <input type="hidden" name="expected_updated_at" value="{{ $row['updated_at'] ?? '' }}">
                    <span class="dm-form-inline">
                        <select name="assigned_to" class="dm-input" aria-label="Assign follow-up: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}">
                            <option value="">Not assigned</option>
                            @foreach ($salesUsers as $person)
                                <option value="{{ $person['id'] }}" @selected((string) $row['assigned_to'] === (string) $person['id'])>{{ $person['name'] }}</option>
                            @endforeach
                        </select>
                        <input type="date" name="follow_up_at" value="{{ $row['follow_up_at'] }}" min="{{ now('Asia/Dhaka')->toDateString() }}" class="dm-input" aria-label="Follow-up date: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}">
                        <button type="submit" class="dm-btn" aria-label="Save follow-up: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}">Save</button>
                    </span>
                </form>
                <form method="POST" action="{{ route('bd.quotes.assign', $row['id']) }}" class="dm-form">
                    @csrf
                    <input type="hidden" name="expected_updated_at" value="{{ $row['updated_at'] ?? '' }}">
                    <input type="hidden" name="follow_up_at" value="">
                    <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Clear follow-up: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}">Clear follow-up</button>
                </form>
            @empty
                <p class="dm-note">No follow-up due in next 7 days.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Quotes by country">
            <h2>Top countries</h2>
            @php $maxCountry = max(1, collect($byCountry)->max('value') ?? 1); @endphp
            @forelse ($byCountry as $row)
                <div class="dm-bar-row"><span><a href="{{ request()->fullUrlWithQuery(['country' => $row['label']]) }}" @if ($country === $row['label']) aria-current="true" @endif>{{ $row['label'] }}</a> · <a href="https://www.google.com/maps/search/?api=1&query={{ urlencode($row['label']) }}" target="_blank" rel="noopener noreferrer" aria-label="Map of {{ $row['label'] }} (opens in new tab)">Map</a></span><span class="dm-bar"><i style="width: {{ (int) round($row['value'] * 100 / $maxCountry) }}%"></i></span><strong>{{ $row['value'] }}</strong></div>
            @empty
                <p class="dm-note">No quote in this time.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Quotes by product">
            <h2>Top products</h2>
            @php $maxProduct = max(1, collect($byProduct)->max('value') ?? 1); @endphp
            @forelse ($byProduct as $row)
                <div class="dm-bar-row"><span>{{ $row['label'] }}</span><span class="dm-bar"><i style="width: {{ (int) round($row['value'] * 100 / $maxProduct) }}%"></i></span><strong>{{ $row['value'] }}</strong></div>
            @empty
                <p class="dm-note">No product enquiry yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Demand trend">
            <h2>Demand trend · quotes per week</h2>
            @php $maxTrend = max(1, collect($trend)->max('value') ?? 1); @endphp
            @forelse ($trend as $row)
                <div class="dm-bar-row"><span>{{ $row['label'] }}</span><span class="dm-bar"><i style="width: {{ (int) round($row['value'] * 100 / $maxTrend) }}%"></i></span><strong>{{ $row['value'] }}</strong></div>
            @empty
                <p class="dm-note">No quote data yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Latest enquiries">
            <h2>Latest enquiries @if ($country) · {{ $country }} @endif</h2>
            <p class="dm-note">Assign to Sales, set follow-up and buyer type.
                @if ($country)<a href="{{ request()->fullUrlWithQuery(['country' => null]) }}">Show all countries</a>@endif</p>
            <button type="button" class="dm-btn" id="dm-market-csv">Download CSV (latest 15)</button>
            @forelse ($latest as $row)
                <div class="dm-row">
                    <span>{{ $row['product'] ?? 'Product?' }} · {{ $row['source'] }}</span>
                    <small>{{ $row['country'] ?? '' }} · {{ ucfirst($row['status']) }} · {{ $row['when'] }} @if ($row['buyer_type']) · {{ ucwords(str_replace('_', ' ', $row['buyer_type'])) }} @endif</small>
                </div>
                @if ($row['id'])
                    @php $isOldRow = (string) old('quote_id', '') === (string) $row['id']; @endphp
                    <form method="POST" action="{{ route('bd.quotes.assign', $row['id']) }}" class="dm-form">
                        @csrf
                        <input type="hidden" name="quote_id" value="{{ $row['id'] }}">
                        <input type="hidden" name="expected_updated_at" value="{{ $row['updated_at'] ?? '' }}">
                        <span class="dm-form-inline">
                            <select name="assigned_to" class="dm-input" aria-label="Assign to Sales: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}, {{ $row['when'] }}">
                                <option value="">Not assigned</option>
                                @foreach ($salesUsers as $person)
                                    <option value="{{ $person['id'] }}" @selected((string) ($isOldRow ? old('assigned_to') : $row['assigned_to']) === (string) $person['id'])>{{ $person['name'] }}</option>
                                @endforeach
                            </select>
                            <input type="date" name="follow_up_at" value="{{ $isOldRow ? old('follow_up_at') : $row['follow_up_at'] }}" min="{{ now('Asia/Dhaka')->toDateString() }}" class="dm-input" aria-label="Follow-up date: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}, {{ $row['when'] }}">
                            <select name="buyer_type" class="dm-input" aria-label="Buyer type: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}, {{ $row['when'] }}">
                                <option value="">Buyer type?</option>
                                @foreach ($partnerTypes as $type)
                                    <option value="{{ $type }}" @selected(($isOldRow ? old('buyer_type') : $row['buyer_type']) === $type)>{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="dm-btn" aria-label="Save enquiry: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}, {{ $row['when'] }}">Save</button>
                        </span>
                    </form>
                @endif
            @empty
                <p class="dm-note">No enquiry{{ $country ? ' for '.$country : '' }} yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="New market suggestion">
            <h2>New market suggestion</h2>
            <p class="dm-note">Enquiry ache, closed hoy nai ekhono.</p>
            @forelse ($newMarkets as $row)
                <div class="dm-row"><span>{{ $row['label'] }}</span><small>{{ $row['value'] }} enquiry, 0 closed</small></div>
            @empty
                <p class="dm-note">No open new market now.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Product gap">
            <h2>Product gap</h2>
            <p class="dm-note">Active product, ei time e enquiry nai.</p>
            @forelse ($productGap as $name)
                <div class="dm-row"><span>{{ $name }}</span></div>
            @empty
                <p class="dm-note">Every active product got an enquiry, or no product yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Partners">
            <h2>Partners / leads</h2>
            <form method="POST" action="{{ route('bd.partners.store') }}" class="dm-form">
                @csrf
                <span class="dm-form-inline">
                    <input name="name" value="{{ old('name') }}" class="dm-input" placeholder="Partner name" maxlength="180" required aria-label="Partner name">
                    <input name="country" value="{{ old('country') }}" class="dm-input" placeholder="Country" maxlength="100" aria-label="Partner country">
                    <select name="type" class="dm-input" aria-label="Partner type">
                        <option value="">Type?</option>
                        @foreach ($partnerTypes as $type)
                            <option value="{{ $type }}" @selected(old('type') === $type)>{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                        @endforeach
                    </select>
                    <select name="status" class="dm-input" aria-label="Partner status">
                        @foreach ($partnerStatuses as $status)
                            <option value="{{ $status }}" @selected(old('status', 'lead') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </span>
                <input name="contact_note" value="{{ old('contact_note') }}" class="dm-input" placeholder="Short note. No phone or email." maxlength="500" aria-label="Partner note">
                <button type="submit" class="dm-btn dm-btn-primary">Add partner</button>
            </form>
            @forelse ($partners as $partner)
                <div class="dm-row">
                    <span>{{ $partner['name'] }} @if ($partner['country']) · {{ $partner['country'] }} @endif</span>
                    <small>{{ $partner['type'] ? ucwords(str_replace('_', ' ', $partner['type'])) : 'Type?' }} · {{ ucfirst($partner['status']) }} @if ($partner['note']) · {{ $partner['note'] }} @endif</small>
                </div>
                <span class="dm-form-inline">
                    @if ($partner['mine'])
                    <form method="POST" action="{{ route('bd.partners.status', $partner['id']) }}" class="dm-form">
                        @csrf
                        <select name="status" class="dm-input" aria-label="Change status of partner {{ $partner['name'] }}">
                            @foreach ($partnerStatuses as $status)
                                <option value="{{ $status }}" @selected($partner['status'] === $status)>{{ ucfirst($status) }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="dm-btn" aria-label="Update partner {{ $partner['name'] }}">Update</button>
                    </form>
                    @endif
                    @if ($partner['mine'])
                        <form method="POST" action="{{ route('bd.partners.delete', $partner['id']) }}" onsubmit="return confirm('Delete this partner?')">
                            @csrf
                            <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Delete partner {{ $partner['name'] }}">Delete</button>
                        </form>
                    @endif
                </span>
            @empty
                <p class="dm-note">No partner yet. Add first lead.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Add market note">
            <h2>Add note</h2>
            <p class="dm-note">Market, competitor, fair, price, packaging, embassy, import rule, visit, sample, meeting. Draft auto-saves on this device.</p>
            <form method="POST" action="{{ route('bd.notes.store') }}" class="dm-form" id="dm-bd-note-form">
                @csrf
                <span class="dm-form-inline">
                    <select name="type" class="dm-input" aria-label="Note type">
                        @foreach ($noteTypes as $value => $label)
                            <option value="{{ $value }}" @selected(old('type', 'market') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <input name="country" value="{{ old('country') }}" class="dm-input" placeholder="Country" maxlength="100" aria-label="Note country">
                    <input type="date" name="event_date" value="{{ old('event_date') }}" class="dm-input" aria-label="Event date">
                    <select name="status" class="dm-input" aria-label="Note status">
                        @foreach ($noteStatuses as $status)
                            <option value="{{ $status }}" @selected(old('status', 'open') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </span>
                <input name="title" id="dm-bd-note-title" value="{{ old('title') }}" class="dm-input" placeholder="Title" maxlength="180" required aria-label="Note title">
                <textarea name="body" id="dm-bd-note-body" class="dm-textarea" placeholder="Short note. No phone or email." maxlength="3000" aria-label="Note details">{{ old('body') }}</textarea>
                <button type="submit" class="dm-btn dm-btn-primary">Save note</button>
            </form>
        </section>

        @foreach ($noteTypes as $type => $label)
            <section class="dm-card" aria-label="{{ $label }}">
                <h2>{{ $label }}</h2>
                @if ($type === 'embassy')<p class="dm-note">Name and country only. No phone or email here.</p>@endif
                @if ($type === 'import_rule')<p class="dm-note">Rule change dekhle ekhane alert note rakho.</p>@endif
                @if ($type === 'sample')<p class="dm-note">Status: planned, sent, received.</p>@endif
                @forelse ($notesByType[$type] ?? [] as $note)
                    <div class="dm-row">
                        <span>{{ $note['title'] }} @if ($note['country']) · {{ $note['country'] }} @endif</span>
                        <small>{{ ucfirst($note['status']) }} @if ($note['date']) · {{ $note['date'] }} @endif @if ($note['body']) · {{ $note['body'] }} @endif</small>
                    </div>
                    @if ($note['mine'])
                        <span class="dm-form-inline">
                            <form method="POST" action="{{ route('bd.notes.status', $note['id']) }}" class="dm-form">
                                @csrf
                                <select name="status" class="dm-input" aria-label="Change status of note: {{ $note['title'] }}">
                                    @foreach ($noteStatuses as $status)
                                        <option value="{{ $status }}" @selected($note['status'] === $status)>{{ ucfirst($status) }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="dm-btn" aria-label="Update note: {{ $note['title'] }}">Update</button>
                            </form>
                            <form method="POST" action="{{ route('bd.notes.delete', $note['id']) }}" onsubmit="return confirm('Delete this note?')">
                                @csrf
                                <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Delete note: {{ $note['title'] }}">Delete</button>
                            </form>
                        </span>
                    @endif
                @empty
                    <p class="dm-note">Nothing yet.</p>
                @endforelse
            </section>
        @endforeach

        <section class="dm-card" aria-label="Country targets">
            <h2>Country target · goal progress</h2>
            <form method="POST" action="{{ route('bd.targets.store') }}" class="dm-form">
                @csrf
                <span class="dm-form-inline">
                    <input name="country" value="{{ old('country') }}" class="dm-input" placeholder="Country" maxlength="100" required aria-label="Target country">
                    <input type="month" name="month" value="{{ old('month', $thisMonth) }}" class="dm-input" required aria-label="Target month">
                    <input type="number" inputmode="numeric" name="target_enquiries" value="{{ old('target_enquiries') }}" min="0" max="100000" class="dm-input" placeholder="Target enquiries" required aria-label="Target enquiries">
                    <button type="submit" class="dm-btn dm-btn-primary">Save target</button>
                </span>
            </form>
            @forelse ($targets as $target)
                <div class="dm-bar-row"><span>{{ $target['country'] }} · {{ $target['month'] }}</span><span class="dm-bar"><i style="width: {{ $target['percent'] }}%"></i></span><strong>{{ $target['actual'] }}/{{ $target['target'] }} · {{ $target['percent'] }}%</strong></div>
                @if ($target['mine'])
                    <form method="POST" action="{{ route('bd.targets.delete', $target['id']) }}" onsubmit="return confirm('Delete this target?')">
                        @csrf
                        <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Delete target: {{ $target['country'] }} {{ $target['month'] }}">Delete</button>
                    </form>
                @endif
            @empty
                <p class="dm-note">No target set yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Weekly BD report">
            <h2>Weekly BD report</h2>
            @foreach ($weekly as $row)
                <div class="dm-row"><span>{{ $row['label'] }}</span><small>{{ $row['now'] }} this week · {{ $row['before'] }} last week</small></div>
            @endforeach
        </section>

        <section class="dm-card" aria-label="Monthly market summary" id="dm-monthly-summary">
            <h2>Monthly summary · {{ $monthly['month'] }}</h2>
            <div class="dm-row"><span>Quotes</span><small>{{ $monthly['quotes'] }}</small></div>
            <div class="dm-row"><span>Messages</span><small>{{ $monthly['messages'] }}</small></div>
            <div class="dm-row"><span>New partners</span><small>{{ $monthly['partners'] }}</small></div>
            <div class="dm-row"><span>Notes added</span><small>{{ $monthly['notes'] }}</small></div>
            <div class="dm-row"><span>Top country</span><small>{{ $monthly['top_country'] ?? 'None yet' }}</small></div>
            <div class="dm-row"><span>Top product</span><small>{{ $monthly['top_product'] ?? 'None yet' }}</small></div>
            <button type="button" class="dm-btn" id="dm-print-monthly">Print summary</button>
        </section>

        <section class="dm-card" aria-label="Website and social enquiries">
            <h2>Website visits</h2>
            <div class="dm-pulse">
                <span><strong>{{ $visits['d7'] ?? 0 }}</strong> visits 7d</span>
                <span><strong>{{ $visits['d30'] ?? 0 }}</strong> visits 30d</span>
                <span><strong>{{ $socialCount }}</strong> website messages 30d</span>
            </div>
            @foreach ($topPaths as $row)
                <div class="dm-row"><span>{{ $row['label'] }}</span><small>{{ $row['value'] }} views 30d</small></div>
            @endforeach
            <p class="dm-note">Counting starts after this update goes live. Social enquiry not connected yet, tai website message count dekhano hocche.</p>
        </section>

        <section class="dm-card" aria-label="Season calendar">
            <h2>Season calendar</h2>
            @forelse ($season as $row)
                <div class="dm-row"><span>{{ $row['name'] }}</span><small>{{ $row['months'] !== '' ? $row['months'] : 'Season not set' }}</small></div>
            @empty
                <p class="dm-note">No active product yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Certification status">
            <h2>Certification status</h2>
            <p class="dm-note">Name list only. Buyer ke bolar age OM diye verify koro.</p>
            @foreach ($certifications as $name)
                <div class="dm-row"><span>{{ $name }}</span><small>Verify with OM</small></div>
            @endforeach
        </section>

        <section class="dm-card" aria-label="Shipment routes">
            <h2>Shipment routes</h2>
            @if (! $shipmentsReady)
                <p class="dm-note">Shipment list not ready yet.</p>
            @else
                @forelse ($shipments as $row)
                    <div class="dm-row">
                        <span>{{ $row['product'] ?? 'Product?' }} · {{ $row['origin'] ?? '?' }} to {{ $row['destination'] ?? '?' }}</span>
                        <small>{{ $row['status'] ? ucfirst($row['status']) : '' }} @if ($row['departure']) · out {{ $row['departure'] }} @endif @if ($row['arrival']) · in {{ $row['arrival'] }} @endif</small>
                    </div>
                @empty
                    <p class="dm-note">No shipment yet.</p>
                @endforelse
            @endif
        </section>

        <section class="dm-card" aria-label="Calendar and scorecard">
            <h2>Calendar</h2>
            @forelse ($calendar as $row)
                <div class="dm-row"><span>{{ $row['label'] }} @if ($row['country']) · {{ $row['country'] }} @endif</span><small>{{ $row['date'] }}</small></div>
            @empty
                <p class="dm-note">No upcoming dated note. Fair or visit date diye note add koro.</p>
            @endforelse
            <h2>My scorecard · this month</h2>
            <div class="dm-pulse">
                @foreach ($scorecard as $row)
                    <span><strong>{{ $row['value'] }}</strong> {{ $row['label'] }}</span>
                @endforeach
            </div>
            <p class="dm-note">
                <a href="{{ url('/business-development') }}">My tasks and proof</a> ·
                <a href="{{ url('/business-development/inbox') }}">Inbox</a> ·
                <a href="{{ url('/business-development/attendance') }}">Attendance</a> ·
                <a href="{{ url('/business-development/daily-updates') }}">Daily update</a>
            </p>
            <p class="dm-note">Photo proof: task e proof link dao, photo upload ekhane nai. Voice note: inbox e text pathao, voice ekhono banano hoy nai. Offline draft: note title/details ei device e auto-save hoy.</p>
        </section>

        <section class="dm-card" aria-label="Create task">
            <h2>Create task</h2>
            <form method="POST" action="{{ route('bd.tasks.store') }}" class="dm-form">
                @csrf
                <input name="title" value="{{ old('title') }}" class="dm-input" placeholder="Task title" maxlength="255" required aria-label="Task title">
                <span class="dm-form-inline">
                    <select name="assigned_to" class="dm-input" aria-label="Task person">
                        <option value="">Me</option>
                        @foreach ($people as $person)
                            <option value="{{ $person['id'] }}" @selected((string) old('assigned_to') === (string) $person['id'])>{{ $person['name'] }}</option>
                        @endforeach
                    </select>
                    <input type="date" name="due_at" value="{{ old('due_at') }}" min="{{ now('Asia/Dhaka')->toDateString() }}" class="dm-input" aria-label="Task due date">
                    <button type="submit" class="dm-btn dm-btn-primary">Create task</button>
                </span>
            </form>
        </section>

        <section class="dm-card" aria-label="My payslip">
            <h2>My payslip</h2>
            @forelse ($payslips as $row)
                <div class="dm-row"><span>{{ $row['month'] ?? '' }} · {{ ucfirst($row['status']) }}</span><small>Net {{ $row['net'] }} BDT</small></div>
            @empty
                <p class="dm-note">No approved payslip yet.</p>
            @endforelse
        </section>
    </div>
<script>
(function(){var btn=document.getElementById('dm-market-csv');if(!btn)return;
var rows=@json($csvRows);
btn.addEventListener('click',function(){
var esc=function(v){var s=String(v==null?'':v);if(/^[\x00-\x20]*[=+\-@]/.test(s))s="'"+s;return '"'+s.replace(/"/g,'""')+'"';};
var csv='Source,Country,Product,Status\n'+rows.map(function(r){return r.map(esc).join(',');}).join('\n');
var a=document.createElement('a');
a.href=URL.createObjectURL(new Blob(['\uFEFF'+csv],{type:'text/csv;charset=utf-8'}));
a.download='desh-maya-market-latest15-{{ $from !== '' ? $from.'-to-'.$to : $days.'d' }}.csv';a.click();URL.revokeObjectURL(a.href);});})();
(function(){var btn=document.getElementById('dm-print-monthly');if(!btn)return;
btn.addEventListener('click',function(){
var section=document.getElementById('dm-monthly-summary');if(!section)return;
var win=window.open('','_blank');if(!win){window.print();return;}
win.document.write('<html><head><title>Monthly summary</title></head><body>'+section.innerHTML+'</body></html>');
win.document.close();win.focus();win.print();});})();
(function(){var title=document.getElementById('dm-bd-note-title');
var body=document.getElementById('dm-bd-note-body');
var form=document.getElementById('dm-bd-note-form');
if(!title||!body||!form)return;
try{
// V100: draft key user-scoped — shared office browser e onno
// BD login kore ager jon er unsaved note dekhe felto.
var uid='{{ auth()->id() }}';
var tk='dm-bd-note-title-'+uid,bk='dm-bd-note-body-'+uid;
localStorage.removeItem('dm-bd-note-title');
localStorage.removeItem('dm-bd-note-body');
if(!title.value){title.value=localStorage.getItem(tk)||'';}
if(!body.value){body.value=localStorage.getItem(bk)||'';}
title.addEventListener('input',function(){localStorage.setItem(tk,title.value);});
body.addEventListener('input',function(){localStorage.setItem(bk,body.value);});
form.addEventListener('submit',function(){
localStorage.removeItem(tk);
localStorage.removeItem(bk);});
}catch(e){}})();
</script>
</x-filament-panels::page>
