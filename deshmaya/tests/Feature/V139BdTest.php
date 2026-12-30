<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class V139BdTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(StaffRole $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    public function test_v139_split_contact_blocked_in_shipment_quality_check_and_qa_review(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $om = $this->userWithRole(StaffRole::OperationManager);

        // Phone product+destination e bhag kore dileo save na.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango 01712', 'destination' => '345678 road',
            'status' => 'planned',
        ])->assertSessionHasErrors('note');
        $this->assertSame(0, Shipment::count());

        // Phone product+grade e bhag kore dileo QC save na.
        $this->post(route('export.quality-checks.store'), [
            'product' => 'Mango 01712', 'grade' => '345678',
            'decision' => 'pass',
        ])->assertSessionHasErrors('note');
        $this->assertSame(0, QualityCheck::count());

        // Phone defect+note e bhag kore dileo review na.
        $task = Task::create(['title' => 'V139 split task',
            'assigned_to' => $quality->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), [
            'decision' => 'rework', 'defect_reason' => 'Call 01712',
            'note' => '345678 please',
        ])->assertSessionHas('quality_error');
        $this->assertSame(0, QaReview::count());
        $this->assertSame('submitted', $task->fresh()->status);
    }

    public function test_v139_legacy_invalid_role_denied_not_500_and_not_assignable(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $legacy = User::factory()->create();
        DB::table('users')->where('id', $legacy->id)
            ->update(['role' => 'old_role']);

        // Legacy role actor: 500 na, shohoj error/403.
        $this->actingAs($legacy->fresh())->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Legacy note',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());
        $this->post(route('export.shipments.store'), [
            'product' => 'Mango', 'status' => 'planned',
        ])->assertForbidden();
        $this->assertSame(0, Shipment::count());

        // Legacy role user ke crafted POST eo task deya jabe na.
        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => 'V139 legacy task', 'assigned_to' => $legacy->id,
        ])->assertSessionHas('bd_error');
        $this->assertDatabaseMissing('tasks', ['title' => 'V139 legacy task']);
    }

    public function test_v139_quality_task_chart_legacy_status_casing(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $done = Task::create(['title' => 'V139 done task',
            'assigned_to' => $quality->id, 'assigned_by' => $quality->id,
            'status' => 'approved', 'priority' => 'normal']);
        $cancelled = Task::create(['title' => 'V139 cancelled task',
            'assigned_to' => $quality->id, 'assigned_by' => $quality->id,
            'status' => 'cancelled', 'priority' => 'normal']);
        DB::table('tasks')->where('id', $done->id)
            ->update(['status' => 'Approved']);
        DB::table('tasks')->where('id', $cancelled->id)
            ->update(['status' => 'Cancelled']);

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();

        $rows = collect($page->charts['tasks']['rows']);
        $this->assertFalse($page->charts['tasks']['demo']);
        $this->assertSame(1, $rows->firstWhere('label', 'Approved')['total']);
        $this->assertNull($rows->firstWhere('label', 'Other'));
    }

    public function test_v139_bd_note_draft_date_digits_do_not_clear_draft(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        // Event date er digit combined contact count theke bad —
        // na hole date + title e 1 digit ei draft muche jeto.
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertSee("f.name!=='date'", false);
    }
}
