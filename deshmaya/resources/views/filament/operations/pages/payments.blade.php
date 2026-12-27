<x-filament-panels::page>
    <div class="dm-home">
        <section class="dm-section" aria-label="Payments">
            <div class="dm-live-head"><h3>Payments · Money</h3>
                <span class="dm-pill dm-pill-gold">Due {{ $totals['due_total'] ?? '0.00' }} ({{ $totals['due_count'] ?? 0 }})</span>
            </div>
            @if (session('money_status'))<p class="dm-note">{{ session('money_status') }}</p>@endif
            @if (session('money_error'))<p class="dm-note dm-note-error">{{ session('money_error') }}</p>@endif
            @if (! $available)
                <div class="dm-empty">Payments are starting. They will appear once the database update runs.</div>
            @else
                @if ($canPrepare)
                    <form method="POST" action="{{ url('/payments') }}" class="dm-form-grid">
                        @csrf
                        <select name="type" required><option value="supplier">Supplier</option><option value="buyer">Buyer</option><option value="expense">Expense</option><option value="salary">Salary</option><option value="other">Other</option></select>
                        <select name="direction" required><option value="out">Out (pay)</option><option value="in">In (receive)</option></select>
                        <input name="party_name" required placeholder="Party name">
                        <input name="amount" type="number" step="0.01" min="0.01" required placeholder="Amount BDT">
                        <select name="method"><option value="bank">Bank</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="cash">Cash</option><option value="other">Other</option></select>
                        <input name="due_at" type="date" aria-label="Due date">
                        <input name="reference" placeholder="Reference (optional)">
                        <button type="submit" class="dm-btn dm-btn-primary">Prepare payment</button>
                    </form>
                    <p class="dm-note">Accounts prepares. Only Operation Manager approves / releases / refunds (password confirm).</p>
                @endif
                @if (empty($rows))
                    <div class="dm-empty">No payments yet.</div>
                @else
                    <div class="dm-table-wrap"><table class="dm-table">
                        <thead><tr><th>Party</th><th>Type</th><th>Amount</th><th>Method</th><th>Due</th><th>Status</th>@if ($isManager)<th>Action</th>@endif</tr></thead>
                        <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td><strong>{{ $row['party'] }}</strong><small>by {{ $row['creator'] }}</small></td>
                                <td>{{ $row['type'] }} · {{ $row['direction'] }}</td>
                                <td class="dm-num">{{ $row['amount'] }}</td>
                                <td>{{ $row['method'] }}</td><td>{{ $row['due'] }}</td>
                                <td><span class="dm-pill">{{ $row['status'] }}</span></td>
                                @if ($isManager)
                                <td>
                                    <form method="POST" action="{{ url('/payments/'.$row['id'].'/transition') }}">
                                        @csrf
                                        <select name="action"><option value="approve">Approve</option><option value="release">Release</option><option value="hold">Hold</option><option value="refund">Refund</option><option value="cancel">Cancel</option></select>
                                        <input name="password" type="password" placeholder="Password (release/refund)" autocomplete="current-password">
                                        <button type="submit" class="dm-btn">Apply</button>
                                    </form>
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
