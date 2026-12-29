<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <section class="dm-section" aria-label="Advances">
            <div class="dm-live-head"><h2>Advances · Money</h2>
                @if ($isManager)<span class="dm-pill dm-pill-gold">Outstanding {{ $outstandingTotal }}</span>@endif</div>
            @if (session('money_status'))<p class="dm-note" role="status">{{ session('money_status') }}</p>@endif
            @if (session('money_error'))<p class="dm-note dm-note-error" role="alert">{{ session('money_error') }}</p>@endif
            @if (! $available)
                <div class="dm-empty">Advances will show after the next update.</div>
            @else
                @if ($isManager)
                    <form method="POST" action="{{ url('/salary/advances') }}" class="dm-form-grid" onsubmit="return confirm('Give this advance? It will cut from next salary.')">
                        @csrf
                        <select name="user_id" required aria-label="Person"><option value="">Select person…</option>@foreach ($staff as $person)<option value="{{ $person['id'] }}">{{ $person['name'] }}</option>@endforeach</select>
                        <input name="amount" type="number" inputmode="decimal" step="0.01" min="0.01" max="9999999999.99" required placeholder="Amount BDT" aria-label="Amount BDT" value="{{ old('amount') }}">
                        <input name="reason" required placeholder="Reason" maxlength="500" aria-label="Reason" value="{{ old('reason') }}">
                        <button type="submit" class="dm-btn dm-btn-primary">Give advance</button>
                    </form>
                    <p class="dm-note">Advance auto-adjusts from next payroll release.</p>
                @endif
                @if (empty($rows))
                    <div class="dm-empty">No advances.</div>
                @else
                    <div class="dm-table-wrap"><table class="dm-table"><caption class="dm-sr-only">Advances list</caption>
                        <thead><tr><th scope="col">Person</th><th scope="col">Amount</th><th scope="col">Adjusted</th><th scope="col">Outstanding</th><th scope="col">Status</th><th scope="col">Reason</th><th scope="col">Given</th>@if ($isManager)<th scope="col">Action</th>@endif</tr></thead>
                        <tbody>@foreach ($rows as $row)<tr><td data-label="Person"><strong>{{ $row['name'] }}</strong></td><td class="dm-num" data-label="Amount">{{ $row['amount'] }}</td><td class="dm-num" data-label="Adjusted">{{ $row['adjusted'] }}</td><td class="dm-num" data-label="Outstanding">{{ $row['outstanding'] }}</td><td data-label="Status"><span class="dm-pill">{{ $row['status'] }}</span></td><td data-label="Reason">{{ $row['reason'] }}</td><td data-label="Given">{{ $row['given'] }}</td>@if ($isManager)<td data-label="Action">@if ($row['can_act'])
<form method="POST" action="{{ route('salary.advances.transition', $row['id']) }}" class="dm-form-inline" onsubmit="return confirm('Save advance change?')">@csrf
<select name="action" class="dm-input" aria-label="Advance action for {{ $row['name'] }}" onchange="this.form.amount.required = this.value === 'adjust'"><option value="adjust">Adjust</option><option value="cancel">Cancel</option></select>
<input name="amount" type="number" inputmode="decimal" step="0.01" min="0.01" max="9999999999.99" required placeholder="Amount (adjust)" aria-label="Adjust amount for {{ $row['name'] }}" class="dm-input">
<input name="reason" required maxlength="500" placeholder="Reason" aria-label="Reason, advance of {{ $row['name'] }}" class="dm-input">
<button type="submit" class="dm-btn" aria-label="Save advance change for {{ $row['name'] }}">Save</button></form>@else — @endif</td>@endif</tr>@endforeach</tbody>
                    </table></div>
                @endif
            @endif
        </section>
    </div>
</x-filament-panels::page>
