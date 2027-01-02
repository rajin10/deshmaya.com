<x-filament-panels::page>
    {{-- V153: old input middleware filter kore; blade re-flash old value dhore rakhto. --}}
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @if (session('quote_status'))<p class="dm-note" role="status">{{ session('quote_status') }}</p>@endif
        @if (session('quote_error'))<p class="dm-note dm-note-error" role="alert">{{ session('quote_error') }}</p>@endif

        <p class="dm-note">Counts: quotes received in last 30 days, by status now. List: all quotes. Tap a status to update. Closed asks first.</p>
        <div class="dm-pulse">
            <span><strong>{{ $counts['new'] ?? 0 }}</strong> New</span>
            <span><strong>{{ $counts['reviewing'] ?? 0 }}</strong> Reviewing</span>
            <span><strong>{{ $counts['quoted'] ?? 0 }}</strong> Quoted</span>
            <span><strong>{{ $counts['closed'] ?? 0 }}</strong> Closed</span>
        </div>

        @if (! empty($dueFollowUps))
            <section class="dm-card" aria-label="Follow-up due" style="border-left: 4px solid #d97706">
                <h2>Follow-up due</h2>
                @if ($followUpTotal > count($dueFollowUps))<p class="dm-note">Showing {{ count($dueFollowUps) }} of {{ $followUpTotal }}. Due soon first. @if (! $showAllFollowUps)<a href="{{ request()->fullUrlWithQuery(['followups' => 'all']) }}" aria-label="Show more follow-ups">Show more</a>@else Close or move some follow-ups to see the rest.@endif</p>@endif
                @foreach ($dueFollowUps as $due)
                    <article class="dm-row">
                        <div>
                            <strong>{{ $due['company'] }}</strong>
                            <span class="dm-pill {{ $due['overdue'] ? 'dm-pill-late' : 'dm-pill-present' }}">{{ $due['due_label'] }}</span>
                            <p class="dm-note">{{ $due['product'] ?? 'Product?' }}@if ($due['owner']) · Owner: {{ $due['owner'] }}@endif @if ($due['status'] ?? null) · {{ ucfirst($due['status']) }}@endif</p>
                            <div class="dm-task-actions">
                                {{-- V116: exact quote id; clear search/status/page so it cannot land filtered out. --}}
                                <a class="dm-btn" href="{{ request()->fullUrlWithQuery(['quote' => $due['id'], 'q' => null, 'status' => null, 'page' => null]) }}" aria-label="Open quote {{ $due['id'] }} for {{ $due['company'] }}">Open quote</a>
                                {{-- V118: locked (onnor owned) follow-up e WhatsApp na. --}}
                                @if (($due['can_edit'] ?? true) && ($due['whatsapp'] ?? null))<a class="dm-btn" href="https://wa.me/{{ $due['whatsapp'] }}" target="_blank" rel="noopener" aria-label="WhatsApp {{ $due['company'] }} (opens in new tab)">WhatsApp</a>@endif
                            </div>
                        </div>
                    </article>
                @endforeach
            </section>
        @endif

        <section class="dm-card" aria-label="Quote requests">
            <h2>Buyer quotes</h2>
            <form method="GET" class="dm-form dm-form-inline" role="search">
                {{-- V125: search e expanded list collapse hoto. --}}
                @if ($showAllContacts ?? false)<input type="hidden" name="contacts" value="all">@endif
                @if ($showAllFollowUps ?? false)<input type="hidden" name="followups" value="all">@endif
                <input name="q" type="search" autocomplete="off" maxlength="120" value="{{ old('q', $search) }}" placeholder="Search company, product, country, phone" class="dm-input" aria-label="Search quotes">
                <select name="status" class="dm-input" aria-label="Status">
                    <option value="">All status</option>
                    @foreach (['new','reviewing','quoted','closed'] as $st)
                        <option value="{{ $st }}" @selected($st === $statusFilter)>{{ ucfirst($st) }}</option>
                    @endforeach
                </select>
                <button type="submit" class="dm-btn">Search</button>
                {{-- V179: Clear e expanded contacts/followups list collapse hobe na. --}}
                @if ($search || $statusFilter || ($quoteId ?? 0) > 0)<a class="dm-btn" href="{{ request()->fullUrlWithQuery(['q' => null, 'status' => null, 'page' => null, 'quote' => null]) }}">Clear</a>@endif
            </form>
            @forelse ($quotes as $quote)
                <article class="dm-row" data-quote-row>
                    <div>
                        <strong>{{ $quote['company'] }}</strong>
                        {{-- V181: blank status new dekhabe. --}}
                        <i class="dm-status-pill">{{ ucfirst($quote['status'] ?: 'new') }}</i>
                        @if (! empty($quote['owner']))<span class="dm-pill dm-pill-present">Owner: {{ $quote['owner'] }}</span>@endif
                        <p class="dm-note">{{ $quote['product'] ?? 'Product?' }}@if ($quote['quantity']) · {{ $quote['quantity'] }}@endif
                            · {{ $quote['country'] ?? 'Country?' }} · {{ $quote['when'] }}</p>
                        @if ($quote['message'])
                            {{-- V116: long buyer message was cut at 3 lines, unreadable. --}}
                            @if (mb_strlen($quote['message']) > 180)
                                <details><summary>Read full message</summary><p style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $quote['message'] }}</p></details>
                            @else
                                <p class="dm-clamp">{{ $quote['message'] }}</p>
                            @endif
                        @endif
                        @if (! empty($quote['note']))<p class="dm-note">Note: {{ $quote['note'] }}</p>@endif
                        @if (($quote['amount'] ?? null) !== null && $quote['amount'] !== '')<p class="dm-note">Amount: {{ $quote['currency'] }} {{ number_format((float) $quote['amount'], 2) }}</p>@endif
                        <div class="dm-task-actions">
                            {{-- V118: locked quote e contact button o na; mailto te ?#&% encode — "a?bcc=..." header inject korte parto. --}}
                            {{-- V126: tel/wa link na holeo number text e dekha jabe (can_edit holei). --}}
                            @if (($quote['can_edit'] ?? true) && ! empty($quote['phone']))<span class="dm-note">{{ $quote['phone'] }}</span>@endif
                            @if (($quote['can_edit'] ?? true) && ! empty($quote['email']))<span class="dm-note">{{ $quote['email'] }}</span>@endif
                            @if (($quote['can_edit'] ?? true) && $quote['email'])<a class="dm-btn dm-reply-email" href="{{ \App\Support\Mailto::href($quote['email']) }}" aria-label="Email {{ $quote['company'] }}">Email</a>@endif
                            @if (($quote['can_edit'] ?? true) && ! empty($quote['tel']))<a class="dm-btn" href="tel:{{ $quote['tel'] }}" aria-label="Call {{ $quote['company'] }}">Call</a>@endif
                            @if (($quote['can_edit'] ?? true) && $quote['whatsapp'])<a class="dm-btn dm-reply-wa" href="https://wa.me/{{ $quote['whatsapp'] }}" target="_blank" rel="noopener" aria-label="WhatsApp {{ $quote['company'] }} (opens in new tab)">WhatsApp</a>@endif
                            @if ($quote['can_edit'] ?? true)
                            <form method="POST" action="{{ route('quotes.status', $quote['id']) }}" class="dm-chip-row" aria-label="Set status for {{ $quote['company'] }}, one tap">
                                @csrf
                                <input type="hidden" name="expected_updated_at" value="{{ $quote['updated_at'] ?? '' }}">
                                @foreach (['new','reviewing','quoted','closed'] as $status)
                                    <button type="submit" name="status" value="{{ $status }}"
                                        class="dm-chip {{ $status === $quote['status'] ? 'dm-chip-on' : '' }}" aria-label="Set {{ $quote['company'] }} quote status: {{ ucfirst($status) }}" aria-pressed="{{ $status === $quote['status'] ? 'true' : 'false' }}"
                                        @if ($status === 'closed' && $quote['status'] !== 'closed') onclick="return confirm('Close this quote?')" @endif>{{ ucfirst($status) }}</button>
                                @endforeach
                            </form>
                            @else
                            <p class="dm-note">{{ $quote['lock_label'] ?? 'Locked — ask OM.' }}</p>
                            @endif
                        </div>
                        {{-- V118: locked quote e reply template o na. --}}
                        @if ($quote['can_edit'] ?? true)
                        <div class="dm-form dm-form-inline" style="margin-top: 8px">
                            <label class="dm-note">Reply template
                                {{-- V183: saved amount thakle price reply te boshe jabe, abar type korte hobe na. --}}
                                <select class="dm-input dm-reply-template" aria-label="Reply template"
                                    data-name="{{ $quote['name'] }}" data-product="{{ $quote['product'] ?? 'your product' }}"
                                    data-email="{{ $quote['email'] }}" data-whatsapp="{{ $quote['whatsapp'] }}"
                                    @if (($quote['amount'] ?? null) !== null && $quote['amount'] !== '') data-amount="{{ $quote['amount'] }}" data-currency="{{ $quote['currency'] }}" @endif>
                                    <option value="">Choose reply…</option>
                                    <option value="thanks">Thank you, checking</option>
                                    <option value="price">Price reply ({{ ($quote['amount'] ?? null) !== null && $quote['amount'] !== '' ? 'saved amount' : 'add your price' }})</option>
                                    <option value="followup">Gentle follow-up</option>
                                </select>
                            </label>
                            {{-- V115: preview editable — price bosiye tobei link e jabe. --}}
                            <textarea class="dm-input dm-reply-preview" rows="3" hidden aria-label="Reply text — edit before sending"></textarea>
                        </div>
                        @endif
                        @if (! empty($quote['has_sales_fields']) && ($quote['can_edit'] ?? true))
                            @php $dmOldQuote = (int) session('quote_form_id', 0) === (int) $quote['id']; @endphp
                            @if (! empty($quote['is_closed']))
                                {{-- V157: closed quote owner bodlano jay na — dead form na, short note. --}}
                                <p class="dm-note">Closed quote — reopen to reassign owner.</p>
                            @else
                            <form method="POST" action="{{ route('quotes.assign', $quote['id']) }}" class="dm-form dm-form-inline" style="margin-top: 8px">
                                @csrf
                                <input type="hidden" name="expected_updated_at" value="{{ $quote['updated_at'] ?? '' }}">
                                <label class="dm-note">Owner
                                    <select name="assigned_to" class="dm-input" aria-label="Quote owner for {{ $quote['company'] }}">
                                        <option value="">No owner</option>
                                        @if (! empty($quote['owner_id']) && empty($quote['owner_in_list']))
                                            {{-- V107: current owner list e nai (inactive/onno role) — selected option na thakle Set owner e muche jeto. --}}
                                            {{-- V157: current owner naam active owner er sathe mille #id dao, vul assign na. --}}
                                            <option value="{{ $quote['owner_id'] }}" @selected((string) ($dmOldQuote ? old('assigned_to', $quote['owner_id']) : $quote['owner_id']) === (string) $quote['owner_id'])>{{ $quote['owner'].(collect($owners)->contains(fn ($o) => \App\Support\TextGuard::normKey($o['name']) === \App\Support\TextGuard::normKey($quote['owner'])) ? ' #'.$quote['owner_id'] : '').(! empty($quote['owner_inactive']) ? ' (inactive)' : '') }}</option>
                                        @endif
                                        @foreach ($owners as $owner)
                                            <option value="{{ $owner['id'] }}" @selected((string) ($dmOldQuote ? old('assigned_to', $quote['owner_id']) : $quote['owner_id']) === (string) $owner['id'])>{{ $owner['name'] }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <button type="submit" class="dm-btn" aria-label="Set owner for {{ $quote['company'] }} quote">Set owner</button>
                            </form>
                            @endif
                            <form method="POST" action="{{ route('quotes.details', $quote['id']) }}" class="dm-form dm-form-inline" style="margin-top: 8px">
                                @csrf
                                <input type="hidden" name="expected_updated_at" value="{{ $quote['updated_at'] ?? '' }}">
                                <input name="note" maxlength="2000" class="dm-input" placeholder="Short note" aria-label="Quote note for {{ $quote['company'] }}"
                                    value="{{ $dmOldQuote ? old('note', $quote['note']) : $quote['note'] }}">
                                {{-- V112: type=number comma/Bangla digit type korte dito na. --}}
                                <input name="amount" type="text" inputmode="decimal" maxlength="20" class="dm-input" placeholder="Amount" aria-label="Quote amount for {{ $quote['company'] }}"
                                    value="{{ $dmOldQuote ? old('amount', $quote['amount']) : $quote['amount'] }}" style="max-width: 130px">
                                <select name="currency" class="dm-input" aria-label="Currency for {{ $quote['company'] }} quote" style="max-width: 100px">
                                    @php $dmCurrency = $dmOldQuote ? old('currency', $quote['currency']) : $quote['currency']; @endphp
                                    @if ($dmCurrency && ! in_array($dmCurrency, ['BDT', 'USD'], true))<option value="{{ $dmCurrency }}" selected>{{ $dmCurrency }}</option>@endif
                                    @foreach (['BDT', 'USD'] as $currency)
                                        <option value="{{ $currency }}" @selected(($dmOldQuote ? old('currency', $quote['currency']) : $quote['currency']) === $currency)>{{ $currency }}</option>
                                    @endforeach
                                </select>
                                <label class="dm-note">Follow-up
                                    <input name="follow_up_at" type="date" class="dm-input" aria-label="Follow-up date for {{ $quote['company'] }} quote"
                                        value="{{ $dmOldQuote ? old('follow_up_at', $quote['follow_up_at']) : $quote['follow_up_at'] }}">
                                </label>
                                <button type="submit" class="dm-btn dm-btn-primary" aria-label="Save note for {{ $quote['company'] }} quote">Save note</button>
                            </form>
                        @endif
                    </div>
                </article>
            @empty
                <p class="dm-note">No quote found.</p>
            @endforelse
            <p class="dm-note">{{ $total }} quotes · page {{ $page }} of {{ $lastPage }}</p>
            @if ($lastPage > 1)<nav class="dm-chip-row" aria-label="Quote pages">
                @if ($page > 1)<a class="dm-chip" rel="prev" aria-label="Previous page, page {{ $page - 1 }} of {{ $lastPage }}" href="{{ request()->fullUrlWithQuery(['page' => $page - 1]) }}">← Prev</a>@endif
                @if ($page < $lastPage)<a class="dm-chip" rel="next" aria-label="Next page, page {{ $page + 1 }} of {{ $lastPage }}" href="{{ request()->fullUrlWithQuery(['page' => $page + 1]) }}">Next →</a>@endif
            </nav>@endif
        </section>

        <section class="dm-card" aria-label="Contact messages">
            <h2>Contact messages</h2>
            @if ($contactTotal > count($contacts))<p class="dm-note">Showing {{ count($contacts) }} of {{ $contactTotal }}. New first. @if (! $showAllContacts)<a href="{{ request()->fullUrlWithQuery(['contacts' => 'all']) }}" aria-label="Show more contact messages">Show more</a>@else Old replied messages may not show here.@endif</p>@endif
            @forelse ($contacts as $contact)
                <article class="dm-row">
                    <div>
                        <strong>{{ $contact['company'] }}</strong>
                        <i class="dm-status-pill">{{ ucfirst($contact['status'] ?? 'new') }}</i>
                        <p class="dm-note">{{ $contact['subject'] ?? 'Message' }} · {{ $contact['country'] ?? '' }} · {{ $contact['when'] }} @if (! empty($contact['owner'])) · Owner: {{ $contact['owner'] }} @endif</p>
                        @if (! empty($contact['message']))
                            @if (mb_strlen($contact['message']) > 180)
                                <details><summary>Read full message</summary><p style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $contact['message'] }}</p></details>
                            @else
                                <p class="dm-clamp">{{ $contact['message'] }}</p>
                            @endif
                        @endif
                        <div class="dm-task-actions">
                            {{-- V118: mailto header injection bondho (?#&% encode). --}}
                            @if (($contact['can_edit'] ?? true) && ! empty($contact['phone']))<span class="dm-note">{{ $contact['phone'] }}</span>@endif
                            @if (($contact['can_edit'] ?? true) && ! empty($contact['email']))<span class="dm-note">{{ $contact['email'] }}</span>@endif
                            @if (($contact['can_edit'] ?? true) && $contact['email'])<a class="dm-btn" href="{{ \App\Support\Mailto::href($contact['email']) }}" aria-label="Email {{ $contact['company'] }}">Email</a>@endif
                            @if (($contact['can_edit'] ?? true) && ! empty($contact['tel']))<a class="dm-btn" href="tel:{{ $contact['tel'] }}" aria-label="Call {{ $contact['company'] }}">Call</a>@endif
                            @if (($contact['can_edit'] ?? true) && ! empty($contact['whatsapp']))<a class="dm-btn" href="https://wa.me/{{ $contact['whatsapp'] }}" target="_blank" rel="noopener" aria-label="WhatsApp {{ $contact['company'] }} (opens in new tab)">WhatsApp</a>@endif
                            @if ($contact['can_edit'] ?? true)
                            <form method="POST" action="{{ route('contacts.status', $contact['id']) }}" class="dm-chip-row" aria-label="Set message status for {{ $contact['company'] }}, one tap">
                                @csrf
                                <input type="hidden" name="expected_updated_at" value="{{ $contact['updated_at'] ?? '' }}">
                                @foreach (['new','read','replied'] as $status)
                                    {{-- V120: Replied ek tap e lock hoye jeto, Closed er moto confirm. --}}
                                    <button type="submit" name="status" value="{{ $status }}"
                                        class="dm-chip {{ $status === ($contact['status'] ?? 'new') ? 'dm-chip-on' : '' }}" aria-label="Set {{ $contact['company'] }} message status: {{ ucfirst($status) }}" aria-pressed="{{ $status === ($contact['status'] ?? 'new') ? 'true' : 'false' }}"
                                        @if ($status === 'replied' && ($contact['status'] ?? 'new') !== 'replied') onclick="return confirm('Mark replied? You cannot undo this.')" @endif>{{ ucfirst($status) }}</button>
                                @endforeach
                            </form>
                            @else
                            <p class="dm-note">{{ ($contact['status'] ?? '') === 'replied' ? 'Already replied — ask OM to reopen.' : 'Owner: '.($contact['owner'] ?? 'another Sales').' is handling this — ask owner/OM.' }}</p>
                            @endif
                        </div>
                    </div>
                </article>
            @empty
                <p class="dm-note">No message yet.</p>
            @endforelse
        </section>
    </div>
    <script>
        (function () {
            var templates = {
                thanks: function (name, product) {
                    return 'Hello ' + name + ', thank you for your interest in ' + product + ' from Desh Maya. We are checking and will reply soon.';
                },
                price: function (name, product, amount, currency) {
                    // V183: saved amount thakle tai bosbe;
                    // na thakle placeholder (link e jabe na).
                    var price = amount
                        ? (currency ? currency + ' ' : '')
                            + Number(amount).toLocaleString('en-US', {
                                minimumFractionDigits: 2,
                                maximumFractionDigits: 2 })
                        : '[add your price]';
                    return 'Hello ' + name + ', thank you for asking about ' + product + '. Our price is ' + price + '. Please tell us your quantity and destination port, and we will confirm packing and delivery time.';
                },
                followup: function (name, product) {
                    return 'Hello ' + name + ', a gentle follow-up on ' + product + '. Please let us know if you need any more detail from Desh Maya.';
                }
            };
            // V115: "[add your price]" thaka obosthay Email/
            // WhatsApp link e template bosbe na — ek tap e
            // placeholder buyer er kache chole jeto. Price
            // likhle (preview edit) tobei link update hobe.
            function applyReply(select, preview, email, wa) {
                var text = preview ? preview.value : '';
                var ready = text && text.indexOf('[add your price]') === -1;
                if (email) {
                    // V118: email segment e ?#&% encode —
                    // "a?bcc=..." mailto header inject korto.
                    var safeEmail = (select.dataset.email || '')
                        .replace(/[%?#&\s,;\/\"<>\\^`{|}]/g, function (c) {
                            return '%' + c.charCodeAt(0).toString(16)
                                .toUpperCase().padStart(2, '0');
                        });
                    email.href = ready && select.dataset.email
                        ? 'mailto:' + safeEmail
                            + '?subject=' + encodeURIComponent('Desh Maya quote reply')
                            + '&body=' + encodeURIComponent(text)
                        : (email.dataset.originalHref || email.href);
                }
                if (wa) {
                    wa.href = ready && select.dataset.whatsapp
                        ? 'https://wa.me/' + select.dataset.whatsapp
                            + '?text=' + encodeURIComponent(text)
                        : (wa.dataset.originalHref || wa.href);
                }
            }
            document.querySelectorAll('.dm-reply-template').forEach(function (select) {
                select.addEventListener('change', function () {
                    var row = select.closest('[data-quote-row]');
                    var preview = row ? row.querySelector('.dm-reply-preview') : null;
                    var email = row ? row.querySelector('.dm-reply-email') : null;
                    var wa = row ? row.querySelector('.dm-reply-wa') : null;
                    // V102: prothom change e asol link save
                    // rakho; template clear korle ager
                    // mailto/WhatsApp link fire asbe, purono
                    // template text theke jabe na.
                    if (email && !email.dataset.originalHref) {
                        email.dataset.originalHref = email.href;
                    }
                    if (wa && !wa.dataset.originalHref) {
                        wa.dataset.originalHref = wa.href;
                    }
                    var make = templates[select.value];
                    if (!make) {
                        if (preview) { preview.hidden = true; }
                        if (email && email.dataset.originalHref) {
                            email.href = email.dataset.originalHref;
                        }
                        if (wa && wa.dataset.originalHref) {
                            wa.href = wa.dataset.originalHref;
                        }
                        return;
                    }
                    var text = make(select.dataset.name || 'there', select.dataset.product || 'your product', select.dataset.amount, select.dataset.currency);
                    if (preview) { preview.value = text; preview.hidden = false; }
                    applyReply(select, preview, email, wa);
                    if (text.indexOf('[add your price]') > -1 && preview) {
                        preview.focus();
                        preview.setSelectionRange(
                            text.indexOf('[add your price]'),
                            text.indexOf('[add your price]') + 16);
                    }
                });
                var row2 = select.closest('[data-quote-row]');
                var preview2 = row2 ? row2.querySelector('.dm-reply-preview') : null;
                if (preview2) {
                    preview2.addEventListener('input', function () {
                        applyReply(select, preview2,
                            row2.querySelector('.dm-reply-email'),
                            row2.querySelector('.dm-reply-wa'));
                    });
                }
            });
        })();
    </script>
</x-filament-panels::page>
