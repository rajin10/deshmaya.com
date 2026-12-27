<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ApprovalRequest;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\Task;
use App\Models\User;
use App\Services\ActionCentreService;
use App\Services\ApprovalService;
use App\Services\ConversationService;
use App\Services\DailyUpdateService;
use App\Services\QualityService;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Step 7: daily updates, quality, approvals, action centre. Written, not run locally. */
class DailyQualityApprovalActionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function staffUser(StaffRole $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function asset(): array
    {
        return [[
            'type' => 'source_link', 'title' => 'Source brief',
            'url' => 'https://example.com/brief', 'is_required' => true,
        ]];
    }

    protected function submittedTask(User $om, User $worker, string $title): Task
    {
        $tasks = app(TaskService::class);
        $task = $tasks->assign($om, [
            'title' => $title, 'assigned_to' => $worker->id,
        ], $this->asset(), ['Spelling checked', 'Proof attached']);
        $tasks->transition($worker, $task, 'accepted');
        $tasks->transition($worker, $task, 'in_progress');

        return $tasks->transition($worker, $task, 'submitted', [
            'proof_url' => 'https://example.com/proof',
        ]);
    }

    public function test_daily_update_autofill_submit_missing_and_review(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 22:00:00', 'Asia/Dhaka'));
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::ContentLead);
        $other = $this->staffUser(StaffRole::Creative);
        $updates = app(DailyUpdateService::class);

        $task = $this->submittedTask($om, $worker, 'Caption pack');
        app(QualityService::class)->review($om, $task, 'approved', 5);

        $auto = $updates->autoFill($worker);
        $this->assertStringContainsString('Caption pack', $auto['done']);
        $this->assertStringContainsString('Worked today:', $auto['done']);

        $update = $updates->submit($worker, ['tomorrow' => 'Buyer follow-up']);
        $this->assertSame('submitted', $update->status);
        $this->assertStringContainsString('Caption pack', $update->done);

        // After the 21:00 cut-off, only the non-submitter is missing.
        $missingIds = $updates->missingToday()->pluck('id')->all();
        $this->assertContains($other->id, $missingIds);
        $this->assertNotContains($worker->id, $missingIds);

        // Worker cannot review; OM correction needs a note, then approve.
        try {
            $updates->review($worker, $update, 'approved');
            $this->fail('Worker review should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Operation Manager', $e->getMessage());
        }

        try {
            $updates->review($om, $update, 'needs_correction');
            $this->fail('Correction without note should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('note', $e->getMessage());
        }

        $update = $updates->review($om, $update, 'needs_correction', 'Add tomorrow deadline');
        $this->assertSame('needs_correction', $update->status);

        $update = $updates->submit($worker, ['tomorrow' => 'Buyer follow-up by 11 AM']);
        $this->assertSame('submitted', $update->status);
        $update = $updates->review($om, $update, 'approved', 'Good update');
        $this->assertSame('approved', $update->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'daily_update.reviewed']);
    }

    public function test_quality_approve_rework_and_person_stats(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::Creative);
        $quality = app(QualityService::class);
        $tasks = app(TaskService::class);

        $first = $this->submittedTask($om, $worker, 'Carousel v1');
        $review = $quality->review($om, $first, 'rework', 2,
            ['Spelling checked' => true, 'Proof attached' => true],
            'Headline spelling wrong');
        $this->assertSame('rework', $review->decision);
        $this->assertSame('rework', $first->fresh()->status);

        $tasks->transition($worker, $first, 'accepted');
        $tasks->transition($worker, $first, 'in_progress');
        $tasks->transition($worker, $first, 'submitted', [
            'proof_url' => 'https://example.com/proof-v2',
        ]);
        $quality->review($om, $first->fresh(), 'approved', 4);
        $this->assertSame('approved', $first->fresh()->status);
        $this->assertNotNull($first->fresh()->completed_at);

        $second = $this->submittedTask($om, $worker, 'Reel cover');
        $quality->review($om, $second, 'approved', 5);

        $stats = $quality->statsFor($worker);
        $this->assertSame(2, $stats['reviewed_tasks']);
        $this->assertSame(1, $stats['rework_count']);
        // One of two tasks was right first time.
        $this->assertSame(50.0, $stats['first_time_right_percent']);
        $this->assertEqualsWithDelta(3.67, $stats['average_score'], 0.01);
        $this->assertDatabaseHas('audit_logs', ['action' => 'quality.reviewed']);

        // Worker cannot quality-review own submitted work.
        $third = $this->submittedTask($om, $worker, 'Story design');
        try {
            $quality->review($worker, $third, 'approved', 5);
            $this->fail('Worker QA should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Operation Manager', $e->getMessage());
        }
    }

    public function test_approval_om_only_decide_with_audit(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::SalesManager);
        $approvals = app(ApprovalService::class);

        $approval = $approvals->request($worker, 'price', 'Quote price for UK buyer',
            ['amount' => 1200, 'details' => '500kg green chilli']);
        $this->assertSame(1, $approvals->pendingCount());

        $this->actingAs($worker)
            ->postJson(route('approvals.decide', $approval->id), ['decision' => 'approved'])
            ->assertStatus(403);

        $this->actingAs($om)
            ->postJson(route('approvals.decide', $approval->id),
                ['decision' => 'approved', 'decision_note' => 'Price confirmed'])
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame($om->id, $approval->fresh()->decided_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'approval.decided']);

        // Already-decided requests cannot be decided again.
        try {
            $approvals->decide($om, $approval->fresh(), 'rejected');
            $this->fail('Second decision should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already been decided', $e->getMessage());
        }
    }

    public function test_leave_approval_marks_attendance_and_overtime_syncs(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::Social);
        $approvals = app(ApprovalService::class);

        $leave = $approvals->requestLeave($worker, [
            'type' => 'sick', 'from_date' => '2026-12-29',
            'to_date' => '2026-12-30', 'reason' => 'Fever',
        ]);
        $this->assertSame('pending', $leave->status);
        $this->assertSame(2, $leave->days());

        $approval = ApprovalRequest::where('type', 'leave')
            ->where('requester_id', $worker->id)->first();
        $this->assertNotNull($approval);

        $approvals->decide($om, $approval, 'approved', 'Get well soon');
        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame(2, AttendanceSession::where('user_id', $worker->id)
            ->where('status', AttendanceSession::LEAVE)->count());

        $overtime = $approvals->requestOvertime($worker, [
            'work_date' => '2026-12-28', 'minutes' => 90,
            'reason' => 'Shipment packing',
        ]);
        $overtime = $approvals->decideOvertime($om, $overtime, 'approved');
        $this->assertSame('approved', $overtime->status);
        $this->assertSame('approved', ApprovalRequest::where('type', 'overtime')
            ->where('requester_id', $worker->id)->value('status'));
    }

    public function test_action_centre_aggregates_real_items_and_counts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 22:00:00', 'Asia/Dhaka'));
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::ContentLead);
        $actions = app(ActionCentreService::class);

        app(ApprovalService::class)->request($worker, 'publish', 'Publish brand story');
        $this->submittedTask($om, $worker, 'Waiting QA caption');

        $overdue = app(TaskService::class)->assign($om, [
            'title' => 'Overdue buyer list', 'assigned_to' => $worker->id,
            'due_at' => now()->subHours(3),
        ], $this->asset());

        $direct = app(ConversationService::class)->directBetween($worker, $om);
        app(ConversationService::class)->send($worker, $direct,
            'Urgent: buyer waiting', [], urgent: true);

        $result = $actions->forUser($om);
        $counts = $result['counts'];

        $this->assertSame(1, $counts['approval'] ?? 0);
        $this->assertSame(1, $counts['quality'] ?? 0);
        $this->assertSame(1, $counts['overdue'] ?? 0);
        $this->assertSame(1, $counts['urgent_message'] ?? 0);
        // After cut-off both staff owe a daily update.
        $this->assertSame(2, $counts['missing_daily_update'] ?? 0);
        $this->assertGreaterThanOrEqual(6, $result['total']);
        $this->assertSame($result['total'], $result['items']->count());

        // Severity 1 items sort before lower severity.
        $severities = $result['items']->pluck('severity')->all();
        $sorted = $severities;
        sort($sorted);
        $this->assertSame($sorted, $severities);

        // Non-OM sees own actions, not the OM approval/QA decision queue.
        $own = $actions->forUser($worker);
        $this->assertSame(1, $own['counts']['overdue'] ?? 0);
        $this->assertArrayNotHasKey('quality', $own['counts']);
        $this->assertSame($overdue->id, Task::where('title', 'Overdue buyer list')->value('id'));
    }
}
