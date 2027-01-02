<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\AuditLog;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use App\Services\QualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V146 BD/Quality: tick merge, whitespace twin, newest pin, self-QA, hold note, FTR, release audit. */
class V146BdTest extends TestCase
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
        return Shipment::create([
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $by->id, ...$extra,
        ]);
    }

    public function test_v146_tick_padded_duplicate_merges(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick V146');
        $shipment = $this->shipment($quality);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false,
        ]);
        $padded = ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => ' grading ', 'is_done' => false,
        ]);
        DB::table('shipment_checks')->where('id', $padded->id)
            ->update(['updated_at' => now()->addMinute()]);

        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment), [
                'kind' => 'step', 'item_key' => 'grading', 'is_done' => 1,
            ])->assertSessionHas('quality_status');
        $rows = ShipmentCheck::where('shipment_id', $shipment->id)->get();
        $this->assertCount(1, $rows);
        $this->assertTrue((bool) $rows[0]->is_done);
        $this->assertSame('grading', $rows[0]->item_key);
    }

    public function test_v146_whitespace_twin_write_paths(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Twin V146');
        $shipment = $this->shipment($quality);
        DB::table('shipments')->where('id', $shipment->id)->update([
            'product_name' => '   ', 'destination' => '   ',
        ]);

        // Duplicate: ek-i Papaya/Malaysia abar create hobe na.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Papaya', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
        ])->assertSessionHas('quality_error');
        $this->assertSame(1, Shipment::count());

        // QC blank product: shipment theke Papaya derive.
        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'decision' => 'pass',
        ])->assertSessionHas('quality_status');
        $this->assertSame('Papaya', QualityCheck::first()->product);

        // QC alada product: mismatch, hold bosbe na.
        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'product' => 'Banana',
            'decision' => 'hold', 'note' => 'Wrong fruit',
        ])->assertSessionHasErrors('product');
        $this->assertSame('packing', $shipment->fresh()->status);
    }

    public function test_v146_newest_bd_note_and_partner_pinned(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Pin V146');
        for ($i = 0; $i < 10; $i++) {
            BdNote::create([
                'type' => 'market', 'title' => "Old note {$i} V146",
                'status' => 'open', 'created_by' => $bd->id,
            ]);
        }
        $newNote = BdNote::create([
            'type' => 'market', 'title' => 'Newest note V146',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        for ($i = 0; $i < 50; $i++) {
            BdPartner::create([
                'name' => "Partner {$i} V146", 'country' => 'Malaysia',
                'type' => 'importer', 'status' => 'active',
                'created_by' => $bd->id,
            ]);
        }
        $newPartner = BdPartner::create([
            'name' => 'Newest partner V146', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'active', 'created_by' => $bd->id,
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertContains($newNote->id,
            array_column($page->notesByType['market'], 'id'));
        $this->assertCount(10, $page->notesByType['market']);
        $this->assertContains($newPartner->id,
            array_column($page->partners, 'id'));
        $this->assertCount(50, $page->partners);
    }

    public function test_v146_om_cannot_review_own_work(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Qa V146');
        $task = Task::create([
            'title' => 'Own work V146', 'assigned_to' => $om->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);

        try {
            app(QualityService::class)->review($om, $task, 'approved', 5);
            $this->fail('Self review should be blocked.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('own work', $e->getMessage());
        }
        $this->assertSame(0, QaReview::count());
        $this->assertSame('submitted', $task->fresh()->status);
    }

    public function test_v146_qc_hold_needs_reason_note(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Hold V146');
        $shipment = $this->shipment($quality);

        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'product' => 'Papaya',
            'decision' => 'hold',
        ])->assertSessionHasErrors('note');
        $this->assertSame('packing', $shipment->fresh()->status);
        $this->assertSame(0, QualityCheck::count());

        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'product' => 'Papaya',
            'decision' => 'hold', 'note' => 'Moisture high',
        ])->assertSessionHas('quality_status');
        $this->assertSame('held', $shipment->fresh()->status);
    }

    public function test_v146_ftr_null_created_at_and_unknown_decision(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Ftr V146');
        $worker = $this->staff(StaffRole::Social, 'Worker Ftr V146');
        $task = Task::create([
            'title' => 'FTR V146', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'approved',
            'priority' => 'normal',
        ]);
        $rework = QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $om->id,
            'decision' => 'rework', 'score' => 2,
        ]);
        DB::table('qa_reviews')->where('id', $rework->id)
            ->update(['created_at' => now()->subDay()]);
        $approved = QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $om->id,
            'decision' => 'approved', 'score' => 5,
        ]);
        DB::table('qa_reviews')->where('id', $approved->id)
            ->update(['created_at' => null]);

        $stats = app(QualityService::class)->statsFor($worker);
        $this->assertSame(0.0, $stats['first_time_right_percent']);
    }

    public function test_v146_hold_release_audit_and_planned_return(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Release V146');
        $shipment = $this->shipment($quality, ['status' => 'planned']);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        foreach ([1, 2] as $round) {
            $page->toggleHold($shipment->id, 'planned');
            $this->assertSame('held', $shipment->fresh()->status);
            $page->toggleHold($shipment->id, 'held');
            $this->assertSame('planned', $shipment->fresh()->status);
        }
        $this->assertSame(2, AuditLog::where(
            'action', 'shipment.quality_hold')->count());
        $this->assertSame(2, AuditLog::where(
            'action', 'shipment.quality_hold_released')->count());
    }
}
