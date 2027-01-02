<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\QaReview;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Services\QualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V149 BD/Quality: delivered twin, FTR first-known, buyer-type future, double-submit edit, fragment oracle. */
class V149BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Buyer Co V149',
            'email' => 'buyer149@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'status' => 'new',
        ], $extra));
    }

    public function test_v149_delivered_twin_does_not_block_repeat_consignment(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Twin V149');
        Shipment::create([
            'product' => 'Mango V149', 'product_name' => 'Mango V149',
            'destination' => 'United Kingdom', 'country' => 'United Kingdom',
            'origin' => 'Dhaka', 'status' => 'delivered',
            'created_by' => $quality->id,
        ]);

        // Delivered sesh — ek-i planned abar hobe.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango V149', 'destination' => 'United Kingdom',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_status');
        $this->assertSame(2, Shipment::count());

        // Second identical planned duplicate-i thakbe.
        $this->post(route('export.shipments.store'), [
            'product' => 'Mango V149', 'destination' => 'United Kingdom',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_error');
        $this->assertSame(2, Shipment::count());
    }

    public function test_v149_ftr_uses_first_known_decision(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker FTR V149');
        $om = $this->staff(StaffRole::OperationManager, 'Manager FTR V149');
        foreach (['approved', 'rework'] as $decision) {
            $task = Task::create([
                'title' => 'FTR '.$decision.' V149',
                'assigned_to' => $worker->id, 'assigned_by' => $om->id,
                'status' => 'submitted', 'priority' => 'normal',
            ]);
            QaReview::create([
                'task_id' => $task->id, 'reviewer_id' => $om->id,
                'decision' => 'legacy_unknown',
            ]);
            QaReview::create([
                'task_id' => $task->id, 'reviewer_id' => $om->id,
                'decision' => $decision,
            ]);
        }

        $stats = app(QualityService::class)->statsFor($worker);
        $this->assertSame(2, $stats['reviewed_tasks']);
        $this->assertSame(50.0, (float) $stats['first_time_right_percent']);
    }

    public function test_v149_buyer_type_filter_ignores_future_enquiry(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Buyer V149');
        $future = $this->quote(['buyer_type' => 'importer']);
        DB::table('quote_requests')->where('id', $future->id)
            ->update(['created_at' => now()->addDays(2)]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame([], $page->buyerTypes);

        DB::table('quote_requests')->where('id', $future->id)
            ->update(['created_at' => now()]);
        $pageTwo = new BdMarket;
        $pageTwo->mount();
        $this->assertContains('importer', $pageTwo->buyerTypes);
    }

    public function test_v149_shipment_edit_double_submit_already_saved(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Edit V149');
        $shipment = Shipment::create([
            'product' => 'Papaya V149', 'product_name' => 'Papaya V149',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $quality->id,
        ]);
        // Hash stamp — same-second ETA change o stale
        // dhora porbe (bare timestamp e porto na).
        $stamp = \App\Support\StaleStamp::make($shipment,
            \App\Support\StaleStamp::EXPORT_SHIPMENT);
        $eta = now('Asia/Dhaka')->addDays(10)->toDateString();
        $payload = ['eta' => $eta, 'expected_updated_at' => $stamp];

        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment), $payload)
            ->assertSessionHas('quality_status');
        $this->assertSame($eta, $shipment->fresh()->eta?->toDateString());

        // Double-click: ek-i payload + purono stamp — error
        // na, already saved.
        $this->post(route('export.shipments.update', $shipment), $payload)
            ->assertSessionHas('quality_status',
                'Shipment already saved — nothing changed.');

        // Stale stamp + alada value ekhono error.
        $this->post(route('export.shipments.update', $shipment), [
            'eta' => now('Asia/Dhaka')->addDays(12)->toDateString(),
            'expected_updated_at' => $stamp,
        ])->assertSessionHas('quality_error');
    }

    public function test_v149_country_fragment_filter_and_target_not_oracle(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Frag V149');
        $this->quote(['country' => '01712', 'product_name' => '345678']);
        $this->quote();

        $this->actingAs($bd)
            ->get('/business-development/market?country=01712')
            ->assertOk();
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(0, $page->latestTotal);
        $this->assertSame([], $page->latest);

        // Asol country filter ekhono kaj korbe.
        $this->get('/business-development/market?country=United%20Kingdom')
            ->assertOk();
        $pageTwo = new BdMarket;
        $pageTwo->mount();
        $this->assertSame(1, $pageTwo->latestTotal);

        // Fragment country target o hobe na.
        $this->post(route('bd.targets.store'), [
            'country' => '01712',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 5,
        ])->assertSessionHas('bd_error');
        $this->post(route('bd.targets.store'), [
            'country' => 'United Kingdom',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 5,
        ])->assertSessionHas('bd_status');
    }
}
