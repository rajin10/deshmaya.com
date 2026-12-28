<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @if (session('quote_status'))<p class="dm-note">{{ session('quote_status') }}</p>@endif
        @if (session('quote_error'))<p class="dm-note dm-note-error">{{ session('quote_error') }}</p>@endif

        <p class="dm-note">Last 30 days. Tap a status to update. Closed asks first.</p>
        <div class="dm-pulse">
            <span><strong>{{ $counts['new'] ?? 0 }}</strong> New</span>
            <span><strong>{{ $counts['reviewing'] ?? 0 }}</strong> Reviewing</span>
            <span><strong>{{ $counts['quoted'] ?? 0 }}</strong> Quoted</span>
            <span><strong>{{ $counts['closed'] ?? 0 }}</strong> Closed</span>
        </div>

        @if (! empty($dueFollowUps))
            <section class="dm-card" aria-label="Follow-up due" style="border-left: 4px solid #d97706">
                <h3>Follow-up due</h3>
                @foreach ($dueFollowUps as $due)
                    <article class="dm-row">
                        <div>
                            <strong>{{ $due['company'] }}</strong>
                            <span class="dm-pill {{ $due['overdue'] ? 'dm-pill-late' : 'dm-pill-present' }}">{{ $due['due_label'] }}</span>
                            <p class="dm-note">{{ $due['product'] ?? 'Product?' }}@if ($due['owner']) · Owner: {{ $due['owner'] }}@endif</p>
                        </div>
                    </article>
                @endforeach
            </section>
        @endif

        <section class="dm-card" aria-label="Quote requests">
            <h3>Buyer quotes</h3>
            <form method="GET" class="dm-form dm-form-inline" role="search">
                <input name="q" maxlength="120" value="{{ old('q', $search) }}" placeholder="Search company, product, country" class="dm-input" aria-label="Search quotes">
                <select name="status" class="dm-input" aria-label="Status">
                    <option value="">All status</option>
                    @foreach (['new','reviewing','quoted','closed'] as $st)
                        <option value="{{ $st }}" @selected($st === $statusFilter)>{{ ucfirst($st) }}</option>
                    @endforeach
                </select>
                <button type="submit" class="dm-btn">Search</button>
                @if ($search || $statusFilter)<a class="dm-btn" href="{{ url()->current() }}">Clear</a>@endif
            </form>
            @forelse ($quotes as $quote)
                <article class="dm-row" data-quote-row>
                    <div>
                        <strong>{{ $quote['company'] }}</strong>
                        <i class="dm-status-pill">{{ ucfirst($quote['status']) }}</i>
                        @if (! empty($quote['owner']))<span class="dm-pill dm-pill-present">Owner: {{ $quote['owner'] }}</span>@endif
                        <p class="dm-note">{{ $quote['product'] ?? 'Product?' }}@if ($quote['quantity']) · {{ $quote['quantity'] }}@endif
                            · {{ $quote['country'] ?? 'Country?' }} · {{ $quote['when'] }}</p>
                        @if ($quote['message'])<p class="dm-clamp">{{ $quote['message'] }}</p>@endif
                        @if (! empty($quote['note']))<p class="dm-note">Note: {{ $quote['note'] }}</p>@endif
                        @if (! empty($quote['amount']))<p class="dm-note">Amount: {{ $quote['currency'] }} {{ number_format((float) $quote['amount'], 2) }}</p>@endif
                        <div class="dm-task-actions">
                            @if ($quote['email'])<a class="dm-btn dm-reply-email" href="mailto:{{ $quote['email'] }}">Email</a>@endif
                            @if ($quote['phone'])<a class="dm-btn" href="tel:{{ $quote['phone'] }}">Call</a>@endif
                            @if ($quote['whatsapp'])<a class="dm-btn dm-reply-wa" href="https://wa.me/{{ $quote['whatsapp'] }}" target="_blank" rel="noopener">WhatsApp</a>@endif
                            <form method="POST" action="{{ route('quotes.status', $quote['id']) }}" class="dm-chip-row" aria-label="Set status, one tap">
                                @csrf
                                @foreach (['new','reviewing','quoted','closed'] as $status)
                                    <button type="submit" name="status" value="{{ $status }}"
                                        class="dm-chip {{ $status === $quote['status'] ? 'dm-chip-on' : '' }}" aria-pressed="{{ $status === $quote['status'] ? 'true' : 'false' }}"
                                        @if ($status === 'closed' && $quote['status'] !== 'closed') onclick="return confirm('Close this quote?')" @endif>{{ ucfirst($status) }}</button>
                                @endforeach
                            </form>
                        </div>
                        <div class="dm-form dm-form-inline" style="margin-top: 8px">
                            <label class="dm-note">Reply template
                                <select class="dm-input dm-reply-template" aria-label="Reply template"
                                    data-name="{{ $quote['name'] }}" data-product="{{ $quote['product'] ?? 'your product' }}"
                                    data-email="{{ $quote['email'] }}" data-whatsapp="{{ $quote['whatsapp'] }}">
                                    <option value="">Choose reply…</option>
                                    <option value="thanks">Thank you, checking</option>
                                    <option value="price">Price reply (add your price)</option>
                                    <option value="followup">Gentle follow-up</option>
                                </select>
                            </label>
                            <p class="dm-note dm-reply-preview" hidden></p>
                        </div>
                        @if (! empty($quote['has_sales_fields']))
                            @php $dmOldQuote = (int) session('quote_form_id', 0) === (int) $quote['id']; @endphp
                            <form method="POST" action="{{ route('quotes.assign', $quote['id']) }}" class="dm-form dm-form-inline" style="margin-top: 8px">
                                @csrf
                                <label class="dm-note">Owner
                                    <select name="assigned_to" class="dm-input" aria-label="Quote owner">
                                        <option value="">No owner</option>
                                        @foreach ($owners as $owner)
                                            <option value="{{ $owner['id'] }}" @selected((string) ($dmOldQuote ? old('assigned_to', $quote['owner_id']) : $quote['owner_id']) === (string) $owner['id'])>{{ $owner['name'] }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <button type="submit" class="dm-btn">Set owner</button>
                            </form>
                            <form method="POST" action="{{ route('quotes.details', $quote['id']) }}" class="dm-form dm-form-inline" style="margin-top: 8px">
                                @csrf
                                <input name="note" maxlength="2000" class="dm-input" placeholder="Short note" aria-label="Quote note"
                                    value="{{ $dmOldQuote ? old('note', $quote['note']) : $quote['note'] }}">
                                <input name="amount" type="number" step="0.01" min="0" class="dm-input" placeholder="Amount" aria-label="Quote amount"
                                    value="{{ $dmOldQuote ? old('amount', $quote['amount']) : $quote['amount'] }}" style="max-width: 130px">
                                <select name="currency" class="dm-input" aria-label="Currency" style="max-width: 100px">
                                    @foreach (['BDT', 'USD'] as $currency)
                                        <option value="{{ $currency }}" @selected(($dmOldQuote ? old('currency', $quote['currency']) : $quote['currency']) === $currency)>{{ $currency }}</option>
                                    @endforeach
                                </select>
                                <label class="dm-note">Follow-up
                                    <input name="follow_up_at" type="date" class="dm-input" aria-label="Follow-up date"
                                        value="{{ $dmOldQuote ? old('follow_up_at', $quote['follow_up_at']) : $quote['follow_up_at'] }}">
                                </label>
                                <button type="submit" class="dm-btn dm-btn-primary">Save note</button>
                            </form>
                        @endif
                    </div>
                </article>
            @empty
                <p class="dm-note">No quote found.</p>
            @endforelse
            <p class="dm-note">{{ $total }} quotes · page {{ $page }} of {{ $lastPage }}</p>
            @if ($lastPage > 1)<nav class="dm-chip-row" aria-label="Quote pages">
                @if ($page > 1)<a class="dm-chip" href="{{ request()->fullUrlWithQuery(['page' => $page - 1]) }}">← Prev</a>@endif
                @if ($page < $lastPage)<a class="dm-chip" href="{{ request()->fullUrlWithQuery(['page' => $page + 1]) }}">Next →</a>@endif
            </nav>@endif
        </section>

        <section class="dm-card" aria-label="Contact messages">
            <h3>Contact messages</h3>
            @forelse ($contacts as $contact)
                <article class="dm-row">
                    <div>
                        <strong>{{ $contact['company'] }}</strong>
                        <i class="dm-status-pill">{{ ucfirst($contact['status'] ?? 'new') }}</i>
                        <p class="dm-note">{{ $contact['subject'] ?? 'Message' }} · {{ $contact['country'] ?? '' }} · {{ $contact['when'] }}</p>
                        @if (! empty($contact['message']))<p class="dm-clamp">{{ $contact['message'] }}</p>@endif
                        <div class="dm-task-actions">
                            @if ($contact['email'])<a class="dm-btn" href="mailto:{{ $contact['email'] }}">Email</a>@endif
                            @if ($contact['phone'])<a class="dm-btn" href="tel:{{ $contact['phone'] }}">Call</a>@endif
                            @if (! empty($contact['whatsapp']))<a class="dm-btn" href="https://wa.me/{{ $contact['whatsapp'] }}" target="_blank" rel="noopener">WhatsApp</a>@endif
                            <form method="POST" action="{{ route('contacts.status', $contact['id']) }}" class="dm-chip-row" aria-label="Set message status, one tap">
                                @csrf
                                @foreach (['new','read','replied'] as $status)
                                    <button type="submit" name="status" value="{{ $status }}"
                                        class="dm-chip {{ $status === ($contact['status'] ?? 'new') ? 'dm-chip-on' : '' }}" aria-pressed="{{ $status === ($contact['status'] ?? 'new') ? 'true' : 'false' }}">{{ ucfirst($status) }}</button>
                                @endforeach
                            </form>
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
                price: function (name, product) {
                    return 'Hello ' + name + ', thank you for asking about ' + product + '. Our price is [add your price]. Please tell us your quantity and destination port, and we will confirm packing and delivery time.';
                },
                followup: function (name, product) {
                    return 'Hello ' + name + ', a gentle follow-up on ' + product + '. Please let us know if you need any more detail from Desh Maya.';
                }
            };
            document.querySelectorAll('.dm-reply-template').forEach(function (select) {
                select.addEventListener('change', function () {
                    var row = select.closest('[data-quote-row]');
                    var preview = row ? row.querySelector('.dm-reply-preview') : null;
                    var make = templates[select.value];
                    if (!make) { if (preview) { preview.hidden = true; } return; }
                    var text = make(select.dataset.name || 'there', select.dataset.product || 'your product');
                    if (preview) { preview.textContent = text; preview.hidden = false; }
                    var email = row ? row.querySelector('.dm-reply-email') : null;
                    if (email && select.dataset.email) {
                        email.href = 'mailto:' + select.dataset.email
                            + '?subject=' + encodeURIComponent('Desh Maya quote reply')
                            + '&body=' + encodeURIComponent(text);
                    }
                    var wa = row ? row.querySelector('.dm-reply-wa') : null;
                    if (wa && select.dataset.whatsapp) {
                        wa.href = 'https://wa.me/' + select.dataset.whatsapp
                            + '?text=' + encodeURIComponent(text);
                    }
                });
            });
        })();
    </script>
</x-filament-panels::page>
