<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V157 BD/Quality: done-by keep, tick audit, QA own form, QC select cap, trashed actor. */
class V157BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function shipment(array $extra = []): Shipment
    {
        return Shipment::create(array_merge([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
        ], $extra));
    }

    public function test_v157_done_by_name_split_destination_not_clobbered(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Keep V157');
        $ticker = $this->staff(StaffRole::QualityExport, '01712');
        $shipment = $this->shipment([
            'destination' => '345678', 'country' => '345678',
        ]);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true,
            'done_by' => $ticker->id, 'done_at' => now(),
        ]);

        // Page destination Hidden + input faka dekhay; ETA-only
        // save e asol destination muche jabe na.
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment), [
                'product' => 'Mango', 'destination' => '',
                'origin' => 'Dhaka', 'status' => 'packing',
                'eta' => now('Asia/Dhaka')->addDays(9)->toDateString(),
            ])->assertSessionHas('quality_status');
        $this->assertSame('345678', $shipment->fresh()->destination);
        $this->assertSame('345678', $shipment->fresh()->country);
    }

    public function test_v157_tick_note_edit_audit_before_after(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick V157');
        $shipment = $this->shipment();
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'is_done' => 1, 'note' => 'dry V157',
            ])->assertSessionHas('quality_status');
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'step', 'item_key' => 'grading',
            'is_done' => 1, 'note' => 'wet V157',
        ])->assertSessionHas('quality_status');

        $audit = AuditLog::where('action', 'export.check_toggled')
            ->latest('id')->firstOrFail();
        $this->assertSame('dry V157', $audit->before['note']);
        $this->assertSame('wet V157', $audit->after['note']);
        $this->assertSame($quality->id, $audit->after['done_by']);
    }

    public function test_v157_qa_own_task_no_review_form(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Qa V157');
        $worker = $this->staff(StaffRole::QualityExport, 'Worker Qa V157');
        Task::create([
            'title' => 'Own QA V157', 'assigned_to' => $om->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        Task::create([
            'title' => 'Other QA V157', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);

        $this->actingAs($om);
        $page = new \App\Filament\Operations\Pages\QualityReview;
        $page->mount(app(\App\Services\QualityService::class));
        $own = collect($page->queue)->firstWhere('title', 'Own QA V157');
        $other = collect($page->queue)->firstWhere('title', 'Other QA V157');
        $this->assertFalse($own['can_review']);
        $this->assertTrue($other['can_review']);
    }

    public function test_v157_qc_shipment_options_beyond_display_cap(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Cap V157');
        $last = null;
        for ($i = 1; $i <= 101; $i++) {
            $last = $this->shipment([
                'product' => 'Mango '.$i, 'product_name' => 'Mango '.$i,
                'eta' => now('Asia/Dhaka')->addDays($i)->toDateString(),
            ]);
        }

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertCount(100, $page->shipments);
        $this->assertContains($last->id,
            array_column($page->qcShipmentOptions, 'id'));
        $this->assertCount(101, $page->qcShipmentOptions);
    }

    public function test_v157_trashed_quality_actor_name_kept(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Gone V157');
        $shipment = $this->shipment();
        $check = ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true,
            'done_by' => $quality->id, 'done_at' => now(),
        ]);
        $qc = QualityCheck::create([
            'shipment_id' => $shipment->id, 'product' => 'Mango',
            'decision' => 'pass', 'checked_by' => $quality->id,
        ]);
        $task = Task::create([
            'title' => 'QA Gone V157', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'approved',
            'priority' => 'normal',
        ]);
        $qa = QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $quality->id,
            'decision' => 'approved', 'score' => 5,
        ]);

        $quality->delete();
        $this->assertSame('Quality Gone V157', $check->fresh()->doneBy?->name);
        $this->assertSame('Quality Gone V157', $qc->fresh()->checkedBy?->name);
        $this->assertSame('Quality Gone V157', $qa->fresh()->reviewer?->name);
    }
}
