<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\LeaveRequest;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\DailyUpdateService;
use App\Services\ExportImportService;
use App\Services\PayrollService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V144 OM: correction row, payroll dedupe/advance, export/import, intake, write guards. */
class V144OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name = 'Staff V144'): User
    {
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create([
            'name' => $name, 'password' => $passwordHash,
        ]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v144_correction_absent_leave_with_time_no_row_created(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Att V144');
        $worker = $this->staff(StaffRole::Social, 'Worker Att V144');
        $other = $this->staff(StaffRole::Creative, 'Other Att V144');
        $date = now('Asia/Dhaka')->subDay()->toDateString();

        // Row nai + absent/leave/time-only: reject, khali row na.
        foreach ([[$worker, 'absent'], [$other, 'leave'], [$worker, null]] as [$person, $status]) {
            $payload = [
                'user_id' => $person->id, 'work_date' => $date,
                'check_in_at' => $date.'T09:00',
                'check_out_at' => $date.'T18:00',
                'reason' => 'Fix V144',
            ];
            if ($status !== null) {
                $payload['status'] = $status;
            }
            $this->actingAs($om)->post(route('attendance.correct'), $payload)
                ->assertSessionHas('attendance_error',
                    'Absent/leave cannot have check-in/out time. Clear the time or fix the status.');
        }
        $this->assertSame(0, AttendanceSession::count());

        // Present + time ager motoi hobe — over-block na.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $date,
            'check_in_at' => $date.'T09:00',
            'check_out_at' => $date.'T18:00',
            'status' => 'present', 'reason' => 'Forgot check-in V144',
        ])->assertSessionHas('attendance_status');
        $this->assertSame(1, AttendanceSession::count());
        $this->assertSame('present', AttendanceSession::first()->status);
    }

    public function test_v144_overlapping_unpaid_leave_counted_once(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Leave V144');
        $worker = $this->staff(StaffRole::Social, 'Worker Leave V144');
        $payroll = app(PayrollService::class);
        $basic = max(1, (int) config('dashboard.salary.working_days', 26)) * 1000;
        $payroll->saveStructure($om, $worker, [
            'basic' => $basic, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);

        // Ager month er prothom Monday-Tuesday, duita overlapping
        // approved unpaid leave — 2 din kata, 4 din na.
        $month = now('Asia/Dhaka')->subMonthNoOverflow();
        $monday = $month->copy()->startOfMonth();
        while ($monday->format('l') !== 'Monday') {
            $monday->addDay();
        }
        foreach (['First V144', 'Second V144'] as $reason) {
            LeaveRequest::create([
                'user_id' => $worker->id, 'type' => 'unpaid',
                'from_date' => $monday->toDateString(),
                'to_date' => $monday->copy()->addDay()->toDateString(),
                'reason' => $reason, 'status' => 'approved',
            ]);
        }

        $run = $payroll->generateRun($om, $month->format('Y-m'));
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertNotNull($payslip);
        $this->assertSame('2000.00', (string) $payslip->deductions);
        $this->assertSame(sprintf('%.2f', $basic - 2000), (string) $payslip->net);
    }

    public function test_v144_advance_null_given_at_deducts_and_releases(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Adv V144');
        $worker = $this->staff(StaffRole::Social, 'Worker Adv V144');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        $advance = $payroll->createAdvance($om, $worker, 4000, 'Emergency V144');
        // Legacy row: given_at nai, created_at ei month ei ache.
        DB::table('salary_advances')->where('id', $advance->id)
            ->update(['given_at' => null]);

        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertNotNull($payslip);
        $this->assertSame('4000.00', (string) $payslip->advance_adjusted);
        $this->assertSame('26000.00', (string) $payslip->net);

        $payroll->approveRun($om, $run->fresh());
        $payroll->releaseRun($om, $run->fresh(), 'secret-password');
        $fresh = $advance->fresh();
        $this->assertSame('adjusted', $fresh->status);
        $this->assertSame('4000.00', (string) $fresh->adjusted_amount);
    }

    public function test_v144_manager_export_hides_legacy_draft_own_keeps(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Export V144');
        $worker = $this->staff(StaffRole::Social, 'Worker Export V144');
        $other = $this->staff(StaffRole::Creative, 'Other Export V144');
        $today = now('Asia/Dhaka')->toDateString();
        $draft = DailyUpdate::create([
            'user_id' => $worker->id, 'work_date' => $today,
            'status' => 'draft', 'done' => 'SECRET LEGACY DRAFT V144',
        ]);
        DB::table('daily_updates')->where('id', $draft->id)
            ->update(['status' => ' Draft ']);
        DailyUpdate::create([
            'user_id' => $other->id, 'work_date' => $today,
            'status' => 'submitted', 'done' => 'Submitted export V144',
        ]);

        $exports = app(ExportImportService::class);
        [, $omRows] = $exports->dataset($om, 'daily_updates', $today, $today);
        $this->assertStringNotContainsString('SECRET LEGACY DRAFT V144',
            json_encode($omRows));
        $this->assertStringContainsString('Submitted export V144',
            json_encode($omRows));

        // Nijer export e nijer draft thakbe.
        [, $ownRows] = $exports->dataset($worker, 'daily_updates', $today, $today);
        $this->assertStringContainsString('SECRET LEGACY DRAFT V144',
            json_encode($ownRows));
    }

    public function test_v144_task_import_viewer_assignee_rejected_admin_ok(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Import V144');
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Import V144');
        $exports = app(ExportImportService::class);

        $dry = $exports->importDryRun($om, 'tasks', [[
            'title' => 'Viewer task V144',
            'assignee_email' => $viewer->email,
        ]]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('is not active staff',
            implode(' ', $dry['errors']));

        // Admin Viewer hole badha na.
        $viewer->forceFill(['is_admin' => true])->save();
        $dry = $exports->importDryRun($om, 'tasks', [[
            'title' => 'Admin viewer task V144',
            'assignee_email' => $viewer->email,
        ]]);
        $this->assertSame(1, $dry['ok']);
        $this->assertSame([], $dry['errors']);
    }

    public function test_v144_legacy_intake_status_counts_assign_and_reopen(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Intake V144');
        $worker = $this->staff(StaffRole::Social, 'Worker Intake V144');
        $intake = WorkIntakeItem::create([
            'source' => 'manual', 'title' => 'Legacy intake V144',
            'status' => 'new', 'priority' => 'normal',
            'created_by' => $om->id,
        ]);
        DB::table('work_intake_items')->where('id', $intake->id)
            ->update(['status' => ' New ']);

        $tasks = app(TaskService::class);
        $this->assertSame(1, $tasks->counts()['intake_open']);
        $groups = $tasks->intakeBySource();
        $this->assertSame(1, $groups->count());
        $this->assertSame(1, $groups->first()['count']);
        $this->assertSame($intake->id, $groups->first()['items']->first()->id);

        $task = $tasks->assign($om, [
            'title' => 'Legacy intake task V144',
            'assigned_to' => $worker->id,
            'intake_item_id' => $intake->id,
        ], [[
            'type' => 'brief', 'title' => 'Brief V144',
            'note' => 'Do the work', 'is_required' => true,
        ]]);
        $this->assertSame('assigned', $intake->fresh()->status);

        // Legacy ' Assigned ' intake cancel e abar open hobe.
        DB::table('work_intake_items')->where('id', $intake->id)
            ->update(['status' => ' Assigned ']);
        $tasks->transition($om, $task->fresh(), 'cancelled');
        $this->assertSame('organised', $intake->fresh()->status);
    }

    public function test_v144_daily_update_viewer_and_deactivated_guards(): void
    {
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Daily V144');
        $inactive = $this->staff(StaffRole::Social, 'Inactive Daily V144');
        $inactive->forceFill(['is_active' => false])->save();
        $inactiveAdmin = $this->staff(StaffRole::Social, 'Inactive Admin Daily V144');
        $inactiveAdmin->forceFill(['is_admin' => true, 'is_active' => false])->save();
        $daily = app(DailyUpdateService::class);
        $data = ['plan' => 'Plan V144', 'done' => 'Done V144',
            'tomorrow' => 'Next V144'];

        foreach ([[$viewer, 'Viewer account is read-only.'],
            [$inactive, 'Your account is inactive. Ask OM.'],
            [$inactiveAdmin, 'Your account is inactive. Ask OM.']] as [$person, $message]) {
            try {
                $daily->submit($person->fresh(), $data);
                $this->fail('Guarded user must not submit a daily update.');
            } catch (\DomainException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
        $this->assertSame(0, DailyUpdate::count());

        // Admin Viewer hole badha na.
        $viewer->forceFill(['is_admin' => true])->save();
        $update = $daily->submit($viewer->fresh(), $data);
        $this->assertSame('submitted', $update->status);
    }

    public function test_v144_task_transition_and_checklist_write_guards(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Task V144');
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Task V144');
        $inactiveAdmin = $this->staff(StaffRole::Social, 'Inactive Admin Task V144');
        $inactiveAdmin->forceFill(['is_admin' => true, 'is_active' => false])->save();
        $task = Task::create([
            'title' => 'Guarded task V144', 'assigned_to' => $viewer->id,
            'assigned_by' => $om->id, 'status' => 'new', 'priority' => 'normal',
        ]);
        $item = $task->checklist()->create(['label' => 'Step V144', 'sort' => 0]);
        $tasks = app(TaskService::class);

        foreach ([[$viewer, 'Viewer account is read-only.'],
            [$inactiveAdmin, 'Your account is inactive. Ask OM.']] as [$actor, $message]) {
            try {
                $tasks->transition($actor->fresh(), $task->fresh(), 'accepted');
                $this->fail('Guarded user must not move a task.');
            } catch (\DomainException $e) {
                $this->assertSame($message, $e->getMessage());
            }
            try {
                $tasks->toggleChecklist($actor->fresh(), $item->fresh(), true);
                $this->fail('Guarded user must not tick a checklist.');
            } catch (\DomainException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
        $this->assertSame('new', $task->fresh()->status);
        $this->assertFalse((bool) $item->fresh()->is_done);
    }
}
