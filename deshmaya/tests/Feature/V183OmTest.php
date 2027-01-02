<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Approvals;
use App\Filament\Operations\Pages\DailyUpdates;
use App\Filament\Operations\Pages\TaskBoard;
use App\Models\ApprovalRequest;
use App\Models\DailyUpdate;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\DailyUpdateService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V183 OM: template cap notice, approval legacy labels, deleted reviewer. */
class V183OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v183_template_cap_total_and_notice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM V183');
        for ($i = 1; $i <= 101; $i++) {
            TaskTemplate::create([
                'name' => sprintf('SOP V183 %03d', $i),
                'brief' => 'Brief', 'is_active' => true,
            ]);
        }
        TaskTemplate::create([
            'name' => 'SOP V183 Off', 'brief' => 'Brief',
            'is_active' => false,
        ]);

        $this->actingAs($om);
        $page = new TaskBoard;
        $page->mount(app(TaskService::class));
        $this->assertSame(101, $page->templatesTotal);
        $this->assertCount(100, $page->templates);
        $this->assertNotContains('SOP V183 101',
            array_column($page->templates, 'name'));

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/task-board.blade.php'));
        $this->assertStringContainsString(
            'of {{ $templatesTotal }} SOP templates (A–Z)', $blade);
    }

    public function test_v183_approval_legacy_status_and_type_labels(): void
    {
        $worker = $this->staff(StaffRole::SalesManager, 'Worker V183');
        $approval = ApprovalRequest::create([
            'type' => 'price', 'title' => 'Price V183',
            'requester_id' => $worker->id, 'status' => 'pending',
        ]);
        DB::table('approval_requests')->where('id', $approval->id)
            ->update(['type' => ' Price ', 'status' => ' Pending ']);
        $leave = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => now('Asia/Dhaka')->toDateString(),
            'to_date' => now('Asia/Dhaka')->toDateString(),
            'reason' => 'Rest', 'status' => 'pending',
        ]);
        DB::table('leave_requests')->where('id', $leave->id)
            ->update(['type' => ' CASUAL ', 'status' => ' Approved ']);
        $overtime = OvertimeRequest::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => 60, 'reason' => 'Late work',
            'status' => 'pending',
        ]);
        DB::table('overtime_requests')->where('id', $overtime->id)
            ->update(['status' => ' Rejected ']);

        $this->actingAs($worker);
        $page = new Approvals;
        $page->mount(app(ApprovalService::class));
        $this->assertSame('pending', $page->own[0]['status']);
        $this->assertSame('price', $page->own[0]['type']);
        $this->assertSame('Price', $page->own[0]['type_label']);
        $this->assertSame('Casual', $page->ownLeave[0]['type']);
        $this->assertSame('approved', $page->ownLeave[0]['status']);
        $this->assertSame('rejected', $page->ownOvertime[0]['status']);
    }

    public function test_v183_deleted_reviewer_name_shows(): void
    {
        $worker = $this->staff(StaffRole::SalesManager, 'Worker Daily V183');
        $reviewer = $this->staff(
            StaffRole::OperationManager, 'Gone Reviewer V183');
        DailyUpdate::create([
            'user_id' => $worker->id,
            'work_date' => app(DailyUpdateService::class)->workDate(),
            'plan' => 'Plan', 'done' => 'Done', 'status' => 'approved',
            'reviewed_by' => $reviewer->id, 'review_note' => 'Good',
        ]);
        $reviewer->delete();

        $this->actingAs($worker);
        $page = new DailyUpdates;
        $page->mount(app(DailyUpdateService::class));
        $this->assertSame('Gone Reviewer V183 (deleted)',
            $page->today['reviewer']);
    }
}
