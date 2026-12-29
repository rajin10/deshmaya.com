<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        <p class="dm-note">Only your payslip. Private.</p>
        @forelse ($payslips as $slip)
            <section class="dm-card" aria-label="Payslip {{ $slip['month'] }}" style="border-left: 4px solid #145a32">
                <h2>{{ $slip['month'] ?? 'Payslip' }} <span class="dm-pill dm-pill-present">{{ $slip['status'] }}</span></h2>
                <div class="dm-pulse">
                    <span><strong>{{ $slip['net'] }}</strong> Net (BDT)</span>
                    <span><strong>{{ $slip['basic'] }}</strong> Basic</span>
                    <span><strong>{{ $slip['allowances'] }}</strong> Allowance</span>
                    <span><strong>{{ $slip['overtime'] }}</strong> Overtime</span>
                </div>
                <p class="dm-note">Bonus {{ $slip['bonus'] }} · Deduction {{ $slip['deductions'] }} · Advance adjusted {{ $slip['advance'] }}</p>
                @if ($slip['note'])<p class="dm-note">{{ $slip['note'] }}</p>@endif
            </section>
        @empty
            <div class="dm-empty">No payslip yet. It will show here after approval.</div>
        @endforelse
    </div>
</x-filament-panels::page>
