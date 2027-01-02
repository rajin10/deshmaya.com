<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ApprovalRequest;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryAdvance;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V163 OM: late filter, half-day check-in, ghost mirror, advance demote. */
class V163OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v163_late_excludes_weekly_off_and_approved_leave(): void
    {
        config(['dashboard.salary.late_day_fraction' => 1,
            'dashboard.salary.working_days' => 26]);
        $om = $this->staff(StaffRole::OperationManager, 'OM Late V163');
        $worker = $this->staff(StaffRole::Social, 'Worker Late V163');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'attendance',
        ]);

        $monthStart = now('Asia/Dhaka')->subMonthNoOverflow()->startOfMonth();
        $month = $monthStart->format('Y-m');
        $friday = $monday = $tuesday = null;
        for ($day = $monthStart->copy(); $day->format('Y-m') === $month;
            $day->addDay()) {
            if ($day->isFriday()) $friday ??= $day->toDateString();
            if ($day->isMonday()) $monday ??= $day->toDateString();
            if ($day->isTuesday()) $tuesday ??= $day->toDateString();
        }
        // Friday (weekly off) + Monday (approved leave) late row
        // kata jabe na; Tuesday normal late tai sudhu gonbe.
        foreach ([$friday, $monday, $tuesday] as $date) {
            AttendanceSession::create([
                'user_id' => $worker->id, 'work_date' => $date,
                'status' => 'late', 'late_minutes' => 60,
            ]);
        }
        LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => $monday, 'to_date' => $monday,
            'reason' => 'Family V163', 'status' => 'approved',
        ]);

        $run = $payroll->generateRun($om, $month);
        $payslip = Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail();
        $this->assertSame(1, (int) $payslip->late_days);
        // 26000 / 26 working days x 1 late x fraction 1.
        $this->assertSame('1000.00', (string) $payslip->deductions);
    }

    public function test_v163_checkin_preserves_om_half_day(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Half V163');
        $today = now('Asia/Dhaka')->toDateString();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $today,
            'status' => 'half_day',
            'check_out_at' => now()->subHour(),
            'worked_minutes' => 999, 'break_minutes' => 30,
        ]);
        AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => now()->subHours(2),
            'ended_at' => now()->subHour(), 'minutes' => 30,
        ]);

        $checked = app(AttendanceService::class)->checkIn($worker);
        $this->assertNotNull($checked?->check_in_at);
        $this->assertSame('half_day', $checked->fresh()->status);
        // Stale check-out/break ager motoi clear hobe.
        $this->assertNull($checked->fresh()->check_out_at);
        $this->assertSame(0, (int) $checked->fresh()->worked_minutes);
        $this->assertSame(0, AttendanceBreak::where(
            'attendance_session_id', $session->id)->count());
    }

    public function test_v163_ghost_leave_mirror_cannot_approve_but_can_reject(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ghost V163');
        $worker = $this->staff(StaffRole::Social, 'Worker Ghost V163');
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'approved',
        ]);
        $ghost = ApprovalRequest::create([
            'type' => 'leave', 'title' => 'Ghost leave V163',
            'requester_id' => $worker->id, 'status' => 'pending',
            'payload' => ['leave_request_id' => 999999],
        ]);
        $approvals = app(ApprovalService::class);

        try {
            $approvals->decide($om, $ghost, 'approved');
            $this->fail('Ghost mirror approve hoye gelo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }
        $this->assertSame('pending', $ghost->fresh()->status);
        // Payroll demote o hobe na.
        $this->assertSame('approved', $run->fresh()->status);

        $approvals->decide($om, $ghost->fresh(), 'rejected', 'Stale V163');
        $this->assertSame('rejected', $ghost->fresh()->status);
    }

    public function test_v163_other_person_overtime_mirror_cannot_approve(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Forged V163');
        $worker = $this->staff(StaffRole::Social, 'Worker Forged V163');
        $other = $this->staff(StaffRole::Social, 'Other Forged V163');
        $overtime = OvertimeRequest::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => 60, 'reason' => 'Extra V163',
            'status' => 'pending',
        ]);
        $forged = ApprovalRequest::create([
            'type' => 'overtime', 'title' => 'Forged OT V163',
            'requester_id' => $other->id, 'status' => 'pending',
            'payload' => ['overtime_request_id' => $overtime->id],
        ]);
        $approvals = app(ApprovalService::class);

        try {
            $approvals->decide($om, $forged, 'approved');
            $this->fail('Onno karo OT mirror approve hoye gelo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }
        $this->assertSame('pending', $forged->fresh()->status);
        $this->assertSame('pending', $overtime->fresh()->status);

        // Reject cholbe, OT tobuo pending-i thakbe.
        $approvals->decide($om, $forged->fresh(), 'rejected', 'Forged V163');
        $this->assertSame('rejected', $forged->fresh()->status);
        $this->assertSame('pending', $overtime->fresh()->status);
    }

    /** @return array{0: PayrollRun, 1: SalaryAdvance} */
    protected function approvedRunWithAdvance(
        User $om, User $worker, PayrollService $payroll): array
    {
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $advance = $payroll->createAdvance($om, $worker, 5000, 'Advance V163');
        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $payroll->approveRun($om, $run);
        $this->assertSame('approved', $run->fresh()->status);
        $this->assertSame('5000.00', (string) Payslip::where(
            'payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail()
            ->advance_adjusted);

        return [$run, $advance];
    }

    public function test_v163_cancel_advance_demotes_approved_run(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Cancel V163');
        $worker = $this->staff(StaffRole::Social, 'Worker Cancel V163');
        $payroll = app(PayrollService::class);
        [$run, $advance] = $this->approvedRunWithAdvance($om, $worker, $payroll);

        $payroll->cancelAdvance($om, $advance, 'Returned V163');
        $this->assertSame('cancelled', $advance->fresh()->status);
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('draft', Payslip::where(
            'payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail()->status);

        $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $this->assertSame('0.00', (string) Payslip::where(
            'payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail()
            ->advance_adjusted);
    }

    public function test_v163_adjust_advance_demotes_approved_run(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Adjust V163');
        $worker = $this->staff(StaffRole::Social, 'Worker Adjust V163');
        $payroll = app(PayrollService::class);
        [$run, $advance] = $this->approvedRunWithAdvance($om, $worker, $payroll);

        $payroll->adjustAdvance($om, $advance, 2000, 'Part returned V163');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('draft', Payslip::where(
            'payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail()->status);

        $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $this->assertSame('3000.00', (string) Payslip::where(
            'payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail()
            ->advance_adjusted);
    }
}
