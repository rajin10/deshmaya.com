<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\ContactMessage;
use App\Models\QaReview;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V164 BD/Quality: QA null stamp, re-add order, cross pools. */
class V164BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v164_qa_null_stamp_page_cannot_approve_resubmitted_proof(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Null Stamp');
        $worker = $this->staff(StaffRole::Social, 'Worker Null Stamp');

        // Page rendered when submitted_at was null ('none');
        // proof resubmitted since — unseen proof must not pass.
        $resubmitted = Task::create(['title' => 'V164 resubmitted proof',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal',
            'submitted_at' => now()]);
        $this->actingAs($om)
            ->post(route('tasks.qa-review', $resubmitted->id), [
                'decision' => 'approved',
                'expected_submitted_at' => 'none',
            ])->assertSessionHas('quality_error',
                'Proof changed since you opened it. Refresh and check the new proof first.');
        $this->assertSame('submitted', $resubmitted->fresh()->status);
        $this->assertSame(0, QaReview::count());

        // Legacy null-stamp proof itself still reviews fine.
        $legacy = Task::create(['title' => 'V164 legacy proof',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal',
            'submitted_at' => null]);
        $this->actingAs($om)
            ->post(route('tasks.qa-review', $legacy->id), [
                'decision' => 'approved',
                'expected_submitted_at' => 'none',
            ])->assertSessionHas('quality_status', 'Quality approved.');
        $this->assertSame('approved', $legacy->fresh()->status);
    }

    public function test_v164_note_readd_closes_open_twin_not_done_twin(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note Order');
        $done = BdNote::create(['type' => 'market',
            'title' => 'Sample sent to buyer', 'country' => 'Malaysia',
            'status' => 'done', 'created_by' => $bd->id]);
        $open = BdNote::create(['type' => 'market',
            'title' => 'Sample sent to buyer', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id]);

        // Re-add as done must close the open twin, not bounce
        // off the older done twin as "already saved".
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Sample sent to buyer',
            'country' => 'Malaysia', 'status' => 'done',
        ])->assertSessionHas('bd_status', 'Note updated.');
        $this->assertSame('done', $open->fresh()->status);
        $this->assertSame('done', $done->fresh()->status);
        $this->assertSame(2, BdNote::count());
    }

    public function test_v164_partner_readd_closes_active_twin_not_closed_twin(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Partner Order');
        $closed = BdPartner::create(['name' => 'Acme Foods',
            'country' => 'Malaysia', 'type' => 'importer',
            'status' => 'closed', 'created_by' => $bd->id]);
        $active = BdPartner::create(['name' => 'Acme Foods',
            'country' => 'Malaysia', 'type' => 'importer',
            'status' => 'lead', 'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme Foods', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'closed',
        ])->assertSessionHas('bd_status', 'Partner updated.');
        $this->assertSame('closed', $active->fresh()->status);
        $this->assertSame('closed', $closed->fresh()->status);
        $this->assertSame(2, BdPartner::count());
    }

    public function test_v164_bd_note_split_with_tick_note_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Tick Split');
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick Split');
        $shipment = Shipment::create(['product' => 'Mango',
            'destination' => 'Malaysia', 'status' => 'planned',
            'created_by' => $quality->id]);
        ShipmentCheck::create(['shipment_id' => $shipment->id,
            'kind' => 'step', 'item_key' => 'grading',
            'is_done' => true, 'note' => '01712',
            'done_by' => $quality->id]);

        // Second half in a BD note joins the tick note half.
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());
    }

    public function test_v164_shipment_split_with_contact_country_blocked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Contact Split');
        ContactMessage::create(['name' => 'Buyer',
            'company' => 'Split Co V164', 'country' => '01712',
            'email' => 'split164@example.com', 'subject' => 'Mango',
            'products' => 'Mango', 'message' => 'Hello',
            'status' => 'new']);

        // Second half as shipment destination joins the
        // contact country half on the BD page.
        $this->actingAs($quality)
            ->post(route('export.shipments.store'), [
                'product' => 'Mango', 'destination' => '345678',
                'status' => 'planned',
                'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            ])->assertSessionHas('quality_error');
        $this->assertSame(0, Shipment::count());
    }
}
