<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ApprovalRequest;
use App\Models\AttendanceSession;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Payment;
use App\Models\Task;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use App\Services\ConversationService;
use App\Services\PaymentService;
use App\Services\PayrollService;
use App\Services\ReportService;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V145 OM: legacy type/mode/direction casing, direct pair, missing check-in, task oracle. */
class V145OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name = 'Staff V145'): User
    {
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create([
            'name' => $name, 'password' => $passwordHash,
        ]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v145_legacy_approval_type_syncs_leave(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Leave V145');
        $worker = $this->staff(StaffRole::Social, 'Worker Leave V145');
        $approvals = app(ApprovalService::class);

        $leave = $approvals->requestLeave($worker, [
            'type' => 'unpaid', 'from_date' => '2026-12-29',
            'to_date' => '2026-12-30', 'reason' => 'Family V145',
        ]);
        $approval = ApprovalRequest::where('requester_id', $worker->id)
            ->whereRaw("LOWER(TRIM(type)) = 'leave'")->first();
        $this->assertNotNull($approval);
        // Legacy mirror type casing/space.
        DB::table('approval_requests')->where('id', $approval->id)
            ->update(['type' => ' Leave ']);

        // Generic own list e mirror duplicate ashbe na.
        $this->assertCount(0, $approvals->ownRequests($worker));

        $approvals->decide($om, $approval->fresh(), 'approved');
        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame(2, AttendanceSession::where('user_id', $worker->id)
            ->where('status', AttendanceSession::LEAVE)->count());
    }

    public function test_v145_direct_between_needs_exact_pair(): void
    {
        $a = $this->staff(StaffRole::Social, 'A V145');
        $b = $this->staff(StaffRole::Creative, 'B V145');
        $c = $this->staff(StaffRole::ContentLead, 'C V145');
        $old = Conversation::create(['type' => 'direct', 'created_by' => $a->id]);
        foreach ([$a, $b, $c] as $person) {
            ConversationParticipant::create([
                'conversation_id' => $old->id, 'user_id' => $person->id,
                'role' => 'member',
            ]);
        }

        $service = app(ConversationService::class);
        $direct = $service->directBetween($a, $b);
        $this->assertNotSame($old->id, $direct->id);
        $ids = $direct->participantRows()->pluck('user_id')
            ->map(fn ($i) => (int) $i)->sort()->values()->all();
        $this->assertSame([$a->id, $b->id], $ids);

        // Exact pair abar khulle ek-i thread, duplicate na.
        $again = $service->directBetween($b, $a);
        $this->assertSame($direct->id, $again->id);
    }

    public function test_v145_legacy_adjustment_type_survives_regenerate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Adj V145');
        $worker = $this->staff(StaffRole::Social, 'Worker Adj V145');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $payroll->adjustPayslip($om, $payslip, 'bonus', 2000, 'Bonus V145');
        $payroll->adjustPayslip($om, $payslip->fresh(), 'deduction', 500, 'Cut V145');
        DB::table('salary_adjustments')->where('type', 'bonus')
            ->update(['type' => ' Bonus ']);
        DB::table('salary_adjustments')->where('type', 'deduction')
            ->update(['type' => ' Deduction ']);

        $run = $payroll->generateRun($om, $month);
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('2000.00', (string) $payslip->bonus);
        $this->assertSame('500.00', (string) $payslip->deductions);
        $this->assertSame('31500.00', (string) $payslip->net);
    }

    public function test_v145_legacy_attendance_mode_deducts_absent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Asia/Dhaka'));
        $om = $this->staff(StaffRole::OperationManager, 'Manager Mode V145');
        $worker = $this->staff(StaffRole::Social, 'Worker Mode V145');
        $payroll = app(PayrollService::class);
        $basic = max(1, (int) config('dashboard.salary.working_days', 26)) * 1000;
        $payroll->saveStructure($om, $worker, [
            'basic' => $basic, 'allowances_total' => 0, 'mode' => 'attendance',
        ]);
        DB::table('salary_structures')->where('user_id', $worker->id)
            ->update(['mode' => ' Attendance ']);
        AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-24',
            'status' => 'absent',
        ]);

        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertNotNull($payslip);
        $this->assertSame('1000.00', (string) $payslip->deductions);
    }

    public function test_v145_missing_check_in_skips_viewer_invalid_and_legacy_leave(): void
    {
        // Monday 12:00 Dhaka — shift+grace par.
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Asia/Dhaka'));
        $om = $this->staff(StaffRole::OperationManager, 'Manager Miss V145');
        $worker = $this->staff(StaffRole::Social, 'Worker Miss V145');
        $attendance = app(AttendanceService::class);
        $baseline = $attendance->missingCheckInCount();
        $this->assertGreaterThanOrEqual(2, $baseline);

        $this->staff(StaffRole::Viewer, 'Viewer Miss V145');
        $invalid = $this->staff(StaffRole::Creative, 'Invalid Miss V145');
        DB::table('users')->where('id', $invalid->id)->update(['role' => '']);
        $onLeave = $this->staff(StaffRole::ContentLead, 'Leave Miss V145');
        AttendanceSession::create([
            'user_id' => $onLeave->id, 'work_date' => '2026-12-28',
            'status' => ' Leave ',
        ]);

        $this->assertSame($baseline, $attendance->missingCheckInCount());
    }

    public function test_v145_payment_totals_legacy_direction_currency_status(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Pay V145');
        $released = Payment::create([
            'type' => 'other', 'direction' => 'in', 'party_name' => 'Buyer V145',
            'amount' => 5000, 'currency' => 'BDT', 'method' => 'cash',
            'status' => 'released', 'created_by' => $om->id,
            'paid_at' => now(),
        ]);
        $due = Payment::create([
            'type' => 'other', 'direction' => 'in', 'party_name' => 'Buyer Due V145',
            'amount' => 7000, 'currency' => 'BDT', 'method' => 'cash',
            'status' => 'pending', 'created_by' => $om->id,
        ]);
        DB::table('payments')->where('id', $released->id)->update([
            'direction' => ' In ', 'currency' => ' bdt ',
            'status' => ' Released ',
        ]);
        DB::table('payments')->where('id', $due->id)->update([
            'direction' => ' In ', 'currency' => ' bdt ',
            'status' => ' Pending ',
        ]);

        $totals = app(PaymentService::class)->totals();
        $this->assertSame('5000.00', $totals['in_released']);
        $this->assertSame('7000.00', $totals['due_in_total']);
        $this->assertSame('0.00', $totals['due_total']);

        $report = app(ReportService::class)->payments(
            now('Asia/Dhaka')->startOfMonth(), now('Asia/Dhaka')->endOfMonth());
        $this->assertSame('5000.00', $report['in_released']);
        $this->assertSame('7000.00', $report['due_in_total']);
        $this->assertSame('0.00', $report['due_total']);
    }

    public function test_v145_task_same_status_not_oracle_for_outsider(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Task V145');
        $assignee = $this->staff(StaffRole::Social, 'Assignee Task V145');
        $outsider = $this->staff(StaffRole::Creative, 'Outsider Task V145');
        $task = Task::create([
            'title' => 'Secret status V145', 'assigned_to' => $assignee->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);

        try {
            app(TaskService::class)->transition($outsider, $task, 'submitted');
            $this->fail('Outsider transition pass hoye gelo');
        } catch (\DomainException $e) {
            $this->assertSame('You can only update your own tasks.', $e->getMessage());
        }
        try {
            app(TaskService::class)->transition($assignee, $task->fresh(), 'submitted');
            $this->fail('Same-status pass hoye gelo');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already submitted', $e->getMessage());
        }
    }
}
