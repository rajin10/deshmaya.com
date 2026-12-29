<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <section class="dm-section" aria-label="Payments">
            <div class="dm-live-head"><h2>Payments · Money</h2>
                @if ($canPrepare)<span class="dm-pill dm-pill-gold">Due {{ $totals['due_total'] ?? '0.00' }} ({{ $totals['due_count'] ?? 0 }})</span>@endif
            </div>
            @if (session('money_status'))<p class="dm-note" role="status">{{ session('money_status') }}</p>@endif
            @if (session('money_error'))<p class="dm-note dm-note-error" role="alert">{{ session('money_error') }}</p>@endif
            @if (! $available)
                <div class="dm-empty">Coming soon.</div>
            @else
                @if ($canPrepare)
                    <form method="POST" action="{{ url('/payments') }}" class="dm-form-grid">
                        @csrf
                        <select name="type" required aria-label="Type"><option value="supplier">Supplier</option><option value="buyer">Buyer</option><option value="expense">Expense</option><option value="salary">Salary</option><option value="other">Other</option></select>
                        <select name="direction" required aria-label="Direction"><option value="out">Out (pay)</option><option value="in">In (receive)</option></select>
                        <input name="party_name" required placeholder="Party name" maxlength="255" aria-label="Party name" value="{{ old('party_name') }}">
                        <input name="amount" type="number" inputmode="decimal" step="0.01" min="0.01" max="9999999999.99" required placeholder="Amount BDT" aria-label="Amount BDT" value="{{ old('amount') }}">
                        <select name="method" aria-label="Method"><option value="bank">Bank</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="cash">Cash</option><option value="other">Other</option></select>
                        <input name="due_at" type="date" aria-label="Due date" value="{{ old('due_at') }}">
                        <input name="reference" placeholder="Reference (optional)" maxlength="255" autocomplete="off" autocapitalize="off" spellcheck="false" aria-label="Reference" value="{{ old('reference') }}">
                        <button type="submit" class="dm-btn dm-btn-primary">Prepare payment</button>
                    </form>
                    <p class="dm-note">Accounts prepares. Only Operation Manager approves / releases / refunds (password confirm).</p>
                @endif
                @if (empty($rows))
                    <div class="dm-empty">No payments yet.</div>
                @else
                    <div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">Payments list</caption>
                        <thead><tr><th scope="col">Party</th><th scope="col">Type</th><th scope="col">Amount</th><th scope="col">Method</th><th scope="col">Due</th><th scope="col">Status</th>@if ($isManager)<th scope="col">Action</th>@endif</tr></thead>
                        <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td data-label="Party"><strong>{{ $row['party'] }}</strong><small>by {{ $row['creator'] }}</small></td>
                                <td data-label="Type">{{ ucfirst($row['type']) }} · {{ $row['direction'] === 'in' ? 'In' : 'Out' }}</td>
                                <td class="dm-num" data-label="Amount">{{ $row['amount'] }}</td>
                                <td data-label="Method">{{ ucfirst($row['method']) }}</td><td data-label="Due">{{ $row['due'] }}</td>
                                <td data-label="Status"><span class="dm-pill">{{ $row['status'] }}</span></td>
                                @if ($isManager)
                                <td data-label="Action">
                                    @php $actions = match ($row['status']) { 'pending' => ['approve','release','hold','cancel'], 'approved' => ['release','hold','cancel'], 'held' => ['approve','release','cancel'], 'released' => ['refund'], default => [] }; @endphp
                                    @if ($actions)
                                    <form method="POST" action="{{ url('/payments/'.$row['id'].'/transition') }}" onsubmit="return confirm(this.action_name.value + @js(' payment '.$row['amount'].' to '.$row['party'].'?'))">
                                        @csrf
                                        <select name="action" aria-label="Action for payment {{ $row['amount'] }} to {{ $row['party'] }}" onchange="this.form.password.required = ['release','refund'].includes(this.value); this.form.action_name.value = this.options[this.selectedIndex].text">
                                            @foreach ($actions as $a)<option value="{{ $a }}">{{ ucfirst($a) }}</option>@endforeach
                                        </select>
                                        <input type="hidden" name="action_name" value="{{ ucfirst($actions[0]) }}">
                                        <input name="password" type="password" placeholder="Password (release/refund)" autocomplete="current-password" @required(in_array($actions[0], ['release', 'refund'], true)) aria-label="Password (release/refund), payment {{ $row['amount'] }} to {{ $row['party'] }}">
                                        <button type="submit" class="dm-btn" aria-label="Apply action, payment {{ $row['amount'] }} to {{ $row['party'] }}">Apply</button>
                                    </form>
                                    @else<span class="dm-note">Done</span>@endif
                                </td>
                                @endif
                            </tr>
                        @endforeach
                        </tbody></table></div>
                @endif
            @endif
        </section>
    </div>
</x-filament-panels::page>
