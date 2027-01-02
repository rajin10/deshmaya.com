<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\QaReview;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V166 BD: country-alias twins, shipment alias, QA departed owner. */
class V166BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v166_partner_country_alias_readd_updates(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Alias V166');
        $partner = BdPartner::create(['name' => 'Acme Foods V166',
            'country' => 'UK', 'type' => 'importer',
            'status' => 'lead', 'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme Foods V166', 'country' => 'United Kingdom',
            'type' => 'importer', 'status' => 'talking',
        ])->assertSessionHas('bd_status', 'Partner updated.');
        $this->assertSame(1, BdPartner::count());
        $this->assertSame('talking', $partner->fresh()->status);
    }

    public function test_v166_note_country_alias_readd_not_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note Alias V166');
        BdNote::create(['type' => 'market',
            'title' => 'Fair demand V166', 'body' => 'Mango demand',
            'country' => 'England', 'status' => 'open',
            'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Fair demand V166',
            'body' => 'Mango demand', 'country' => 'United Kingdom',
            'status' => 'done',
        ])->assertSessionHas('bd_status', 'Note updated.');
        $this->assertSame(1, BdNote::count());
    }

    public function test_v166_shipment_destination_alias_duplicate(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Alias V166');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $payload = ['product' => 'Mango V166', 'status' => 'planned',
            'eta' => $eta, 'origin' => 'Dhaka', 'note' => 'First V166'];

        $this->actingAs($quality)->post(route('export.shipments.store'),
            $payload + ['destination' => 'UK'])
            ->assertSessionHas('quality_status');
        $this->assertSame(1, Shipment::count());

        $this->actingAs($quality)->post(route('export.shipments.store'),
            $payload + ['destination' => 'United Kingdom'])
            ->assertSessionHas('quality_error',
                'This shipment is already saved. Change ETA or destination for a new one.');
        $this->assertSame(1, Shipment::count());
    }

    public function test_v166_qa_rework_blocked_for_departed_owner(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM QA V166');
        $worker = $this->staff(StaffRole::Social, 'Worker QA V166');
        $task = Task::create(['title' => 'QA task V166',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $worker->delete();

        // Naam queue te thakbe (withTrashed), faka na.
        $this->assertSame('Worker QA V166', $task->fresh()->assignee?->name);

        // Rework chole jawa owner er kache fire jabe na.
        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), [
            'decision' => 'rework', 'defect_reason' => 'Fix packing V166',
        ])->assertSessionHas('quality_error',
            'Owner inactive. Reassign the task first, then send rework.');
        $this->assertSame('submitted', $task->fresh()->status);
        $this->assertSame(0, QaReview::count());

        // Approve ekhono cholbe.
        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved',
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, QaReview::count());
    }
}
