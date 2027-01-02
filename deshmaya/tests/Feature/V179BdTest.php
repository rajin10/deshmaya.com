<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\QualityCheck;
use App\Models\QaReview;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V179 BD/Quality: QC/QA history, calendar, target cross-row mask. */
class V179BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v179_qc_history_cross_row_hidden(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V179');
        QualityCheck::create([
            'product' => '01712', 'decision' => 'pass',
            'note' => 'First check V179', 'checked_by' => $quality->id,
        ]);
        QualityCheck::create([
            'product' => 'Mango V179', 'decision' => 'pass',
            'note' => '345678', 'checked_by' => $quality->id,
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $json = json_encode($page->qualityChecks);
        $this->assertStringNotContainsString('01712', $json);
        $this->assertStringNotContainsString('345678', $json);
        $this->assertStringNotContainsString('_raw', $json);
    }

    public function test_v179_qa_history_cross_row_hidden(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'QA V179');
        $reviewer = $this->staff(StaffRole::Creative, '345678');
        $task1 = Task::create([
            'title' => '01712', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        $task2 = Task::create([
            'title' => 'Normal task V179',
            'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        QaReview::create([
            'task_id' => $task1->id, 'reviewer_id' => $quality->id,
            'decision' => 'approved', 'score' => 5,
        ]);
        QaReview::create([
            'task_id' => $task2->id, 'reviewer_id' => $reviewer->id,
            'decision' => 'approved', 'score' => 4,
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $json = json_encode($page->qa);
        $this->assertStringNotContainsString('01712', $json);
        $this->assertStringNotContainsString('345678', $json);
        $this->assertStringNotContainsString('_raw', $json);
    }

    public function test_v179_calendar_and_target_cross_hidden(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD V179');
        BdPartner::create([
            'name' => 'Partner V179', 'country' => '01712',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Good buyer V179', 'created_by' => $bd->id,
        ]);
        BdNote::create([
            'type' => 'market', 'title' => '345678',
            'body' => 'Market body V179', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
            'event_date' => now('Asia/Dhaka')->addDays(7)->toDateString(),
        ]);
        // Target-target bhag contact.
        BdTarget::create([
            'country' => '01812',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 5, 'created_by' => $bd->id,
        ]);
        BdTarget::create([
            'country' => '987654',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 5, 'created_by' => $bd->id,
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $calendar = json_encode($page->calendar);
        $this->assertStringNotContainsString('345678', $calendar);
        $targets = json_encode($page->targets);
        $this->assertStringNotContainsString('01812', $targets);
        $this->assertStringNotContainsString('987654', $targets);
    }
}
