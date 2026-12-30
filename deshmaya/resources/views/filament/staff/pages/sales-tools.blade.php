<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @if (session('sales_status'))<p class="dm-note" role="status">{{ session('sales_status') }}</p>@endif
        @if (session('sales_error'))<p class="dm-note dm-note-error" role="alert">{{ session('sales_error') }}</p>@endif

        @if ($newPriceNote)
            <p class="dm-note" role="status" style="border-left: 4px solid #d97706; padding-left: 8px">
                New price note: <strong>{{ $newPriceNote['product'] }}</strong> — {{ $newPriceNote['note'] }} ({{ $newPriceNote['when'] }})
            </p>
        @endif

        <section class="dm-card" aria-label="My target" style="border-left: 4px solid #0f766e">
            <h2>My target · {{ $target['month_label'] }}</h2>
            <p class="dm-note">Closed quotes assigned to you this month: <strong>{{ $target['closed'] }}</strong>
                @if ($target['target_quotes'] > 0) of {{ $target['target_quotes'] }} ({{ $target['percent_text'] ?? $target['percent'] }}%) @endif
                · Quoted now: {{ $target['quoted'] }}</p>
            {{-- V121: screen reader eo visible uncapped % — bar width capped thakbe. --}}
            <div style="height: 10px; border-radius: 999px; background: #e5e7eb; overflow: hidden" role="progressbar"
                aria-valuenow="{{ $target['percent_text'] ?? $target['percent'] }}" aria-valuemin="0" aria-valuemax="{{ max(100, $target['percent_text'] ?? $target['percent']) }}" aria-label="Target progress">
                <div style="height: 100%; width: {{ $target['percent'] }}%; background: #0f766e"></div>
            </div>
            <form method="POST" action="{{ route('sales-target.store') }}" class="dm-form dm-form-inline" style="margin-top: 8px">
                @csrf
                {{-- V120: form er month; month bodle gele server atke dibe. --}}
                <input type="hidden" name="month" value="{{ $target['month'] ?? '' }}">
                <label class="dm-note">Target closed quotes
                    <input name="target_quotes" type="text" inputmode="numeric" maxlength="12" required class="dm-input"
                        aria-label="Target closed quotes" value="{{ old('target_quotes', $target['target_quotes']) }}" style="max-width: 120px">
                </label>
                <button type="submit" class="dm-btn dm-btn-primary">Save target</button>
            </form>
            <p class="dm-note">Assign quotes to yourself on the Quotes page to count them here.</p>
        </section>

        <section class="dm-card" aria-label="My weekly report" style="border-left: 4px solid #0284c7">
            <h2>My last 7 days</h2>
            <div class="dm-pulse">
                <span><strong>{{ $weekly['tasks_done'] }}</strong> Tasks done</span>
                <span><strong>{{ $weekly['tasks_submitted'] }}</strong> Submitted</span>
                <span><strong>{{ $weekly['quotes_closed'] }}</strong> Quotes closed</span>
                <span><strong>{{ $weekly['quotes_new'] }}</strong> New my quotes</span>
                <span><strong>{{ $weekly['attendance_days'] }}</strong> Days present</span>
                <span><strong>{{ $weekly['updates'] }}</strong> Daily updates</span>
            </div>
        </section>

        <section class="dm-card" aria-label="My scorecard" style="border-left: 4px solid #7c3aed">
            <h2>My scorecard</h2>
            <div class="dm-pulse">
                <span><strong>{{ $scorecard['done_total'] }}</strong> Done total</span>
                <span><strong>{{ $scorecard['done_month'] }}</strong> Done this month</span>
                <span><strong>{{ $scorecard['on_time_label'] }}</strong> On time</span>
                <span><strong>{{ $scorecard['quality_label'] }}</strong> Quality</span>
                <span><strong>{{ $scorecard['waiting'] }}</strong> In review</span>
            </div>
        </section>

        <section class="dm-card" aria-label="Deadline calendar" style="border-left: 4px solid #db2777">
            <h2>Deadlines</h2>
            @if (($calendarTotal ?? 0) > ($calendarShown ?? 0))<p class="dm-note">Showing {{ $calendarShown ?? 0 }} of {{ $calendarTotal }} open tasks. Actionable first, then nearest deadline. @if (! ($showAllCalendar ?? false))<a href="{{ request()->fullUrlWithQuery(['calendar' => 'all']) }}" aria-label="Show more calendar tasks">Show more</a>@endif</p>@endif
            @forelse ($calendar as $label => $tasks)
                <p class="dm-note"><strong>{{ $label }}</strong></p>
                @foreach ($tasks as $task)
                    <article class="dm-row">
                        <div>
                            <strong>{{ $task['title'] }}</strong>
                            <i class="dm-status-pill">{{ $task['status'] }}</i>
                            <p class="dm-note">{{ $task['due'] ?? 'No deadline' }}</p>
                        </div>
                    </article>
                @endforeach
            @empty
                <p class="dm-note">No open task. New work will show here.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Products price and stock" style="border-left: 4px solid #65a30d">
            <h2>Products · price &amp; stock</h2>
            <p class="dm-note">Price is given per quote. Stock shows Unknown until a person sets it.</p>
            @forelse ($products as $product)
                <article class="dm-row">
                    <div>
                        <strong>{{ $product['name'] }}</strong>
                        <span class="dm-pill">{{ $product['price_label'] }}</span>
                        <span class="dm-pill {{ $product['stock_status'] === 'available' ? 'dm-pill-present' : (($product['stock_status'] === 'unknown' || ! ($product['stock_known'] ?? true)) ? '' : 'dm-pill-late') }}">Stock: {{ $product['stock_label'] }}</span>
                        @if ($product['category'])<p class="dm-note">{{ $product['category'] }}</p>@endif
                        @if ($product['price_note'])<p class="dm-note">Price note: {{ $product['price_note'] }}@if ($product['price_note_when'] ?? null) <small>({{ $product['price_note_when'] }}@if ($product['price_note_by'] ?? null) · {{ $product['price_note_by'] }}@endif)</small>@endif</p>@endif
                        @if (! empty($product['price_note_id']) && (($product['price_note_mine'] ?? false) || $isManager))
                            {{-- V107: list er baire pore geleo row theke delete (list er motoi route/permission). --}}
                            <form method="POST" action="{{ route('price-notes.delete', $product['price_note_id']) }}" style="display:inline">
                                @csrf
                                <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Delete price note for {{ $product['name'] }}" onclick="return confirm('Delete this price note?')">Delete price note</button>
                            </form>
                        @endif
                        @php $dmStockValue = old('_form') === 'stock_'.$product['id'] ? old('stock_status', $product['stock_status']) : $product['stock_status']; @endphp
                        <form method="POST" action="{{ route('products.stock-status', $product['id']) }}" class="dm-form dm-form-inline" style="margin-top: 6px">
                            @csrf
                            <input type="hidden" name="_form" value="stock_{{ $product['id'] }}">
                            <input type="hidden" name="expected_updated_at" value="{{ $product['updated_at'] ?? '' }}">
                            <select name="stock_status" class="dm-input" aria-label="Stock status for {{ $product['name'] }}">
                                {{-- V120: legacy stock token value te, label masked current. --}}
                                @if (! in_array($dmStockValue, ['unknown', 'available', 'low', 'out_of_stock'], true))<option value="{{ $dmStockValue }}" selected>{{ $product['stock_label'] }} (current)</option>@endif
                                @foreach (['unknown' => 'Unknown', 'available' => 'Available', 'low' => 'Low', 'out_of_stock' => 'Out of stock'] as $value => $label)
                                    <option value="{{ $value }}" @selected($dmStockValue === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="dm-btn" aria-label="Save stock for {{ $product['name'] }}">Save stock</button>
                        </form>
                    </div>
                </article>
            @empty
                <p class="dm-note">No product yet.</p>
            @endforelse
            @if ($productsTotal > count($products))<p class="dm-note">Showing {{ count($products) }} of {{ $productsTotal }} products. @if (! $showAllProducts)<a href="{{ request()->fullUrlWithQuery(['products' => 'all']) }}" aria-label="Show more products">Show more</a>@endif</p>@endif

            <h2 style="margin-top: 14px">Price notes</h2>
            <form method="POST" action="{{ route('price-notes.store') }}" class="dm-form dm-form-inline">
                @csrf
                <input type="hidden" name="_form" value="price">
                <select name="product_id" required class="dm-input" aria-label="Product for price note">
                    <option value="">Choose product…</option>
                    {{-- V112: select e sob product, list er 100 cap na. --}}
                    @foreach ($productOptions as $product)
                        <option value="{{ $product['id'] }}" @selected((string) old('product_id') === (string) $product['id'])>{{ $product['name'] }}</option>
                    @endforeach
                </select>
                <input name="note" required maxlength="1000" class="dm-input" placeholder="Price change note"
                    aria-label="Price change note" value="{{ old('_form') === 'price' ? old('note') : '' }}">
                <button type="submit" class="dm-btn dm-btn-primary">Add note</button>
            </form>
            @forelse ($priceNotes as $note)
                <div class="dm-note"><strong>{{ $note['product'] }}</strong> — {{ $note['note'] }}
                    @if ($note['by']) · {{ $note['by'] }}@endif · {{ $note['when'] }}
                    @if (($note['mine'] ?? false) || $isManager)
                        <form method="POST" action="{{ route('price-notes.delete', $note['id']) }}" style="display:inline">
                            @csrf
                            <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Delete price note for {{ $note['product'] }}" onclick="return confirm('Delete this price note?')">Delete</button>
                        </form>
                    @endif</div>
            @empty
                <p class="dm-note">No price note yet.</p>
            @endforelse
            @if ($priceNotesTotal > count($priceNotes))<p class="dm-note">Showing {{ count($priceNotes) }} of {{ $priceNotesTotal }} price notes. @if (! ($showAllNotes ?? false))<a href="{{ request()->fullUrlWithQuery(['notes' => 'all']) }}" aria-label="Show more price notes">Show more</a>@endif</p>@endif
        </section>

        <section class="dm-card" aria-label="Shipments" style="border-left: 4px solid #d97706">
            <h2>Shipments</h2>
            @if ($isManager)
                <form method="POST" action="{{ route('shipments.store') }}" class="dm-form dm-form-inline" aria-label="Add shipment" onsubmit="return this.status.value!=='delivered'||confirm('Delivered shipment cannot be changed later. Continue?')">
                    @csrf
                    <input type="hidden" name="_form" value="shipment">
                    <label class="dm-note">Product
                        <input name="product" required maxlength="180" class="dm-input" placeholder="Product name"
                            aria-label="Shipment product" value="{{ old('product') }}">
                    </label>
                    <label class="dm-note">Country
                        <input name="country" maxlength="100" class="dm-input" placeholder="Country"
                            aria-label="Shipment country" value="{{ old('country') }}">
                    </label>
                    <label class="dm-note">Status
                        <select name="status" class="dm-input" aria-label="Shipment status">
                            @foreach (['planned' => 'Planned', 'packing' => 'Packing', 'shipped' => 'Shipped', 'in_transit' => 'In transit', 'delivered' => 'Delivered', 'held' => 'Held'] as $value => $label)
                                {{-- V109: update form fail hole tar status/eta create form e boshto. --}}
                                <option value="{{ $value }}" @selected((old('_form') === 'shipment' ? old('status', 'planned') : 'planned') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="dm-note">ETA
                        <input type="date" name="eta" class="dm-input" aria-label="Shipment ETA" value="{{ old('_form') === 'shipment' ? old('eta') : '' }}">
                    </label>
                    <label class="dm-note">Note
                        <input name="note" maxlength="500" class="dm-input" placeholder="Short note (optional)"
                            aria-label="Shipment note" value="{{ old('_form') === 'shipment' ? old('note') : '' }}">
                    </label>
                    <button type="submit" class="dm-btn dm-btn-primary">Add shipment</button>
                </form>
            @endif
            @forelse ($shipments as $shipment)
                <article class="dm-row">
                    <div>
                        <strong>{{ $shipment['product'] }}</strong>
                        {{-- V119: held shipment o green dekhaito. --}}
                        <span class="dm-pill {{ ($shipment['status_raw'] ?? '') === 'held' ? 'dm-pill-late' : (($shipment['status_raw'] ?? '') === 'delivered' ? 'dm-pill-present' : '') }}">{{ $shipment['status'] }}</span>
                        <p class="dm-note">{{ $shipment['country'] ?? 'Country?' }}@if ($shipment['eta']) · ETA {{ $shipment['eta'] }}@endif @if ($shipment['arrival'] ?? null) · Arrival {{ $shipment['arrival'] }}@endif</p>
                        @if ($shipment['note'])<p class="dm-note">{{ $shipment['note'] }}</p>@endif
                        @if ($isManager)
                            {{-- V110: rejected edit hariye jeto — _form gate e sudhu ei row te old status/ETA fire. --}}
                            @php $dmOldShipment = old('_form') === 'shipment-'.$shipment['id']; @endphp
                            <form method="POST" action="{{ route('shipments.update', $shipment['id']) }}" class="dm-form dm-form-inline" aria-label="Update shipment {{ $shipment['product'] }}" onsubmit="return this.status.value!=='delivered'||@js(($shipment['status_raw'] ?? '')==='delivered')||confirm('Delivered shipment cannot be changed later. Continue?')">
                                @csrf
                                <input type="hidden" name="_form" value="shipment-{{ $shipment['id'] }}">
                                <input type="hidden" name="expected_updated_at" value="{{ $shipment['updated_at'] ?? '' }}">
                                <select name="status" class="dm-input" aria-label="Shipment status for {{ $shipment['product'] }}">
                                    @php $dmShipStatus = $dmOldShipment ? old('status') : $shipment['status_raw']; @endphp
                                    @if ($dmShipStatus && ! in_array($dmShipStatus, ['planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held'], true))<option value="{{ $dmShipStatus }}" selected>{{ $shipment['status'] }} (current)</option>@endif
                                    @foreach (['planned' => 'Planned', 'packing' => 'Packing', 'shipped' => 'Shipped', 'in_transit' => 'In transit', 'delivered' => 'Delivered', 'held' => 'Held'] as $value => $label)
                                        <option value="{{ $value }}" @selected(($dmOldShipment ? old('status') : $shipment['status_raw']) === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                <input type="date" name="eta" value="{{ $dmOldShipment ? old('eta') : $shipment['eta_raw'] }}" class="dm-input" aria-label="Shipment ETA for {{ $shipment['product'] }}">
                                <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Save shipment {{ $shipment['product'] }}">Save</button>
                            </form>
                        @endif
                    </div>
                </article>
            @empty
                <p class="dm-note">No shipment yet.</p>
            @endforelse
            @if ($shipmentsTotal > count($shipments))<p class="dm-note">Showing {{ count($shipments) }} of {{ $shipmentsTotal }} shipments. @if (! $showAllShipments)<a href="{{ request()->fullUrlWithQuery(['shipments' => 'all']) }}" aria-label="Show more shipments">Show more</a>@endif</p>@endif
        </section>

        <section class="dm-card" aria-label="Buyer greeting reminders" style="border-left: 4px solid #db2777">
            <h2>Buyer greetings</h2>
            @if (! empty($dueGreetings))
                <p class="dm-note"><strong>Due soon:</strong>
                    @foreach ($dueGreetings as $greeting){{ $greeting['name'] }} ({{ $greeting['date'] }})@if (! $loop->last), @endif @endforeach
                    @if (($dueGreetingsTotal ?? 0) > count($dueGreetings))<span class="dm-note">Showing {{ count($dueGreetings) }} of {{ $dueGreetingsTotal }} due soon.</span>@endif
                </p>
            @endif
            <form method="POST" action="{{ route('greeting-reminders.store') }}" class="dm-form dm-form-inline">
                @csrf
                <input type="hidden" name="_form" value="greeting">
                <input name="name" required maxlength="180" class="dm-input" placeholder="Buyer name"
                    aria-label="Buyer name" value="{{ old('name') }}">
                <input name="remind_on" type="date" required min="{{ now('Asia/Dhaka')->toDateString() }}" max="{{ now('Asia/Dhaka')->addYears(2)->toDateString() }}" class="dm-input" aria-label="Reminder date" value="{{ old('remind_on') }}">
                <select name="type" class="dm-input" aria-label="Greeting type">
                    @foreach (['greeting' => 'Greeting', 'birthday' => 'Birthday', 'eid' => 'Eid', 'new_year' => 'New year', 'festival' => 'Festival', 'other' => 'Other'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('type', 'greeting') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <input name="note" maxlength="500" class="dm-input" placeholder="Short note (optional)"
                    aria-label="Reminder note" value="{{ old('_form') === 'greeting' ? old('note') : '' }}">
                <button type="submit" class="dm-btn dm-btn-primary">Add reminder</button>
            </form>
            @forelse ($greetings as $greeting)
                <article class="dm-row">
                    <div>
                        <strong>{{ $greeting['name'] }}</strong>
                        <span class="dm-pill {{ $greeting['due_soon'] ? 'dm-pill-late' : '' }}">{{ $greeting['type'] }} · {{ $greeting['date'] }}</span>
                        @if ($greeting['note'])<p class="dm-note">{{ $greeting['note'] }}</p>@endif
                        <form method="POST" action="{{ route('greeting-reminders.delete', $greeting['id']) }}" style="margin-top: 6px">
                            @csrf
                            <button type="submit" class="dm-btn" aria-label="Delete reminder for {{ $greeting['name'] }}" onclick="return confirm('Delete this reminder?')">Delete</button>
                        </form>
                    </div>
                </article>
            @empty
                <p class="dm-note">No reminder yet. Add a buyer greeting date above.</p>
            @endforelse
            @if (($greetingsTotal ?? 0) > count($greetings))<p class="dm-note">Showing {{ count($greetings) }} of {{ $greetingsTotal }} reminders. @if (! ($showAllGreetings ?? false))<a href="{{ request()->fullUrlWithQuery(['greetings' => 'all']) }}" aria-label="Show more reminders">Show more</a>@endif</p>@endif
        </section>
    </div>
</x-filament-panels::page>
