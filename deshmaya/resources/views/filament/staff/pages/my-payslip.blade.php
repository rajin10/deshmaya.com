<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        <p class="dm-note">Only your payslip. Private.</p>
        @if (($payslipsTotal ?? 0) > count($payslips))<p class="dm-note">Showing latest {{ count($payslips) }} of {{ $payslipsTotal }} payslips. @if (! ($showAllPayslips ?? false))<a href="{{ request()->fullUrlWithQuery(['payslips' => 'all']) }}" aria-label="Show more payslips">Show more</a>@endif</p>@endif
        @forelse ($payslips as $slip)
            <section class="dm-card" aria-label="Payslip {{ $slip['month'] }}" style="border-left: 4px solid {{ ($slip['status_key'] ?? '') === 'released' ? '#145a32' : '#d97706' }}">
                <h2>{{ $slip['month'] ?? 'Payslip' }} <span class="dm-pill {{ ($slip['status_key'] ?? '') === 'released' ? 'dm-pill-present' : '' }}">{{ $slip['status'] }}</span></h2>
                <p class="dm-note">{{ $slip['paid_label'] ?? '' }}</p>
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
