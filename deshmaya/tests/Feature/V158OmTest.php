<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\LeaveRequest;
use App\Models\NotificationState;
use App\Models\OvertimeRequest;
use App\Models\Payslip;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\ApprovalService;
use App\Services\DailyUpdateService;
use App\Services\ExportImportService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V158 OM: OT absent/leave, self-approval, paid leave, stale check-out, structure lock, intake lock, notification upsert, admin import contact. */
class V158OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    /** @return array{0: string, 1: array<int, string>} prev month + non-Friday dates */
    protected function prevMonthDates(int $count): array
    {
        $start = now('Asia/Dhaka')->subMonthNoOverflow()->startOfMonth();
        $dates = [];
        for ($day = $start->copy(); count($dates) < $count; $day->addDay()) {
            if ($day->format('l') !== 'Friday') {
                $dates[] = $day->toDateString();
            }
        }

        return [$start->format('Y-m'), $dates];
    }

    public function test_v158_payroll_excludes_ot_on_absent_and_leave_days(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM OtPay V158');
        $worker = $this->staff(StaffRole::Social, 'Worker OtPay V158');
        [$month, $dates] = $this->prevMonthDates(3);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
            'overtime_rate_per_hour' => 600,
        ]);
        foreach ([
            [$dates[0], 'present', 60],
            [$dates[1], ' Absent ', 120],
            [$dates[2], 'leave', 120],
        ] as [$date, $status, $minutes]) {
            AttendanceSession::create([
                'user_id' => $worker->id, 'work_date' => $date,
                'status' => $status,
            ]);
            OvertimeRequest::create([
                'user_id' => $worker->id, 'work_date' => $date,
                'minutes' => $minutes, 'reason' => 'Extra V158',
                'status' => 'approved',
            ]);
        }

        $run = $payroll->generateRun($om, $month);
        $slip = Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail();
        // Absent/leave din er OT pay hobe na, present din er tai sudhu.
        $this->assertSame(60, (int) $slip->overtime_minutes);
        $this->assertEquals(600, (float) $slip->overtime_amount);
    }

    public function test_v158_overtime_approve_blocked_when_marked_absent(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM OtBlock V158');
        $worker = $this->staff(StaffRole::Social, 'Worker OtBlock V158');
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $overtime = app(ApprovalService::class)->requestOvertime($worker, [
            'work_date' => $yesterday, 'minutes' => 60,
            'reason' => 'Extra V158',
        ]);
        AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $yesterday,
            'status' => 'absent',
        ]);

        try {
            app(ApprovalService::class)->decideOvertime($om, $overtime, 'approved');
            $this->fail('OT approve on absent day should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('absent', $e->getMessage());
        }
        $this->assertSame('pending', $overtime->fresh()->status);
    }

    public function test_v158_self_approval_blocked_when_other_approver_exists(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Self V158');
        $om2 = $this->staff(StaffRole::OperationManager, 'OM Self2 V158');
        $approvals = app(ApprovalService::class);
        $approval = $approvals->request($om, 'other', 'Own thing V158', ['x' => 1]);

        try {
            $approvals->decide($om, $approval, 'approved');
            $this->fail('Self-approval should fail when another approver exists');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('own request', $e->getMessage());
        }
        $this->assertSame('pending', $approval->fresh()->status);

        $decided = $approvals->decide($om2, $approval, 'approved');
        $this->assertSame('approved', $decided->status);
    }

    public function test_v158_self_approval_allowed_for_sole_approver(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Sole V158');
        $this->staff(StaffRole::Social, 'Worker Sole V158');
        $approvals = app(ApprovalService::class);
        $approval = $approvals->request($om, 'other', 'Sole thing V158', ['x' => 2]);

        // Ekmatro approver hole deadlock na — nijei decide parbe.
        $decided = $approvals->decide($om, $approval, 'approved');
        $this->assertSame('approved', $decided->status);
    }

    public function test_v158_daily_self_review_blocked_when_other_approver_exists(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Daily V158');
        $om2 = $this->staff(StaffRole::OperationManager, 'OM Daily2 V158');
        $update = DailyUpdate::create([
            'user_id' => $om->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'plan' => 'Plan V158', 'done' => 'Done V158',
            'status' => 'submitted',
        ]);

        try {
            app(DailyUpdateService::class)->review($om, $update, 'approved');
            $this->fail('Self-review should fail when another approver exists');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('own daily update', $e->getMessage());
        }
        $this->assertSame('submitted', $update->fresh()->status);

        $reviewed = app(DailyUpdateService::class)->review($om2, $update, 'approved');
        $this->assertSame('approved', $reviewed->status);
    }

    public function test_v158_daily_self_review_allowed_for_sole_approver(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM DailySole V158');
        $update = DailyUpdate::create([
            'user_id' => $om->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'plan' => 'Plan V158', 'done' => 'Done V158',
            'status' => 'submitted',
        ]);

        $reviewed = app(DailyUpdateService::class)->review($om, $update, 'approved');
        $this->assertSame('approved', $reviewed->status);
    }

    public function test_v158_paid_leave_not_absent_unpaid_deducted_once(): void
    {
        config([
            'dashboard.salary.working_days' => 26,
            'dashboard.salary.unpaid_leave_deduct' => true,
            'dashboard.attendance.weekly_off' => ['Friday'],
        ]);
        $om = $this->staff(StaffRole::OperationManager, 'OM LeavePay V158');
        $worker = $this->staff(StaffRole::Social, 'Worker LeavePay V158');
        [$month, $dates] = $this->prevMonthDates(3);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'attendance',
        ]);
        // Paid leave + absent row, unpaid leave (duplicate row) +
        // absent row, plain absent.
        foreach ($dates as $date) {
            AttendanceSession::create([
                'user_id' => $worker->id, 'work_date' => $date,
                'status' => 'absent',
            ]);
        }
        LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => $dates[0], 'to_date' => $dates[0],
            'reason' => 'Paid V158', 'status' => 'approved',
        ]);
        foreach ([1, 2] as $i) {
            LeaveRequest::create([
                'user_id' => $worker->id, 'type' => 'unpaid',
                'from_date' => $dates[1], 'to_date' => $dates[1],
                'reason' => 'Unpaid V158 '.$i, 'status' => 'approved',
            ]);
        }

        $run = $payroll->generateRun($om, $month);
        $slip = Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail();
        // Sudhu plain absent tai absent; kata: absent 1000 +
        // unpaid 1000 (ekbar-i) = 2000.
        $this->assertSame(1, (int) $slip->absent_days);
        $this->assertSame('2000.00', (string) $slip->deductions);
        $this->assertSame('24000.00', (string) $slip->net);
    }

    public function test_v158_check_in_clears_stale_checkout_and_orphan_breaks(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Stale V158');
        $today = now('Asia/Dhaka')->toDateString();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $today,
            'status' => 'absent',
            'check_out_at' => now(),
            'worked_minutes' => 480, 'break_minutes' => 30,
            'overtime_minutes' => 60,
        ]);
        AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => now()->subHour(), 'minutes' => 30,
        ]);

        $this->actingAs($worker)->post(route('attendance.check-in'))
            ->assertSessionHas('attendance_status');
        $fresh = $session->fresh();
        $this->assertNotNull($fresh->check_in_at);
        $this->assertNull($fresh->check_out_at);
        $this->assertSame(0, (int) $fresh->worked_minutes);
        $this->assertSame(0, (int) $fresh->break_minutes);
        $this->assertSame(0, (int) $fresh->overtime_minutes);
        $this->assertSame(0, AttendanceBreak::count());
    }

    public function test_v158_partial_structure_save_keeps_existing_and_cap(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Struct V158');
        $worker = $this->staff(StaffRole::Social, 'Worker Struct V158');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'allowances_total' => 1000,
            'mode' => 'attendance',
        ]);

        // Partial save: ager field thakbe, sudhu notun tai bodlabe.
        $structure = $payroll->saveStructure($om, $worker, [
            'overtime_rate_per_hour' => 500,
        ]);
        $this->assertEquals(26000, (float) $structure->basic);
        $this->assertEquals(1000, (float) $structure->allowances_total);
        $this->assertEquals(500, (float) $structure->overtime_rate_per_hour);
        $this->assertSame('attendance', $structure->mode);

        // Cap check existing basic shoho: jogfol cap charale
        // save hobe na, ager value-i thakbe.
        try {
            $payroll->saveStructure($om, $worker, [
                'allowances_total' => 9999999999,
            ]);
            $this->fail('Basic + allowances over cap should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cannot exceed', $e->getMessage());
        }
        $this->assertEquals(1000, (float) $structure->fresh()->allowances_total);
    }

    public function test_v158_intake_double_submit_returns_same_id(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Intake V158');
        $payload = [
            'title' => 'Intake V158', 'description' => 'Do it V158',
            'priority' => 'high', 'source' => 'manual',
        ];

        $first = $this->actingAs($om)->postJson(route('intake.store'), $payload)
            ->assertOk()->json('intake_id');
        $second = $this->actingAs($om)->postJson(route('intake.store'), $payload)
            ->assertOk()->json('intake_id');
        $this->assertNotNull($first);
        $this->assertSame($first, $second);
        $this->assertSame(1, WorkIntakeItem::count());
    }

    public function test_v158_notification_state_upsert_single_and_mark_all(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Notif V158');
        $task = Task::create([
            'title' => 'Late V158', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'high', 'due_at' => now()->subDay(),
        ]);
        $key = 'overdue-task-'.$task->id;

        // Ek-i key bar bar: row ekta-i, sesh state thakbe.
        $this->actingAs($sales)->postJson(route('notifications.state'), [
            'key' => $key, 'state' => 'working',
        ])->assertOk();
        $this->actingAs($sales)->postJson(route('notifications.state'), [
            'key' => $key, 'state' => 'read',
        ])->assertOk();
        $this->actingAs($sales)->postJson(route('notifications.state'), [
            'all' => true, 'state' => 'read',
        ])->assertOk();
        $this->actingAs($sales)->postJson(route('notifications.state'), [
            'all' => true, 'state' => 'read',
        ])->assertOk();

        $this->assertSame(1, NotificationState::where('user_id', $sales->id)
            ->where('notification_key', $key)->count());
        $this->assertSame('read', NotificationState::where('user_id', $sales->id)
            ->where('notification_key', $key)->value('state'));
        $this->assertSame(1, NotificationState::where('user_id', $sales->id)
            ->where('notification_key', '__all_read__')->count());
    }

    public function test_v158_task_import_admin_assignee_sees_contact(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Import V158');
        $admin = User::factory()->create([
            'name' => 'Admin Import V158', 'email' => 'admin158@example.com',
        ]);
        $admin->forceFill([
            'role' => StaffRole::Social, 'is_admin' => true,
            'is_active' => true,
        ])->save();
        $worker = $this->staff(StaffRole::Social, 'Worker Import V158');
        $exports = app(ExportImportService::class);

        // Split contact o admin er jonno dry-run error na.
        $dry = $exports->importDryRun($om, 'tasks', [[
            'title' => 'Call 01712', 'brief' => '345678 now V158',
            'assignee_email' => $admin->email,
            'due_at' => '', 'priority' => 'normal',
        ]]);
        $this->assertSame(1, $dry['ok'], implode(' ', $dry['errors']));

        $result = $exports->importConfirm($om, 'tasks', [[
            'title' => 'Call buyer 01712345678',
            'brief' => 'Email buyer158@example.com',
            'assignee_email' => $admin->email,
            'due_at' => '', 'priority' => 'normal',
        ]]);
        $this->assertSame(1, $result['created'], implode(' ', $result['errors']));
        $task = Task::where('assigned_to', $admin->id)->firstOrFail();
        $this->assertStringContainsString('01712345678', $task->title);
        $this->assertStringContainsString('buyer158@example.com', (string) $task->brief);

        // Non-admin assignee er jonno mask ager motoi thakbe.
        $exports->importConfirm($om, 'tasks', [[
            'title' => 'Call buyer 01712345678',
            'brief' => 'Email buyer158@example.com',
            'assignee_email' => $worker->email,
            'due_at' => '', 'priority' => 'normal',
        ]]);
        $masked = Task::where('assigned_to', $worker->id)->firstOrFail();
        $this->assertStringNotContainsString('01712345678', $masked->title);
    }
}
