<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <section class="dm-section" aria-label="Payments">
            <div class="dm-live-head"><h2>Payments · Money</h2>
                @if ($canPrepare)<span class="dm-pill dm-pill-gold">To pay {{ $totals['due_total'] ?? '0.00' }} ({{ $totals['due_count'] ?? 0 }}) · To receive {{ $totals['due_in_total'] ?? '0.00' }} ({{ $totals['due_in_count'] ?? 0 }})</span>@endif
            </div>
            @if (session('money_status'))<p class="dm-note" role="status">{{ session('money_status') }}</p>@endif
            @if (session('money_error'))<p class="dm-note dm-note-error" role="alert">{{ session('money_error') }}</p>@endif
            @if (! $available)
                <div class="dm-empty">Coming soon.</div>
            @else
                @if ($canPrepare)
                    <form method="POST" action="{{ url('/payments') }}" class="dm-form-grid">
                        @csrf
                        {{-- V109: _form gate + _idem double-submit guard; select old() restore. --}}
                        <input type="hidden" name="_form" value="create">
                        <input type="hidden" name="_idem" value="{{ old('_form') === 'create' && old('_idem') ? old('_idem') : \Illuminate\Support\Str::uuid() }}">
                        @php $dmOldCreate = old('_form') === 'create'; @endphp
                        <select name="type" required aria-label="Type">@foreach (['supplier' => 'Supplier', 'buyer' => 'Buyer', 'expense' => 'Expense', 'salary' => 'Salary', 'other' => 'Other'] as $dmValue => $dmLabel)<option value="{{ $dmValue }}" @selected($dmOldCreate && old('type') === $dmValue)>{{ $dmLabel }}</option>@endforeach</select>
                        <select name="direction" required aria-label="Direction"><option value="out" @selected($dmOldCreate && old('direction') === 'out')>Out (pay)</option><option value="in" @selected($dmOldCreate && old('direction') === 'in')>In (receive)</option></select>
                        <input name="party_name" required placeholder="Party name" maxlength="255" aria-label="Party name" value="{{ $dmOldCreate ? old('party_name') : '' }}">
                        <input name="amount" type="number" inputmode="decimal" step="0.01" min="0.01" max="9999999999.99" required placeholder="Amount BDT" aria-label="Amount BDT" value="{{ $dmOldCreate ? old('amount') : '' }}">
                        <select name="method" aria-label="Method">@foreach (['bank' => 'Bank', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'cash' => 'Cash', 'other' => 'Other'] as $dmValue => $dmLabel)<option value="{{ $dmValue }}" @selected($dmOldCreate && old('method') === $dmValue)>{{ $dmLabel }}</option>@endforeach</select>
                        <input name="due_at" type="date" aria-label="Due date" value="{{ $dmOldCreate ? old('due_at') : '' }}">
                        <input name="reference" placeholder="Reference (optional)" maxlength="255" autocomplete="off" autocapitalize="off" spellcheck="false" aria-label="Reference" value="{{ $dmOldCreate ? old('reference') : '' }}">
                        {{-- V181: backend note support kore (max 2000), form e field-i chilo na. --}}
                        <input name="note" placeholder="Note (optional)" maxlength="2000" aria-label="Note" value="{{ $dmOldCreate ? old('note') : '' }}">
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
                                <td data-label="Party"><strong>{{ $row['party'] }}</strong><small>by {{ $row['creator'] }}</small>@if (! empty($row['reference']))<small>Ref: {{ $row['reference'] }}</small>@endif@if (! empty($row['note']))<small>{{ $row['note'] }}</small>@endif</td>
                                <td data-label="Type">{{ ucfirst($row['type']) }} · {{ $row['direction'] === 'in' ? 'In' : 'Out' }}</td>
                                <td class="dm-num" data-label="Amount">{{ $row['amount'] }}</td>
                                <td data-label="Method">{{ ['bank' => 'Bank', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'cash' => 'Cash', 'other' => 'Other'][$row['method']] ?? ucfirst($row['method']) }}</td><td data-label="Due">{{ $row['due'] }}</td>
                                <td data-label="Status"><span class="dm-pill">{{ ucfirst($row['status']) }}</span></td>
                                @if ($isManager)
                                <td data-label="Action">
                                    @php $actions = match ($row['status']) { 'pending' => ['approve','release','hold','cancel'], 'approved' => ['release','hold','cancel'], 'held' => ['approve','release','cancel'], 'released' => ['refund'], default => [] }; @endphp
                                    @if ($actions)
                                    {{-- V124: receive (in) payment eo "to party" bolto. --}}
                                    <form method="POST" action="{{ url('/payments/'.$row['id'].'/transition') }}" onsubmit="return confirm(this.action_name.value + @js(' payment '.$row['amount'].($row['direction'] === 'in' ? ' from ' : ' to ').$row['party'].'?'))">
                                        @csrf
                                        {{-- V118: _form gate + action old() restore — error re-render e action chupchap prothom tay fire jeto (release er bodle approve). --}}
                                        <input type="hidden" name="_form" value="transition-{{ $row['id'] }}">
                                        @php $dmOldRow = old('_form') === 'transition-'.$row['id']; $dmAction = $dmOldRow && in_array(old('action'), $actions, true) ? old('action') : $actions[0]; @endphp
                                        <select name="action" aria-label="Action for payment {{ $row['amount'] }} to {{ $row['party'] }}" onchange="this.form.password.required = ['release','refund'].includes(this.value); this.form.reason.required = ['refund','cancel','hold'].includes(this.value); this.form.action_name.value = this.options[this.selectedIndex].text">
                                            @foreach ($actions as $a)<option value="{{ $a }}" @selected($a === $dmAction)>{{ ucfirst($a) }}</option>@endforeach
                                        </select>
                                        <input type="hidden" name="action_name" value="{{ ucfirst($dmAction) }}">
                                        {{-- V123: refund/cancel/hold e reason lagbei (audit) — age field-i chilo na. --}}
                                        <input name="reason" placeholder="Reason (refund/cancel/hold)" maxlength="500" @required(in_array($dmAction, ['refund', 'cancel', 'hold'], true)) aria-label="Reason (refund/cancel/hold), payment {{ $row['amount'] }} to {{ $row['party'] }}" value="{{ $dmOldRow ? old('reason') : '' }}">
                                        <input name="password" type="password" placeholder="Password (release/refund)" autocomplete="current-password" @required(in_array($dmAction, ['release', 'refund'], true)) aria-label="Password (release/refund), payment {{ $row['amount'] }} to {{ $row['party'] }}">
                                        <button type="submit" class="dm-btn" aria-label="Apply action, payment {{ $row['amount'] }} to {{ $row['party'] }}">Apply</button>
                                    </form>
                                    @else<span class="dm-note">Done</span>@endif
                                </td>
                                @endif
                            </tr>
                        @endforeach
                        </tbody></table></div>
                    <p class="dm-note">Showing {{ count($rows) }} of {{ $totalCount ?? count($rows) }} payments.@if (($totalCount ?? 0) > count($rows)) Newest and open payments first. @endif</p>
                @endif
            @endif
        </section>
    </div>
</x-filament-panels::page>
