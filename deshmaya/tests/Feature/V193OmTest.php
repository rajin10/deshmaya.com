<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\Task;
use App\Models\User;
use App\Services\DailyUpdateService;
use App\Services\PayrollService;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V193 OM: QA viewer deadlock, deleted payslip, correction seconds, correction draft, asset note. */
class V193OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v193_viewer_owner_submitted_task_reassign_deadlock(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM V193');
        $worker = $this->staff(StaffRole::Creative, 'Worker V193');
        $new = $this->staff(StaffRole::Creative, 'New V193');
        $task = Task::create([
            'title' => 'Viewer deadlock V193', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'normal', 'submitted_at' => now(),
            'proof_type' => 'note', 'proof_note' => 'Done V193',
            'progress_percent' => 100,
        ]);
        // Submit er pore owner Viewer hole QA rework bole
        // "age reassign" — reassign o cholte hobe.
        $worker->forceFill(['role' => StaffRole::Viewer])->save();

        $result = app(TaskService::class)->reassign($om, $task, [
            'assigned_to' => $new->id,
        ]);
        $this->assertSame($new->id, $result->assigned_to);
        $this->assertSame('rework', $result->status);
        $this->assertNull($result->proof_note);
    }

    public function test_v193_deleted_employee_no_payslip(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Pay V193');
        $worker = $this->staff(StaffRole::SalesManager, 'Gone Pay V193');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);
        $worker->delete();

        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $this->assertNull($run->payslips->firstWhere('user_id', $worker->id));
    }

    public function test_v193_correction_keeps_check_in_seconds(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Att V193');
        $worker = $this->staff(StaffRole::Creative, 'Worker Att V193');
        $day = now('Asia/Dhaka')->subDay();
        while ($day->isFriday()) {
            $day->subDay();
        }
        $date = $day->toDateString();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $date,
            'check_in_at' => Carbon::parse($date.' 09:15:45', 'Asia/Dhaka')
                ->setTimezone(config('app.timezone', 'UTC')),
            'status' => 'late', 'late_minutes' => 15,
        ]);

        // Form minute precision pathay (09:15) — second
        // muche late present hoye jabe na.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $date,
            'check_in_at' => $date.'T09:15',
            'check_out_at' => $date.'T17:00',
            'reason' => 'Check-out fix V193',
        ])->assertSessionMissing('attendance_error');

        $fresh = $session->fresh();
        $this->assertSame('late', $fresh->status);
        $this->assertSame(45, (int) $fresh->check_in_at
            ->copy()->setTimezone('Asia/Dhaka')->format('s'));
    }

    public function test_v193_correction_draft_past_date_resubmit(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Daily V193');
        $staff = $this->staff(StaffRole::Creative, 'Staff Daily V193');
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $old = DailyUpdate::create([
            'user_id' => $staff->id, 'work_date' => $yesterday,
            'plan' => 'Plan V193', 'done' => 'Wrong V193',
            'status' => 'needs_correction',
            'reviewed_by' => $om->id, 'review_note' => 'Fix V193',
            'submitted_at' => now()->subDay(),
        ]);

        $service = app(DailyUpdateService::class);
        $service->submit($staff, [
            'plan' => 'Plan V193', 'done' => 'Draft fix V193',
        ], 'draft', $yesterday);
        $this->assertSame('draft', $old->fresh()->status);

        // Draft save er poreo correction resubmit cholbe.
        $service->submit($staff, [
            'plan' => 'Plan V193', 'done' => 'Fixed V193',
        ], 'submitted', $yesterday);
        $this->assertSame('submitted', $old->fresh()->status);
        $this->assertSame('Fixed V193', $old->fresh()->done);
    }

    public function test_v193_asset_note_alone_saved_on_task(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Asset V193');
        $worker = $this->staff(StaffRole::Creative, 'Worker Asset V193');

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Asset note task V193',
            'assigned_to' => $worker->id,
            'asset_note' => 'Use March sheet V193',
        ]);

        $task = Task::where('title', 'Asset note task V193')->first();
        $this->assertNotNull($task);
        $this->assertTrue($task->assets()
            ->where('note', 'Use March sheet V193')->exists());
    }
}
