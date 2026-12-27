<x-filament-panels::page>
    <div class="dm-home">
        <section class="dm-section" aria-label="Advances">
            <div class="dm-live-head"><h3>Advances · Money</h3>
                <span class="dm-pill dm-pill-gold">Outstanding {{ $outstandingTotal }}</span></div>
            @if (session('money_status'))<p class="dm-note">{{ session('money_status') }}</p>@endif
            @if (session('money_error'))<p class="dm-note dm-note-error">{{ session('money_error') }}</p>@endif
            @if (! $available)
                <div class="dm-empty">Advances are starting. They will appear once the database update runs.</div>
            @else
                @if ($isManager)
                    <form method="POST" action="{{ url('/salary/advances') }}" class="dm-form-grid">
                        @csrf
                        <select name="user_id" required>@foreach ($staff as $person)<option value="{{ $person['id'] }}">{{ $person['name'] }}</option>@endforeach</select>
                        <input name="amount" type="number" step="0.01" min="0.01" required placeholder="Amount BDT">
                        <input name="reason" required placeholder="Reason">
                        <button type="submit" class="dm-btn dm-btn-primary">Give advance</button>
                    </form>
                    <p class="dm-note">Advance auto-adjusts from next payroll release.</p>
                @endif
                @if (empty($rows))
                    <div class="dm-empty">No advances.</div>
                @else
                    <div class="dm-table-wrap"><table class="dm-table">
                        <thead><tr><th>Person</th><th>Amount</th><th>Adjusted</th><th>Outstanding</th><th>Status</th><th>Reason</th><th>Given</th></tr></thead>
                        <tbody>@foreach ($rows as $row)<tr><td><strong>{{ $row['name'] }}</strong></td><td class="dm-num">{{ $row['amount'] }}</td><td class="dm-num">{{ $row['adjusted'] }}</td><td class="dm-num">{{ $row['outstanding'] }}</td><td><span class="dm-pill">{{ $row['status'] }}</span></td><td>{{ $row['reason'] }}</td><td>{{ $row['given'] }}</td></tr>@endforeach</tbody>
                    </table></div>
                @endif
            @endif
        </section>
    </div>
</x-filament-panels::page>
