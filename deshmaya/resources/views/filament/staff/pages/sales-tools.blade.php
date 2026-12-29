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
                @if ($target['target_quotes'] > 0) of {{ $target['target_quotes'] }} ({{ $target['percent'] }}%) @endif
                · Quoted now: {{ $target['quoted'] }}</p>
            <div style="height: 10px; border-radius: 999px; background: #e5e7eb; overflow: hidden" role="progressbar"
                aria-valuenow="{{ $target['percent'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Target progress">
                <div style="height: 100%; width: {{ $target['percent'] }}%; background: #0f766e"></div>
            </div>
            <form method="POST" action="{{ route('sales-target.store') }}" class="dm-form dm-form-inline" style="margin-top: 8px">
                @csrf
                <label class="dm-note">Target closed quotes
                    <input name="target_quotes" type="number" inputmode="numeric" min="0" max="10000" required class="dm-input"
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
                        <span class="dm-pill {{ $product['stock_status'] === 'available' ? 'dm-pill-present' : ($product['stock_status'] === 'unknown' ? '' : 'dm-pill-late') }}">Stock: {{ $product['stock_label'] }}</span>
                        @if ($product['category'])<p class="dm-note">{{ $product['category'] }}</p>@endif
                        @if ($product['price_note'])<p class="dm-note">Price note: {{ $product['price_note'] }}</p>@endif
                        <form method="POST" action="{{ route('products.stock-status', $product['id']) }}" class="dm-form dm-form-inline" style="margin-top: 6px">
                            @csrf
                            <select name="stock_status" class="dm-input" aria-label="Stock status for {{ $product['name'] }}">
                                @foreach (['unknown' => 'Unknown', 'available' => 'Available', 'low' => 'Low', 'out_of_stock' => 'Out of stock'] as $value => $label)
                                    <option value="{{ $value }}" @selected($product['stock_status'] === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="dm-btn" aria-label="Save stock for {{ $product['name'] }}">Save stock</button>
                        </form>
                    </div>
                </article>
            @empty
                <p class="dm-note">No product yet.</p>
            @endforelse

            <h2 style="margin-top: 14px">Price notes</h2>
            <form method="POST" action="{{ route('price-notes.store') }}" class="dm-form dm-form-inline">
                @csrf
                <select name="product_id" required class="dm-input" aria-label="Product for price note">
                    <option value="">Choose product…</option>
                    @foreach ($products as $product)
                        <option value="{{ $product['id'] }}" @selected((string) old('product_id') === (string) $product['id'])>{{ $product['name'] }}</option>
                    @endforeach
                </select>
                <input name="note" required maxlength="1000" class="dm-input" placeholder="Price change note"
                    aria-label="Price change note" value="{{ old('note') }}">
                <button type="submit" class="dm-btn dm-btn-primary">Add note</button>
            </form>
            @forelse ($priceNotes as $note)
                <p class="dm-note"><strong>{{ $note['product'] }}</strong> — {{ $note['note'] }}
                    @if ($note['by']) · {{ $note['by'] }}@endif · {{ $note['when'] }}</p>
            @empty
                <p class="dm-note">No price note yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Shipments" style="border-left: 4px solid #d97706">
            <h2>Shipments</h2>
            @if ($isManager)
                <form method="POST" action="{{ route('shipments.store') }}" class="dm-form dm-form-inline" aria-label="Add shipment">
                    @csrf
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
                                <option value="{{ $value }}" @selected(old('status', 'planned') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="dm-note">ETA
                        <input type="date" name="eta" class="dm-input" aria-label="Shipment ETA" value="{{ old('eta') }}">
                    </label>
                    <label class="dm-note">Note
                        <input name="note" maxlength="500" class="dm-input" placeholder="Short note (optional)"
                            aria-label="Shipment note" value="{{ old('note') }}">
                    </label>
                    <button type="submit" class="dm-btn dm-btn-primary">Add shipment</button>
                </form>
            @endif
            @forelse ($shipments as $shipment)
                <article class="dm-row">
                    <div>
                        <strong>{{ $shipment['product'] }}</strong>
                        <span class="dm-pill dm-pill-present">{{ $shipment['status'] }}</span>
                        <p class="dm-note">{{ $shipment['country'] ?? 'Country?' }}@if ($shipment['eta']) · ETA {{ $shipment['eta'] }}@endif</p>
                        @if ($shipment['note'])<p class="dm-note">{{ $shipment['note'] }}</p>@endif
                        @if ($isManager)
                            <form method="POST" action="{{ route('shipments.update', $shipment['id']) }}" class="dm-form dm-form-inline" aria-label="Update shipment {{ $shipment['product'] }}">
                                @csrf
                                <select name="status" class="dm-input" aria-label="Shipment status for {{ $shipment['product'] }}">
                                    @foreach (['planned' => 'Planned', 'packing' => 'Packing', 'shipped' => 'Shipped', 'in_transit' => 'In transit', 'delivered' => 'Delivered', 'held' => 'Held'] as $value => $label)
                                        <option value="{{ $value }}" @selected($shipment['status_raw'] === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                <input type="date" name="eta" value="{{ $shipment['eta_raw'] }}" class="dm-input" aria-label="Shipment ETA for {{ $shipment['product'] }}">
                                <button type="submit" class="dm-btn dm-btn-ghost" aria-label="Save shipment {{ $shipment['product'] }}">Save</button>
                            </form>
                        @endif
                    </div>
                </article>
            @empty
                <p class="dm-note">No shipment yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Buyer greeting reminders" style="border-left: 4px solid #db2777">
            <h2>Buyer greetings</h2>
            @if (! empty($dueGreetings))
                <p class="dm-note"><strong>Due soon:</strong>
                    @foreach ($dueGreetings as $greeting){{ $greeting['name'] }} ({{ $greeting['date'] }})@if (! $loop->last), @endif @endforeach
                </p>
            @endif
            <form method="POST" action="{{ route('greeting-reminders.store') }}" class="dm-form dm-form-inline">
                @csrf
                <input name="name" required maxlength="180" class="dm-input" placeholder="Buyer name"
                    aria-label="Buyer name" value="{{ old('name') }}">
                <input name="remind_on" type="date" required min="{{ now('Asia/Dhaka')->toDateString() }}" class="dm-input" aria-label="Reminder date" value="{{ old('remind_on') }}">
                <select name="type" class="dm-input" aria-label="Greeting type">
                    @foreach (['greeting' => 'Greeting', 'birthday' => 'Birthday', 'eid' => 'Eid', 'new_year' => 'New year', 'festival' => 'Festival', 'other' => 'Other'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('type', 'greeting') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <input name="note" maxlength="500" class="dm-input" placeholder="Short note (optional)"
                    aria-label="Reminder note" value="{{ old('note') }}">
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
        </section>
    </div>
</x-filament-panels::page>
