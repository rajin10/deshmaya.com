<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\AuditLog;
use App\Models\BdNote;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V155 BD/Quality: twin keep, delivered OM correction, draft, QC hint, QA null, progress, gap scope. */
class V155BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function shipment(User $by, array $extra = []): Shipment
    {
        return Shipment::create(array_merge([
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $by->id,
        ], $extra));
    }

    public function test_v155_unchanged_displayed_twin_not_clobbered(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Twin V155');
        $eta = now('Asia/Dhaka')->addDays(10)->toDateString();
        $shipment = $this->shipment($quality, [
            'product' => 'Legacy Mango', 'product_name' => 'Mango Display',
            'destination' => 'Malaysia Display', 'country' => 'MY Legacy',
            'eta' => $eta,
        ]);
        $payload = [
            'product' => 'Mango Display',
            'destination' => 'Malaysia Display',
            'origin' => 'Dhaka', 'note' => '',
            'status' => 'packing', 'eta' => $eta,
        ];

        // No-op save: already saved, twin duitai thakbe, audit na.
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment), $payload)
            ->assertSessionHas('quality_status',
                'Shipment already saved — nothing changed.');
        $fresh = $shipment->fresh();
        $this->assertSame('Legacy Mango', $fresh->product);
        $this->assertSame('Mango Display', $fresh->product_name);
        $this->assertSame('Malaysia Display', $fresh->destination);
        $this->assertSame('MY Legacy', $fresh->country);
        $this->assertSame(0, AuditLog::where(
            'action', 'export.shipment_updated')->count());

        // ETA-only edit eo twin muchbe na, audit e product thakbe.
        $eta2 = now('Asia/Dhaka')->addDays(12)->toDateString();
        $this->post(route('export.shipments.update', $shipment),
            [...$payload, 'eta' => $eta2])
            ->assertSessionHas('quality_status', 'Shipment updated.');
        $fresh = $shipment->fresh();
        $this->assertSame('Legacy Mango', $fresh->product);
        $this->assertSame('MY Legacy', $fresh->country);
        $audit = AuditLog::where('action', 'export.shipment_updated')
            ->latest('id')->firstOrFail();
        $this->assertSame('Legacy Mango', $audit->before['product']);
        $this->assertSame('Legacy Mango', $audit->after['product']);

        // Asol bodol hole duita twin-i sync hobe.
        $this->post(route('export.shipments.update', $shipment), [
            ...$payload, 'eta' => $eta2,
            'product' => 'New Mango', 'destination' => 'Singapore',
        ])->assertSessionHas('quality_status', 'Shipment updated.');
        $fresh = $shipment->fresh();
        $this->assertSame('New Mango', $fresh->product);
        $this->assertSame('New Mango', $fresh->product_name);
        $this->assertSame('Singapore', $fresh->destination);
        $this->assertSame('Singapore', $fresh->country);

        // Destination faka, country display — unchanged save e
        // destination bhore jabe na.
        $legacy = $this->shipment($quality, [
            'product' => 'Banana', 'product_name' => 'Banana',
            'destination' => null, 'country' => 'Malaysia',
            'eta' => $eta,
        ]);
        $this->post(route('export.shipments.update', $legacy), [
            'product' => 'Banana', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'note' => '',
            'status' => 'packing', 'eta' => $eta,
        ])->assertSessionHas('quality_status',
            'Shipment already saved — nothing changed.');
        $this->assertNull($legacy->fresh()->destination);
        $this->assertSame('Malaysia', $legacy->fresh()->country);
    }

    public function test_v155_delivered_correction_om_admin_only(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Del V155');
        $om = $this->staff(StaffRole::OperationManager, 'OM Del V155');
        $eta = now('Asia/Dhaka')->subDays(2)->toDateString();
        $shipment = $this->shipment($quality, [
            'status' => 'delivered', 'eta' => $eta,
        ]);
        $payload = [
            'product' => 'Papaya Corrected', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'note' => 'Fixed name',
            'status' => 'delivered', 'eta' => $eta,
        ];

        // Quality parbe na, blade eo form na.
        $this->actingAs($quality)->get('/quality-export/quality-export-ops')
            ->assertOk()
            ->assertSee('Delivered — ask OM for correction.')
            ->assertDontSee('Save shipment');
        $this->post(route('export.shipments.update', $shipment), $payload)
            ->assertSessionHas('quality_error',
                'Delivered shipment cannot change. Ask OM if a correction is needed.');
        $this->assertSame('Papaya', $shipment->fresh()->product);

        // OM parbe, status delivered-i thakbe, audit before/after.
        $this->actingAs($om)->get('/quality-export/quality-export-ops')
            ->assertOk()
            ->assertSee('Delivered — OM correction only. Status stays delivered.')
            ->assertSee('Save shipment');
        $this->post(route('export.shipments.update', $shipment), $payload)
            ->assertSessionHas('quality_status', 'Shipment updated.');
        $fresh = $shipment->fresh();
        $this->assertSame('delivered', $fresh->status);
        $this->assertSame('Papaya Corrected', $fresh->product);
        $this->assertSame('Papaya Corrected', $fresh->product_name);
        $audit = AuditLog::where('action', 'export.shipment_updated')
            ->latest('id')->firstOrFail();
        $this->assertSame('Papaya', $audit->before['product']);
        $this->assertSame('Papaya Corrected', $audit->after['product']);
        $this->assertSame('delivered', $audit->after['status']);

        // OM o status ferot nite parbe na.
        $this->post(route('export.shipments.update', $shipment),
            [...$payload, 'status' => 'packing'])
            ->assertSessionHas('quality_error',
                'Delivered shipment status cannot change.');
        $this->assertSame('delivered', $shipment->fresh()->status);

        // Admin o correction parbe.
        $admin = $this->staff(StaffRole::QualityExport, 'Admin Del V155');
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin)->post(
            route('export.shipments.update', $shipment),
            [...$payload, 'note' => 'Admin fixed note'])
            ->assertSessionHas('quality_status', 'Shipment updated.');
        $this->assertSame('Admin fixed note', $shipment->fresh()->note);
        $this->assertSame('delivered', $shipment->fresh()->status);
    }

    public function test_v155_duplicate_note_clears_draft(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Draft V155');
        $payload = ['type' => 'market', 'title' => 'Fair note V155'];
        $this->actingAs($bd)->post(route('bd.notes.store'), $payload)
            ->assertSessionHas('bd_status')
            ->assertSessionHas('bd_note_saved', true);
        // Duplicate eo draft-clear flag — saved note fire asbe na.
        $this->post(route('bd.notes.store'), $payload)
            ->assertSessionHas('bd_error', 'This note is already saved.')
            ->assertSessionHas('bd_note_saved', true);
        $this->assertSame(1, BdNote::count());
    }

    public function test_v155_qc_mismatch_error_says_clear_product(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Qc V155');
        $shipment = $this->shipment($quality);

        $response = $this->actingAs($quality)->postJson(
            route('export.quality-checks.store'), [
                'shipment_id' => $shipment->id, 'product' => 'Banana',
                'decision' => 'pass',
            ])->assertStatus(422)->assertJsonValidationErrors('product');
        $this->assertStringContainsString(
            'Clear Product to use the linked shipment product',
            (string) $response->json('errors.product.0'));
        $this->assertSame(0, QualityCheck::count());

        // Masked linked product eo ek-i hint kaj korbe.
        $masked = $this->shipment($quality, [
            'product' => 'Mango 01712345678',
            'product_name' => 'Mango 01712345678',
        ]);
        $response = $this->postJson(route('export.quality-checks.store'), [
            'shipment_id' => $masked->id, 'product' => 'Banana',
            'decision' => 'pass',
        ])->assertStatus(422);
        $message = (string) $response->json('errors.product.0');
        $this->assertStringContainsString('Hidden', $message);
        $this->assertStringContainsString(
            'Clear Product to use the linked shipment product', $message);
        $this->assertStringNotContainsString('01712345678', $message);

        // Product faka korle linked product boshe save hobe.
        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'product' => '',
            'decision' => 'pass',
        ])->assertSessionHas('quality_status');
        $this->assertSame('Papaya', QualityCheck::firstOrFail()->product);
    }

    public function test_v155_qa_chart_includes_null_created_at(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Qa V155');
        $om = $this->staff(StaffRole::OperationManager, 'OM Qa V155');
        $task = Task::create([
            'title' => 'QA V155', 'assigned_to' => $quality->id,
            'assigned_by' => $om->id, 'status' => 'approved',
            'priority' => 'normal',
        ]);
        $mk = fn (string $decision, int $score, $at) => DB::table('qa_reviews')
            ->where('id', QaReview::create([
                'task_id' => $task->id, 'reviewer_id' => $om->id,
                'decision' => $decision, 'score' => $score,
            ])->id)->update(['created_at' => $at]);
        $mk('approved', 5, null);
        $mk('approved', 3, now()->subDay());
        $mk('rework', 1, now()->addDay());
        $mk('rework', 2, now()->subDays(40));

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $rows = collect($page->charts['qa']['rows'])->keyBy('label');
        $this->assertSame(2, $rows['Approved']['total']);
        $this->assertSame(0, $rows['Rework']['total']);
        $this->assertSame(4.0, $page->charts['qa']['avg_score']);
        $this->assertFalse($page->charts['qa']['demo']);
    }

    public function test_v155_export_progress_raw_counts_round_once(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Prog V155');
        $first = $this->shipment($quality);
        $this->shipment($quality, [
            'product' => 'Banana', 'product_name' => 'Banana',
        ]);
        ShipmentCheck::create([
            'shipment_id' => $first->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true,
            'done_by' => $quality->id, 'done_at' => now(),
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        // Raw 1/(2*6)=8.33 -> 8. Age (0+17)/2=8.5 -> 9 hoto.
        $this->assertSame(2, $page->exportProgress['active']);
        $this->assertSame(8, $page->exportProgress['steps_percent']);
        $this->assertSame(0, $page->exportProgress['documents_percent']);
    }

    public function test_v155_product_gap_scope_names_filters(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Gap V155');

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(
            'Scope: all countries · all sources · all buyer types · last 90 days.',
            $page->productGapScope);

        $this->get('/business-development/market?country=Malaysia'
            .'&source=quote&buyer_type=importer&days=30')
            ->assertOk()
            ->assertSee('Scope: Malaysia · quote only · Importer · last 30 days.');

        $from = now('Asia/Dhaka')->subDays(10)->toDateString();
        $to = now('Asia/Dhaka')->toDateString();
        $this->get('/business-development/market?source=contact'
            ."&from={$from}&to={$to}")
            ->assertOk()
            ->assertSee("Scope: all countries · message only · all buyer types · {$from} to {$to}.");
    }
}
