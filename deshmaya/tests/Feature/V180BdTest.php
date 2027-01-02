<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V180 BD/Quality: filter show-all, QC/QA show more, note type edit. */
class V180BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v180_filter_keeps_show_all(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        foreach (['partners', 'notes', 'targets'] as $name) {
            $this->assertStringContainsString(
                'name="'.$name.'" value="all"', $blade);
        }
        $this->assertStringContainsString(
            'aria-label="Edit note type"', $blade);
    }

    public function test_v180_qc_qa_show_more(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V180');
        for ($i = 1; $i <= 11; $i++) {
            QualityCheck::create([
                'product' => 'QC V180 '.$i, 'decision' => 'pass',
                'checked_by' => $quality->id,
            ]);
            $task = Task::create([
                'title' => 'QA task V180 '.$i,
                'assigned_to' => $quality->id,
                'assigned_by' => $quality->id, 'status' => 'submitted',
                'priority' => 'normal',
            ]);
            QaReview::create([
                'task_id' => $task->id, 'reviewer_id' => $quality->id,
                'decision' => 'approved', 'score' => 5,
            ]);
        }

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertCount(10, $page->qualityChecks);
        $this->assertCount(10, $page->qa);
        $this->assertSame(11, $page->qualityChecksTotal);
        $this->assertSame(11, $page->qaTotal);

        request()->query->set('qc', 'all');
        request()->query->set('qa', 'all');
        $all = new QualityExportOps;
        $all->mount();
        $this->assertTrue($all->showAllQc);
        $this->assertTrue($all->showAllQa);
        $this->assertCount(11, $all->qualityChecks);
        $this->assertCount(11, $all->qa);
    }

    public function test_v180_note_type_edit(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Type V180');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Type note V180',
            'body' => 'Body V180', 'country' => 'Poland',
            'status' => 'open', 'created_by' => $bd->id,
        ]);

        $this->actingAs($bd)->post(route('bd.notes.update', $note->id), [
            'type' => 'competitor', 'title' => 'Type note V180',
            'body' => 'Body V180', 'country' => 'Poland',
            'expected_updated_at' => $note->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $this->assertSame('competitor', $note->fresh()->type);

        // Faka type = ager type thakbe, invalid type reject.
        $this->post(route('bd.notes.update', $note->id), [
            'type' => '', 'title' => 'Type note V180 edited',
            'body' => 'Body V180', 'country' => 'Poland',
        ])->assertSessionHas('bd_status');
        $this->assertSame('competitor', $note->fresh()->type);
        $this->post(route('bd.notes.update', $note->id), [
            'type' => 'bogus', 'title' => 'Type note V180 edited',
        ])->assertSessionHasErrors('type');
        $this->assertSame('competitor', $note->fresh()->type);
    }
}
