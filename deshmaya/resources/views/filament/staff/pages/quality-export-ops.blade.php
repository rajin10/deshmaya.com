<x-filament-panels::page>
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if (session('quality_status'))<p class="dm-note" role="status">{{ session('quality_status') }}</p>@endif

        <section class="dm-card" aria-label="Quality pulse" style="border-left: 4px solid #145a32">
            <h2>Quality pulse</h2>
            <div class="dm-pulse">
                <span><strong>{{ $pulse['held'] }}</strong> On hold</span>
                <span><strong>{{ $pulse['packing'] }}</strong> Packing</span>
                <span><strong>{{ $pulse['in_transit'] }}</strong> Shipped / in transit</span>
                <span><strong>{{ $pulse['qa_waiting'] }}</strong> Waiting QA</span>
                <span><strong>{{ $pulse['my_open'] }}</strong> My open tasks</span>
                <span><strong>{{ $pulse['products'] }}</strong> Products</span>
            </div>
            <p class="dm-note">Real numbers only. Hold a shipment here if quality is not ready — Operation Manager sees it at once.</p>
        </section>

        <section class="dm-card" aria-label="Shipment pipeline" style="border-left: 4px solid #65a30d">
            <h2>Shipment pipeline</h2>
            <div class="dm-pulse">
                @foreach ($pipeline as $stage)
                    <span><strong>{{ $stage['total'] }}</strong> {{ $stage['label'] }}</span>
                @endforeach
            </div>
        </section>

        <section class="dm-card" aria-label="Shipments" style="border-left: 4px solid #0f766e">
            <h2>Shipments</h2>
            @forelse ($shipments as $shipment)
                <p class="dm-note">
                    <strong>{{ $shipment['product'] }}</strong> · {{ $shipment['route'] }}
                    · {{ $shipment['status_label'] }} · ETA {{ $shipment['eta'] }}
                    @if ($shipment['note'])<br>{{ $shipment['note'] }}@endif
                </p>
                @if (in_array($shipment['status'], ['planned', 'packing', 'held'], true))
                <button type="button" wire:click="toggleHold({{ $shipment['id'] }})"
                    wire:confirm="{{ $shipment['status'] === 'held' ? 'Release quality hold for '.$shipment['product'].'?' : 'Put '.$shipment['product'].' on quality hold?' }}"
                    aria-label="{{ $shipment['status'] === 'held' ? 'Release hold' : 'Quality hold' }}: {{ $shipment['product'] }}"
                    class="dm-btn {{ $shipment['status'] === 'held' ? 'dm-btn-primary' : '' }}">
                    {{ $shipment['status'] === 'held' ? 'Release hold' : 'Quality hold' }}
                </button>
                @endif
            @empty
                <p class="dm-note">No shipment yet. Operation Manager creates shipments; they will show here for quality check.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Recent QA decisions" style="border-left: 4px solid #0284c7">
            <h2>Recent QA decisions</h2>
            @forelse ($qa as $review)
                <p class="dm-note"><strong>{{ $review['task'] }}</strong> — {{ $review['decision'] }}
                    @if ($review['score']) · {{ $review['score'] }}/5 @endif
                    · {{ $review['reviewer'] }} · {{ $review['when'] }}</p>
            @empty
                <p class="dm-note">No QA decision yet.</p>
            @endforelse
        </section>

        <section class="dm-card" aria-label="Export checklist" style="border-left: 4px solid #d97706">
            <h2>Export ready checklist</h2>
            <p class="dm-note">Grading done · Export carton labelled · Documents ready · Cold chain checked · Buyer informed</p>
            <p class="dm-note">Anything not ready? Put the shipment on quality hold and write the reason in your daily update.</p>
        </section>
    </div>
</x-filament-panels::page>
