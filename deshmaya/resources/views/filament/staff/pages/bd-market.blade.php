<x-filament-panels::page>
    {{-- V153: old input middleware filter kore; blade re-flash old value dhore rakhto. --}}
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if (session('bd_status'))<p class="dm-note" role="status">{{ session('bd_status') }}</p>@endif
        @if (session('bd_error'))<p class="dm-note dm-note-error" role="alert">{{ session('bd_error') }}</p>@endif
        @if (($rangeNotice ?? '') !== '')<p class="dm-note dm-note-error" role="alert">{{ $rangeNotice }}</p>@endif
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif

        <nav class="dm-chip-row" aria-label="Time range">
            @foreach ([7, 30, 90] as $d)
                <a class="dm-chip {{ $d === $days && ! ($rangeApplied ?? false) ? 'dm-chip-on' : '' }}" @if ($d === $days && ! ($rangeApplied ?? false)) aria-current="true" @endif href="{{ request()->fullUrlWithQuery(['days' => $d, 'from' => null, 'to' => null]) }}">{{ $d }} days</a>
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
                {{-- Contact-like country label is masked; the hidden
                     input must not carry the raw value back out. --}}
                @if ($country && ($countryLabel ?? $country) !== 'Hidden')<input type="hidden" name="country" value="{{ $country }}">@endif
                <input type="hidden" name="days" value="{{ $days }}">
                {{-- V180: filter submit e Show more collapse hoto. --}}
                @if ($showAllPartners ?? false)<input type="hidden" name="partners" value="all">@endif
                @if ($showAllNotes ?? false)<input type="hidden" name="notes" value="all">@endif
                @if ($showAllTargets ?? false)<input type="hidden" name="targets" value="all">@endif
                @if ($showAllFollowUps ?? false)<input type="hidden" name="followups" value="all">@endif
                @if ($showAllShipments ?? false)<input type="hidden" name="shipments" value="all">@endif
                <button type="submit" class="dm-btn">Filter</button>
                <a class="dm-btn dm-btn-ghost" href="{{ url()->current() }}">Clear</a>
            </span>
        </form>

        @if ($country)<p class="dm-note">Country filter: {{ $countryLabel ?? $country }} · <a href="{{ request()->fullUrlWithQuery(['country' => null]) }}">Show all countries</a></p>@endif
        <p class="dm-note">Real enquiries only. Company and contact details hidden here. Sales replies to buyers.</p>
        <div class="dm-pulse">
            @foreach ($cards as $card)
                <span><strong>{{ $card['value'] }}</strong> {{ $card['label'] }}</span>
            @endforeach
        </div>

        <section class="dm-card" aria-label="Follow-up due">
            <h2>Follow-up due</h2>
            <p class="dm-note">Overdue + next 7 days. Date range above does not change this list.@if (($source ?? 'all') !== 'all' || ($buyerType ?? '') !== '' || ($country ?? '') !== '') Source/type/country filter above does change it — clear the filter to see all follow-ups.@endif</p>
            @if (($followUpsTotal ?? 0) > count($followUps))
                <p class="dm-note">Showing {{ count($followUps) }} of {{ $followUpsTotal }} follow-ups. @if (! ($showAllFollowUps ?? false))<a href="{{ request()->fullUrlWithQuery(['followups' => 'all']) }}" aria-label="Show more follow-ups">Show more</a>@endif</p>
            @endif
            @forelse ($followUps as $row)
                {{-- V177: owner chole gele ekhan thekei reassign, OM ke bola na. --}}
                <div class="dm-row {{ $row['overdue'] ? 'dm-row-late' : '' }}">
                    <span>{{ $row['product'] ?? 'Product?' }} · {{ $row['country'] ?? '' }}</span>
                    <small>{{ $row['date'] }}{{ $row['overdue'] ? ' · overdue' : '' }} · {{ ucfirst($row['status']) }} @if ($row['assignee']) · {{ $row['assignee'] }}{{ ($row['assignee_inactive'] ?? false) ? ' · owner changed — reassign here' : '' }} @endif</small>
                </div>
                {{-- V102: ekhan thekei assign/date bodlano ba clear.
                     Clear form e assigned_to nai, tai owner lock e
                     atkabe na; save form e same owner pre-selected. --}}
                {{-- V110: follow-up ar latest form ek _form use korto —
                     follow-up error e latest er buyer_type faka hoye
                     save e muche jeto. Alada discriminator. --}}
                @php $isOldRow = old('_form') === 'assign-followup-'.$row['id']; $followUpValue = $isOldRow ? old('follow_up_at') : $row['follow_up_at']; @endphp
                <form method="POST" action="{{ route('bd.quotes.assign', $row['id']) }}" class="dm-form">
                    @csrf
                    <input type="hidden" name="_form" value="assign-followup-{{ $row['id'] }}">
                    <input type="hidden" name="quote_id" value="{{ $row['id'] }}">
                    {{-- V117: error re-render e fresh stamp stale guard bypass korto. --}}
                    <input type="hidden" name="expected_updated_at" value="{{ $isOldRow ? old('expected_updated_at', $row['updated_at'] ?? '') : ($row['updated_at'] ?? '') }}">
                    <span class="dm-form-inline">
                        <select name="assigned_to" class="dm-input" aria-label="Assign follow-up: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}">
                            <option value="">Not assigned</option>
                            {{-- Current assignee inactive/role-bodle gele list e nai; selected option na thakle save e owner muche jeto. --}}
                            @if (! empty($row['assigned_to']) && ! collect($salesUsers)->contains('id', $row['assigned_to']))
                                <option value="{{ $row['assigned_to'] }}" @selected((string) ($isOldRow ? old('assigned_to') : $row['assigned_to']) === (string) $row['assigned_to'])>{{ $row['assignee'] ?? 'Current assignee' }} (current)</option>
                            @endif
                            @foreach ($salesUsers as $person)
                                <option value="{{ $person['id'] }}" @selected((string) ($isOldRow ? old('assigned_to') : $row['assigned_to']) === (string) $person['id'])>{{ $person['name'] }}</option>
                            @endforeach
                        </select>
                        {{-- Overdue date unchanged rekhe submit: min ajker date hole browser atke dito. --}}
                        <input type="date" name="follow_up_at" value="{{ $followUpValue }}" min="{{ $followUpValue ? min(now('Asia/Dhaka')->toDateString(), $followUpValue) : now('Asia/Dhaka')->toDateString() }}" max="{{ max(now('Asia/Dhaka')->addYears(2)->toDateString(), $followUpValue ?? '') }}" class="dm-input" aria-label="Follow-up date: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}">
                        <button type="submit" class="dm-btn" aria-label="Save follow-up: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}">Save</button>
                    </span>
                </form>
                {{-- V118: clear form er nijer old-form check —
                     follow-up form er $isOldRow diye clear er
                     stamp restore hoto na. --}}
                @php $isOldClear = old('_form') === 'assign-clear-'.$row['id']; @endphp
                <form method="POST" action="{{ route('bd.quotes.assign', $row['id']) }}" class="dm-form">
                    @csrf
                    <input type="hidden" name="_form" value="assign-clear-{{ $row['id'] }}">
                    <input type="hidden" name="quote_id" value="{{ $row['id'] }}">
                    <input type="hidden" name="expected_updated_at" value="{{ $isOldClear ? old('expected_updated_at', $row['updated_at'] ?? '') : ($row['updated_at'] ?? '') }}">
                    <input type="hidden" name="follow_up_at" value="">
                    <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Clear follow-up: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}">Clear follow-up</button>
                </form>
            @empty
                <p class="dm-note">@if (($source ?? 'all') !== 'all' || ($buyerType ?? '') !== '' || ($country ?? '') !== '')No follow-up due for this filter. Clear the filter to check all.@else No follow-up due in next 7 days.@endif</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Quotes by country">
            <h2>Top countries</h2>
            @if (($byCountryTotal ?? 0) > count($byCountry))
                <p class="dm-note">Showing {{ count($byCountry) }} of {{ $byCountryTotal }} countries.</p>
            @endif
            @php $maxCountry = max(1, collect($byCountry)->max('value') ?? 1); @endphp
            @forelse ($byCountry as $row)
                {{-- V110: Hidden/Unknown masked label — filter/Map link dile sob 0 hoye jeto. --}}
                <div class="dm-bar-row"><span>@if (in_array($row['label'], ['Hidden', 'Unknown'], true)){{ $row['label'] }}@else<a href="{{ request()->fullUrlWithQuery(['country' => $row['label']]) }}" @if ($country === $row['label']) aria-current="true" @endif>{{ $row['label'] }}</a> · <a href="https://www.google.com/maps/search/?api=1&query={{ urlencode($row['label']) }}" target="_blank" rel="noopener noreferrer" aria-label="Map of {{ $row['label'] }} (opens in new tab)">Map</a>@endif</span><span class="dm-bar"><i style="width: {{ (int) round($row['value'] * 100 / $maxCountry) }}%"></i></span><strong>{{ $row['value'] }}</strong></div>
            @empty
                <p class="dm-note">No quote in this time.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Quotes by product">
            <h2>Top products</h2>
            @if (($byProductTotal ?? 0) > count($byProduct))
                <p class="dm-note">Showing {{ count($byProduct) }} of {{ $byProductTotal }} products.</p>
            @endif
            @php $maxProduct = max(1, collect($byProduct)->max('value') ?? 1); @endphp
            @forelse ($byProduct as $row)
                <div class="dm-bar-row"><span>{{ $row['label'] }}</span><span class="dm-bar"><i style="width: {{ (int) round($row['value'] * 100 / $maxProduct) }}%"></i></span><strong>{{ $row['value'] }}</strong></div>
            @empty
                <p class="dm-note">No product enquiry yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Demand trend">
            <h2>Demand trend · quotes per week</h2>
            <p class="dm-note">All countries · all buyer types · last 8 weeks. Filters above do not change this chart.</p>
            @php $maxTrend = max(1, collect($trend)->max('value') ?? 1); @endphp
            @forelse ($trend as $row)
                <div class="dm-bar-row"><span>{{ $row['label'] }}</span><span class="dm-bar"><i style="width: {{ (int) round($row['value'] * 100 / $maxTrend) }}%"></i></span><strong>{{ $row['value'] }}</strong></div>
            @empty
                <p class="dm-note">No quote data yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Latest enquiries">
            <h2>Latest enquiries @if ($country) · {{ $countryLabel ?? $country }} @endif</h2>
            <p class="dm-note">Assign to Sales, set follow-up and buyer type.
                @if ($country)<a href="{{ request()->fullUrlWithQuery(['country' => null]) }}">Show all countries</a>@endif</p>
            {{-- V125: label asol row count; 0 hole button na. --}}
            @if (count($csvRows ?? []) > 0)<button type="button" class="dm-btn" id="dm-market-csv">Download CSV (latest {{ count($csvRows) }})</button>@endif
            @if (($latestTotal ?? 0) > count($latest))<p class="dm-note">Showing {{ count($latest) }} of {{ $latestTotal }} enquiries in this time. Narrow the time or country to see older ones.</p>@endif
            @forelse ($latest as $row)
                {{-- V177: open row te reassign ekhane; closed row te suffix na, reopen text-i thakbe. --}}
                <div class="dm-row">
                    <span>{{ $row['product'] ?? 'Product?' }} · {{ $row['source'] }}</span>
                    <small>{{ $row['country'] ?? '' }} · {{ ucfirst($row['status']) }} · {{ $row['when'] }} @if ($row['buyer_type']) · {{ ucwords(str_replace('_', ' ', $row['buyer_type'])) }} @endif @if (! empty($row['assignee_name'])) · {{ $row['assignee_name'] }}{{ (($row['assignee_inactive'] ?? false) && ! ($row['is_closed'] ?? false)) ? ' · owner changed — reassign here' : '' }} @endif</small>
                </div>
                @if ($row['id'] && ! ($row['can_edit'] ?? true))
                    <p class="dm-note">Closed — reopen in Sales to reassign.</p>
                @elseif ($row['id'])
                    @php $isOldRow = old('_form') === 'assign-'.$row['id']; $followUpValue = $isOldRow ? old('follow_up_at') : $row['follow_up_at']; @endphp
                    <form method="POST" action="{{ route('bd.quotes.assign', $row['id']) }}" class="dm-form">
                        @csrf
                        <input type="hidden" name="_form" value="assign-{{ $row['id'] }}">
                        <input type="hidden" name="quote_id" value="{{ $row['id'] }}">
                        {{-- V118: error re-render e fresh stamp stale
                             guard bypass korto (follow-up er motoi). --}}
                        <input type="hidden" name="expected_updated_at" value="{{ $isOldRow ? old('expected_updated_at', $row['updated_at'] ?? '') : ($row['updated_at'] ?? '') }}">
                        <span class="dm-form-inline">
                            {{-- V158: closed quote e owner select na —
                                 server owner change reject kore, dead
                                 end hoto. Follow-up/buyer type cholbe. --}}
                            @if ($row['is_closed'] ?? false)
                            <span class="dm-note">Closed — reopen in Sales to reassign.</span>
                            @else
                            <select name="assigned_to" class="dm-input" aria-label="Assign to Sales: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}, {{ $row['when'] }}">
                                <option value="">Not assigned</option>
                                {{-- Current assignee inactive/role-bodle gele list e nai; selected option na thakle save e owner muche jeto. --}}
                                @if (! empty($row['assigned_to']) && ! collect($salesUsers)->contains('id', $row['assigned_to']))
                                    <option value="{{ $row['assigned_to'] }}" @selected((string) ($isOldRow ? old('assigned_to') : $row['assigned_to']) === (string) $row['assigned_to'])>{{ $row['assignee_name'] ?? 'Current assignee' }} (current)</option>
                                @endif
                                @foreach ($salesUsers as $person)
                                    <option value="{{ $person['id'] }}" @selected((string) ($isOldRow ? old('assigned_to') : $row['assigned_to']) === (string) $person['id'])>{{ $person['name'] }}</option>
                                @endforeach
                            </select>
                            @endif
                            {{-- Overdue date unchanged rekhe submit: min ajker date hole browser atke dito. --}}
                            <input type="date" name="follow_up_at" value="{{ $followUpValue }}" min="{{ $followUpValue ? min(now('Asia/Dhaka')->toDateString(), $followUpValue) : now('Asia/Dhaka')->toDateString() }}" max="{{ max(now('Asia/Dhaka')->addYears(2)->toDateString(), $followUpValue ?? '') }}" class="dm-input" aria-label="Follow-up date: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}, {{ $row['when'] }}">
                            @if ($row['buyer_type_known'] ?? true)
                            <select name="buyer_type" class="dm-input" aria-label="Buyer type: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}, {{ $row['when'] }}">
                                <option value="">Buyer type?</option>
                                @foreach ($partnerTypes as $type)
                                    {{-- V143: display buyer_type na, alada value — split-masked hole select-i thake na. --}}
                                    <option value="{{ $type }}" @selected(($isOldRow ? old('buyer_type') : ($row['buyer_type_value'] ?? $row['buyer_type'])) === $type)>{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                                @endforeach
                            </select>
                            @else
                            {{-- V111: legacy buyer_type select e nai; field na pathale ager tai thakbe. --}}
                            <span class="dm-note">{{ ($row['buyer_type_split'] ?? false) ? 'Buyer type hidden' : 'Buyer type set by Sales' }}</span>
                            @endif
                            <button type="submit" class="dm-btn" aria-label="Save enquiry: {{ $row['product'] ?? 'Product' }} from {{ $row['country'] ?? '' }}, {{ $row['when'] }}">Save</button>
                        </span>
                    </form>
                @endif
            @empty
                <p class="dm-note">No enquiry{{ $country ? ' for '.($countryLabel ?? $country) : '' }} yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="New market suggestion">
            <h2>New market suggestion</h2>
            <p class="dm-note">Enquiry ache, closed hoy nai ekhono. All countries · all time.</p>
            @if (($newMarketsTotal ?? 0) > count($newMarkets))
                <p class="dm-note">Showing {{ count($newMarkets) }} of {{ $newMarketsTotal }} new markets.</p>
            @endif
            @forelse ($newMarkets as $row)
                <div class="dm-row"><span>{{ $row['label'] }}</span><small>{{ $row['value'] }} enquiry, 0 closed</small></div>
            @empty
                <p class="dm-note">No open new market now.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Product gap">
            <h2>Product gap</h2>
            <p class="dm-note">Active product, ei time e enquiry nai. {{ $productGapScope ?? '' }}</p>
            @if (($productGapTotal ?? 0) > count($productGap))
                <p class="dm-note">Showing {{ count($productGap) }} of {{ $productGapTotal }} products.</p>
            @endif
            @forelse ($productGap as $name)
                <div class="dm-row"><span>{{ $name }}</span></div>
            @empty
                <p class="dm-note">Every active product got an enquiry, or no product yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Partners">
            <h2>Partners / leads</h2>
            @if (($partnersTotal ?? 0) > count($partners))
                <p class="dm-note">Showing {{ count($partners) }} of {{ $partnersTotal }} partners. @if (! ($showAllPartners ?? false))<a href="{{ request()->fullUrlWithQuery(['partners' => 'all']) }}" aria-label="Show more partners">Show more</a>@endif</p>
            @endif
            @php $oldPartner = old('_form') === 'partner'; @endphp
            <form method="POST" action="{{ route('bd.partners.store') }}" class="dm-form">
                @csrf
                <input type="hidden" name="_form" value="partner">
                <span class="dm-form-inline">
                    <input name="name" value="{{ $oldPartner ? old('name') : '' }}" class="dm-input" placeholder="Partner name" maxlength="180" required aria-label="Partner name">
                    <input name="country" value="{{ $oldPartner ? old('country') : '' }}" class="dm-input" placeholder="Country" maxlength="100" aria-label="Partner country">
                    <select name="type" class="dm-input" aria-label="Partner type">
                        <option value="">Type?</option>
                        @foreach ($partnerTypes as $type)
                            <option value="{{ $type }}" @selected(($oldPartner ? old('type') : null) === $type)>{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                        @endforeach
                    </select>
                    <select name="status" class="dm-input" aria-label="Partner status">
                        @foreach ($partnerStatuses as $status)
                            <option value="{{ $status }}" @selected(($oldPartner ? old('status', 'lead') : 'lead') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </span>
                <input name="contact_note" value="{{ $oldPartner ? old('contact_note') : '' }}" class="dm-input" placeholder="Short note. No phone or email." maxlength="500" aria-label="Partner note">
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
                        <input type="hidden" name="expected_status" value="{{ $partner['status_raw'] ?? $partner['status'] }}">
                        {{-- V120: ABA stale form stamp diye dhora. --}}
                        <input type="hidden" name="expected_updated_at" value="{{ $partner['updated_at'] ?? '' }}">
                        <select name="status" class="dm-input" aria-label="Change status of partner {{ $partner['name'] }}">
                            {{-- V112: legacy status list e nai; selected na thakle Update e prothom status boshe jeto.
                                 V118: value raw (logic), label masked display. --}}
                            @if (empty($partner['status_raw'] ?? null))
                                <option value="" selected>No status — pick one</option>
                            @elseif (! in_array($partner['status_raw'], $partnerStatuses, true))
                                <option value="{{ $partner['status_raw'] }}" selected>{{ ucfirst(str_replace('_', ' ', $partner['status'])) }}</option>
                            @endif
                            @foreach ($partnerStatuses as $status)
                                <option value="{{ $status }}" @selected(($partner['status_raw'] ?? $partner['status']) === $status)>{{ ucfirst($status) }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="dm-btn" aria-label="Update partner {{ $partner['name'] }}">Update</button>
                    </form>
                    @endif
                    @if ($partner['mine'])
                    @php $oldPartnerEdit = old('_form') === 'edit-partner-'.$partner['id']; @endphp
                    <details @if ($oldPartnerEdit) open @endif>
                        <summary>Edit partner</summary>
                        <form method="POST" action="{{ route('bd.partners.update', $partner['id']) }}" class="dm-form">
                            @csrf
                            <input type="hidden" name="_form" value="edit-partner-{{ $partner['id'] }}">
                            <input type="hidden" name="expected_updated_at" value="{{ $oldPartnerEdit ? old('expected_updated_at', $partner['updated_at'] ?? '') : ($partner['updated_at'] ?? '') }}">
                            <span class="dm-form-inline">
                                <input name="name" value="{{ $oldPartnerEdit ? old('name', $partner['name_input'] ?? '') : ($partner['name_input'] ?? '') }}" class="dm-input" maxlength="180" placeholder="Partner name" aria-label="Edit partner name">
                                <input name="country" value="{{ $oldPartnerEdit ? old('country', $partner['country_input'] ?? '') : ($partner['country_input'] ?? '') }}" class="dm-input" maxlength="100" placeholder="Country" aria-label="Edit partner country">
                                <select name="type" class="dm-input" aria-label="Edit partner type">
                                    <option value="">Type?</option>
                                    @foreach ($partnerTypes as $type)
                                        <option value="{{ $type }}" @selected(($oldPartnerEdit ? old('type', $partner['type_value'] ?? '') : ($partner['type_value'] ?? '')) === $type)>{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                                    @endforeach
                                </select>
                            </span>
                            <input name="contact_note" value="{{ $oldPartnerEdit ? old('contact_note', $partner['note_input'] ?? '') : ($partner['note_input'] ?? '') }}" class="dm-input" maxlength="500" placeholder="Short note. No phone or email." aria-label="Edit partner note">
                            <button type="submit" class="dm-btn">Save partner</button>
                        </form>
                    </details>
                    @endif
                    @if ($partner['can_delete'] ?? $partner['mine'])
                        <form method="POST" action="{{ route('bd.partners.delete', $partner['id']) }}" onsubmit="return confirm('Delete this partner?')">
                            @csrf
                            <input type="hidden" name="expected_updated_at" value="{{ $partner['updated_at'] ?? '' }}">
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
            @php $oldNote = old('_form') === 'note'; @endphp
            <form method="POST" action="{{ route('bd.notes.store') }}" class="dm-form" id="dm-bd-note-form">
                @csrf
                <input type="hidden" name="_form" value="note">
                <span class="dm-form-inline">
                    <select name="type" id="dm-bd-note-type" class="dm-input" aria-label="Note type">
                        {{-- V124: _other sudhu legacy note dekhanor bucket;
                             create select e thakle save validation e atke jeto. --}}
                        @foreach ($noteTypes as $value => $label)
                            @if ($value !== '_other')
                            <option value="{{ $value }}" @selected(($oldNote ? old('type', 'market') : 'market') === $value)>{{ $label }}</option>
                            @endif
                        @endforeach
                    </select>
                    <input name="country" id="dm-bd-note-country" value="{{ $oldNote ? old('country') : '' }}" class="dm-input" placeholder="Country" maxlength="100" aria-label="Note country">
                    <input type="date" name="event_date" id="dm-bd-note-date" value="{{ $oldNote ? old('event_date') : '' }}" min="{{ now('Asia/Dhaka')->subYear()->toDateString() }}" max="{{ now('Asia/Dhaka')->addYears(2)->toDateString() }}" class="dm-input" aria-label="Event date">
                    <select name="status" id="dm-bd-note-status" class="dm-input" aria-label="Note status">
                        @foreach ($noteStatuses as $status)
                            <option value="{{ $status }}" @selected(($oldNote ? old('status', 'open') : 'open') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                </span>
                <input name="title" id="dm-bd-note-title" value="{{ $oldNote ? old('title') : '' }}" class="dm-input" placeholder="Title" maxlength="180" required aria-label="Note title">
                <textarea name="body" id="dm-bd-note-body" class="dm-textarea" placeholder="Short note. No phone or email." maxlength="3000" aria-label="Note details">{{ $oldNote ? old('body') : '' }}</textarea>
                <button type="submit" class="dm-btn dm-btn-primary">Save note</button>
            </form>
        </section>

        @foreach ($noteTypes as $type => $label)
            <section class="dm-card" aria-label="{{ $label }}">
                <h2>{{ $label }}</h2>
                @if ($type === 'embassy')<p class="dm-note">Name and country only. No phone or email here.</p>@endif
                @if ($type === 'import_rule')<p class="dm-note">Rule change dekhle ekhane alert note rakho.</p>@endif
                @if ($type === 'sample')<p class="dm-note">Status: planned, sent, received.</p>@endif
                @if (($noteTotals[$type] ?? 0) > count($notesByType[$type] ?? []))
                    <p class="dm-note">Showing {{ count($notesByType[$type] ?? []) }} of {{ $noteTotals[$type] }} notes. @if (! ($showAllNotes ?? false))<a href="{{ request()->fullUrlWithQuery(['notes' => 'all']) }}" aria-label="Show more notes">Show more</a>@endif</p>
                @endif
                @forelse ($notesByType[$type] ?? [] as $note)
                    <div class="dm-row {{ ($note['overdue'] ?? false) ? 'dm-row-late' : '' }}">
                        <span>{{ $note['title'] }} @if ($note['country']) · {{ $note['country'] }} @endif</span>
                        <small>{{ ucfirst($note['status']) }} @if ($note['date']) · {{ $note['date'] }}{{ ($note['overdue'] ?? false) ? ' · overdue' : '' }} @endif @if ($note['body']) · {{ $note['body'] }} @endif</small>
                    </div>
                    @if ($note['mine'])
                        <span class="dm-form-inline">
                            <form method="POST" action="{{ route('bd.notes.status', $note['id']) }}" class="dm-form">
                                @csrf
                                <input type="hidden" name="expected_status" value="{{ $note['status_raw'] ?? $note['status'] }}">
                                {{-- V120: ABA stale form stamp diye dhora. --}}
                                <input type="hidden" name="expected_updated_at" value="{{ $note['updated_at'] ?? '' }}">
                                <select name="status" class="dm-input" aria-label="Change status of note: {{ $note['title'] }}">
                                    {{-- V118: value raw (logic), label masked display. --}}
                                    @if (empty($note['status_raw'] ?? null))
                                        <option value="" selected>No status — pick one</option>
                                    @elseif (! in_array($note['status_raw'], $noteStatuses, true))
                                        <option value="{{ $note['status_raw'] }}" selected>{{ ucfirst(str_replace('_', ' ', $note['status'])) }}</option>
                                    @endif
                                    @foreach ($noteStatuses as $status)
                                        <option value="{{ $status }}" @selected(($note['status_raw'] ?? $note['status']) === $status)>{{ ucfirst($status) }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="dm-btn" aria-label="Update note: {{ $note['title'] }}">Update</button>
                            </form>
                            @php $oldNoteEdit = old('_form') === 'edit-note-'.$note['id']; @endphp
                            <details @if ($oldNoteEdit) open @endif>
                                <summary>Edit note</summary>
                                <form method="POST" action="{{ route('bd.notes.update', $note['id']) }}" class="dm-form">
                                    @csrf
                                    <input type="hidden" name="_form" value="edit-note-{{ $note['id'] }}">
                                    <input type="hidden" name="expected_updated_at" value="{{ $oldNoteEdit ? old('expected_updated_at', $note['updated_at'] ?? '') : ($note['updated_at'] ?? '') }}">
                                    <span class="dm-form-inline">
                                        {{-- V180: note type edit. --}}
                                        <select name="type" class="dm-input" aria-label="Edit note type">
                                            @if ($type === '_other')<option value="" @selected(! ($oldNoteEdit && old('type')))>Pick type</option>@endif
                                            @foreach ($noteTypes as $typeValue => $typeLabel)
                                                @if ($typeValue !== '_other')
                                                <option value="{{ $typeValue }}" @selected(($oldNoteEdit ? old('type', $type) : $type) === $typeValue)>{{ $typeLabel }}</option>
                                                @endif
                                            @endforeach
                                        </select>
                                        <input name="country" value="{{ $oldNoteEdit ? old('country', $note['country_input'] ?? '') : ($note['country_input'] ?? '') }}" class="dm-input" maxlength="100" placeholder="Country" aria-label="Edit note country">
                                        {{-- V181: create er moto min/max, legacy date range er baire hole seta shoho widen — na hole unchanged save browser atke dito. --}}
                                        <input type="date" name="event_date" value="{{ $oldNoteEdit ? old('event_date', $note['date_value'] ?? '') : ($note['date_value'] ?? '') }}" min="{{ ($note['date_value'] ?? '') ? min(now('Asia/Dhaka')->subYear()->toDateString(), $note['date_value']) : now('Asia/Dhaka')->subYear()->toDateString() }}" max="{{ max(now('Asia/Dhaka')->addYears(2)->toDateString(), $note['date_value'] ?? '') }}" class="dm-input" aria-label="Edit note date">
                                    </span>
                                    <input name="title" value="{{ $oldNoteEdit ? old('title', $note['title_input'] ?? '') : ($note['title_input'] ?? '') }}" class="dm-input" maxlength="180" placeholder="Title" aria-label="Edit note title">
                                    <textarea name="body" class="dm-textarea" maxlength="3000" placeholder="Short note. No phone or email." aria-label="Edit note details">{{ $oldNoteEdit ? old('body', $note['body_input'] ?? '') : ($note['body_input'] ?? '') }}</textarea>
                                    <button type="submit" class="dm-btn">Save note</button>
                                </form>
                            </details>
                            @if ($note['can_delete'] ?? true)
                            <form method="POST" action="{{ route('bd.notes.delete', $note['id']) }}" onsubmit="return confirm('Delete this note?')">
                                @csrf
                                <input type="hidden" name="expected_updated_at" value="{{ $note['updated_at'] ?? '' }}">
                                <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Delete note: {{ $note['title'] }}">Delete</button>
                            </form>
                            @endif
                        </span>
                    @endif
                @empty
                    <p class="dm-note">Nothing yet.</p>
                @endforelse
            </section>
        @endforeach

        <section class="dm-card" aria-label="Country targets">
            <h2>Country target · goal progress</h2>
            @if (($targetsTotal ?? 0) > count($targets))
                <p class="dm-note">Showing {{ count($targets) }} of {{ $targetsTotal }} targets. @if (! ($showAllTargets ?? false))<a href="{{ request()->fullUrlWithQuery(['targets' => 'all']) }}" aria-label="Show more targets">Show more</a>@endif</p>
            @endif
            @php $oldTarget = old('_form') === 'target'; @endphp
            <form method="POST" action="{{ route('bd.targets.store') }}" class="dm-form">
                @csrf
                <input type="hidden" name="_form" value="target">
                <span class="dm-form-inline">
                    <input name="country" value="{{ $oldTarget ? old('country') : '' }}" class="dm-input" placeholder="Country" maxlength="100" required aria-label="Target country">
                    <input type="month" name="month" value="{{ $oldTarget ? old('month', $thisMonth) : $thisMonth }}" min="{{ now('Asia/Dhaka')->startOfMonth()->subMonth()->format('Y-m') }}" max="{{ now('Asia/Dhaka')->startOfMonth()->addMonths(12)->format('Y-m') }}" class="dm-input" required aria-label="Target month">
                    <input type="number" inputmode="numeric" name="target_enquiries" value="{{ $oldTarget ? old('target_enquiries') : '' }}" min="1" max="100000" class="dm-input" placeholder="Target enquiries" required aria-label="Target enquiries">
                    <button type="submit" class="dm-btn dm-btn-primary">Save target</button>
                </span>
            </form>
            @forelse ($targets as $target)
                <div class="dm-bar-row"><span>{{ $target['country'] }} · {{ $target['month'] }}</span><span class="dm-bar"><i style="width: {{ min(100, $target['percent']) }}%"></i></span><strong>{{ $target['actual'] }}/{{ $target['target'] }} · {{ $target['percent'] }}%</strong></div>
                @if ($target['can_delete'] ?? $target['mine'])
                    <form method="POST" action="{{ route('bd.targets.delete', $target['id']) }}" onsubmit="return confirm('Delete this target?')">
                        @csrf
                        <input type="hidden" name="expected_updated_at" value="{{ $target['updated_at'] ?? '' }}">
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
            @if (($topPathsTotal ?? 0) > count($topPaths))
                <p class="dm-note">Showing {{ count($topPaths) }} of {{ $topPathsTotal }} pages.</p>
            @endif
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
                @if (($shipmentsTotal ?? 0) > count($shipments))
                    <p class="dm-note">Showing {{ count($shipments) }} of {{ $shipmentsTotal }} shipments. @if (! ($showAllShipments ?? false))<a href="{{ request()->fullUrlWithQuery(['shipments' => 'all']) }}" aria-label="Show more shipments">Show more</a>@endif</p>
                @endif
                @forelse ($shipments as $row)
                    <div class="dm-row">
                        <span>{{ $row['product'] ?? 'Product?' }} · {{ $row['origin'] ?? '?' }} to {{ $row['destination'] ?? '?' }}</span>
                        <small>{{ $row['status_label'] ?? '' }} @if ($row['departure']) · out {{ $row['departure'] }} @endif @if ($row['arrival']) · {{ ($row['arrival_is_eta'] ?? false) ? 'ETA' : 'in' }} {{ $row['arrival'] }} @endif</small>
                    </div>
                @empty
                    <p class="dm-note">No shipment yet.</p>
                @endforelse
            @endif
        </section>

        <section class="dm-card" aria-label="Calendar and scorecard">
            <h2>Calendar</h2>
            @if (($calendarTotal ?? 0) > count($calendar))
                <p class="dm-note">Showing {{ count($calendar) }} of {{ $calendarTotal }} dated notes.</p>
            @endif
            @forelse ($calendar as $row)
                <div class="dm-row {{ ($row['overdue'] ?? false) ? 'dm-row-late' : '' }}"><span>{{ $row['label'] }} @if ($row['country']) · {{ $row['country'] }} @endif</span><small>{{ $row['date'] }}{{ ($row['overdue'] ?? false) ? ' · overdue' : '' }}</small></div>
            @empty
                <p class="dm-note">No dated note. Fair or visit date diye note add koro.</p>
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
            @php $oldTask = old('_form') === 'task'; @endphp
            <form method="POST" action="{{ route('bd.tasks.store') }}" class="dm-form">
                @csrf
                <input type="hidden" name="_form" value="task">
                <input name="title" value="{{ $oldTask ? old('title') : '' }}" class="dm-input" placeholder="Task title" maxlength="255" required aria-label="Task title">
                <span class="dm-form-inline">
                    <select name="assigned_to" class="dm-input" aria-label="Task person">
                        <option value="">Me</option>
                        @foreach ($people as $person)
                            <option value="{{ $person['id'] }}" @selected((string) ($oldTask ? old('assigned_to') : '') === (string) $person['id'])>{{ $person['name'] }}</option>
                        @endforeach
                    </select>
                    <input type="date" name="due_at" value="{{ $oldTask ? old('due_at') : '' }}" min="{{ now('Asia/Dhaka')->toDateString() }}" max="{{ now('Asia/Dhaka')->addYear()->toDateString() }}" class="dm-input" aria-label="Task due date">
                    <button type="submit" class="dm-btn dm-btn-primary">Create task</button>
                </span>
            </form>
        </section>

        <section class="dm-card" aria-label="My payslip">
            <h2>My payslip</h2>
            @forelse ($payslips as $row)
                <div class="dm-row"><span>{{ $row['month'] ?? '' }} · {{ $row['status'] === 'held' ? 'Held — not paid yet. Ask OM.' : ucfirst($row['status']) }}</span><small>Net {{ $row['net'] }} BDT</small></div>
            @empty
                <p class="dm-note">No approved payslip yet.</p>
            @endforelse
            @if (($payslipsTotal ?? 0) > count($payslips))<p class="dm-note">Showing latest {{ count($payslips) }} of {{ $payslipsTotal }} payslips.</p>@endif
            <p><a class="dm-btn" href="{{ url('/business-development/my-payslip') }}">Open full payslip</a></p>
        </section>
    </div>
    {{-- V121: CSV name e applied range/filter — invalid range
         e typed date name e asto, othocho data days window er.
         Country label masked, slug kore nao. --}}
    @php
        $dmCsvWindow = ($rangeApplied ?? false) ? $from.'-to-'.$to : $days.'d';
        $dmCsvFilters = collect([
            ($countryLabel ?? '') !== '' ? \Illuminate\Support\Str::slug($countryLabel) : null,
            ($source ?? 'all') !== 'all' ? $source : null,
            ($buyerType ?? '') !== '' ? str_replace('_', '-', $buyerType) : null,
        ])->filter()->implode('-');
        // V182: file name e asol row count, button er moto.
        $dmCsvName = 'desh-maya-market-latest'.count($csvRows ?? []).'-'.$dmCsvWindow
            .($dmCsvFilters !== '' ? '-'.$dmCsvFilters : '').'.csv';
    @endphp
<script>
(function(){var btn=document.getElementById('dm-market-csv');if(!btn)return;
var rows=@json($csvRows);
btn.addEventListener('click',function(){
var esc=function(v){var s=String(v==null?'':v);if(/^[\x00-\x20]*[=+\-@]/.test(s))s="'"+s;return '"'+s.replace(/"/g,'""')+'"';};
var csv='Source,Country,Product,Status\n'+rows.map(function(r){return r.map(esc).join(',');}).join('\n');
var a=document.createElement('a');
a.href=URL.createObjectURL(new Blob(['\uFEFF'+csv],{type:'text/csv;charset=utf-8'}));
a.download=@json($dmCsvName);a.click();URL.revokeObjectURL(a.href);});})();
(function(){var btn=document.getElementById('dm-print-monthly');if(!btn)return;
btn.addEventListener('click',function(){
var section=document.getElementById('dm-monthly-summary');if(!section)return;
// V181: clone theke Print button bad — print copy te button asto.
// Popup block hole puro page print na kore chhoto note dekhao.
var clone=section.cloneNode(true);
var cloneBtn=clone.querySelector('#dm-print-monthly');
if(cloneBtn)cloneBtn.remove();
var win=window.open('','_blank');
if(!win){var note=document.getElementById('dm-print-note');
if(!note){note=document.createElement('p');note.id='dm-print-note';
note.className='dm-note';btn.after(note);}
note.textContent='Popup blocked. Allow popups, then tap Print summary again.';
return;}
win.document.write('<html><head><title>Monthly summary</title></head><body>'+clone.innerHTML+'</body></html>');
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
// V124: draft e sudhu title/body chilo — type/country/date/
// status refresh e hariye jeto, othocho "auto-saves" lekha.
var extra=[['dm-bd-note-type','type'],['dm-bd-note-country','country'],
['dm-bd-note-date','date'],['dm-bd-note-status','status']]
.map(function(pair){return{el:document.getElementById(pair[0]),
name:pair[1],
key:'dm-bd-note-'+pair[1]+'-'+uid};}).filter(function(f){return f.el;});
localStorage.removeItem('dm-bd-note-title');
localStorage.removeItem('dm-bd-note-body');
// V128: expiry restore er age — age expired draft form e
// uthe asto, ek keystroke e abar fresh hoye jeto. Stamp
// na thakleo expired (legacy key).
[tk,bk].concat(extra.map(function(f){return f.key;}))
.forEach(function(k){var at=parseInt(localStorage.getItem(k+'-at')||'0',10);
if(!at||Date.now()-at>86400000){localStorage.removeItem(k);
localStorage.removeItem(k+'-at');}});
// V114: draft sudhu save hole clear — reject hole draft
// hariye jeto. Server success flash ele clear.
@if (session('bd_note_saved'))
localStorage.removeItem(tk);localStorage.removeItem(tk+'-at');
localStorage.removeItem(bk);localStorage.removeItem(bk+'-at');
extra.forEach(function(f){localStorage.removeItem(f.key);
localStorage.removeItem(f.key+'-at');});
@endif
@if (! ($oldNote ?? false))
if(!title.value){title.value=localStorage.getItem(tk)||'';}
if(!body.value){body.value=localStorage.getItem(bk)||'';}
extra.forEach(function(f){var saved=localStorage.getItem(f.key);
if(!saved)return;
if(f.el.tagName==='SELECT'){
if([].some.call(f.el.options,function(o){return o.value===saved;})){
f.el.value=saved;}}
else if(!f.el.value){f.el.value=saved;}});
@endif
// V125: rejected contact text draft e theke jeto shared
// browser e — phone/email-like hole save na, purono muche dao.
// Draft 24 ghonta pore expire.
// V154: Roman/Bangla spelled digit word (shunno/ek/shat,
// শূন্য/এক/সাত) server reject kore, kintu draft e theke jeto.
var dmSpelled=function(v){return (v.match(/(?:^|[^\p{L}])(?:zero|one|two|three|four|five|six|seven|eight|nine|shunno|ek|dui|tin|char|pach|panch|choy|chhoy|chhoi|sat|shat|aat|aath|noy|noi|শূন্য|এক|দুই|তিন|চার|পাঁচ|ছয়|সাত|আট|নয়)(?![\p{L}])/giu)||[]).length;};
var dmContactLike=function(v){return /[^\s@]+@[^\s@]+\.[a-z]{2,}/i.test(v)
// V154: symbol-ghora at/dot email (john|at|gmail|dot|com,
// john(at)gmail.com) o draft e theke jeto.
||/\w+\s*(?:[|:;~#=]at[|:;~#=]|\[at\]|\(at\)|\{at\}|<at>)\s*\w+\s*(?:\.|[|:;~#=]dot[|:;~#=]|\[dot\]|\(dot\)|\{dot\}|<dot>)\s*[a-z]{2,}/i.test(v)
// V134: + chara international number ar "at ... dot" email
// o draft e theke jeto.
// V151: separator email (gmail=com), bracket at/dot,
// "john at gmail.com", john@@gmail.com ar spelled digit
// phone o draft e theke jeto.
||/[^\s@]+@[a-z][\w-]*[,\-_;:\/|~#=+&%*^$•·—–][a-z]{2,}/i.test(v)
||/\b\w+\s*(?:\[at\]|\(at\)|\{at\}|<at>)\s*\w+/i.test(v)
||/\b\w+\s+at\s+\w+\.[a-z]{2,}/i.test(v)
||/@@/.test(v)
||(dmSpelled(v)>=3
&&(v.match(/\p{Nd}/gu)||[]).length+dmSpelled(v)>=9)
||/\b\w+\s+at\s+\w+\s+dot\s+\w+/i.test(v)
// V153: mot 9+ digit manei phone na ("Fair 2026" + "500 kg
// for 20 buyers" draft muche jeto) — phone-shaped digit run
// (separator shoho jora) 9+ holei contact-like.
// V156: pipe/bullet/en-dash/underscore/colon separator
// phone server reject kore, draft e theke jeto.
||/(?:\p{Nd}[\s\-().\/|•·—–_:;*]*){8,}\p{Nd}/u.test(v);};
var dmAllKeys=[tk,bk].concat(extra.map(function(f){return f.key;}));
// V139: event date er 8 digit combined count e dhukle title e
// 1 digit thaklei draft muche jeto — date field bad dao.
var dmCombined=function(){var parts=[title.value,body.value]
.concat(extra.filter(function(f){return f.name!=='date';})
.map(function(f){return f.el.value;}));
return dmContactLike(parts.join(' '))
// V150: seam-split email (title john@ + body gmail.com)
// space-join e pass kore draft e theke jeto, server
// reject korto. Faka-join ar @/. er pasher space mucheo
// check koro, split phone er motoi draft clear hobe.
||dmContactLike(parts.join(''))
||dmContactLike(parts.join(' ').replace(/\s*([@.])\s*/g,'$1'))
// V138/V153: title+body te bhag kora number join'' e phone
// run hoye dmContactLike ei dhora pore; mot digit count na.
};
var dmSaveDraft=function(k,v){if(dmContactLike(v)||dmCombined()){
dmAllKeys.forEach(function(key){localStorage.removeItem(key);
localStorage.removeItem(key+'-at');});return;}
localStorage.setItem(k,v);
// V158: ek field edit korle baki draft field gulor expiry-o
// refresh — age prottek field alada expire hoye draft er
// ordhek hariye jeto.
var dmNow=String(Date.now());
dmAllKeys.forEach(function(key){
if(key===k||localStorage.getItem(key)!==null){
localStorage.setItem(key+'-at',dmNow);}});};
title.addEventListener('input',function(){dmSaveDraft(tk,title.value);});
body.addEventListener('input',function(){dmSaveDraft(bk,body.value);});
// V126: extra field (country shoho) o contact-check + expiry
// diye jabe — age raw localStorage e theke jeto.
extra.forEach(function(f){f.el.addEventListener('change',function(){
dmSaveDraft(f.key,f.el.value);});
f.el.addEventListener('input',function(){
dmSaveDraft(f.key,f.el.value);});});
}catch(e){}})();
</script>
</x-filament-panels::page>
