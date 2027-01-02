<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ApprovalRequest;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryAdjustment;
use App\Models\SalaryAdvance;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use App\Services\PaymentService;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V165 OM: derived-minute lock, break union, forged mirror, money guards. */
class V165OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create([
            'name' => $name, 'password' => $passwordHash,
        ]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function payslip(PayrollRun $run, User $worker): Payslip
    {
        return Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail();
    }

    public function test_v165_correction_derived_minutes_blocked_in_released_month(): void
    {
        config(['dashboard.attendance.weekly_off' => []]);
        $om = $this->staff(StaffRole::OperationManager, 'OM Derived V165');
        $worker = $this->staff(StaffRole::Social, 'Worker Derived V165');
        $day = now('Asia/Dhaka')->toDateString();
        PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'released',
        ]);
        // Legacy stale derived minute: time thik, minute 0.
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $day,
            'check_in_at' => $day.' 04:00:00', // 10:00 Dhaka
            'check_out_at' => $day.' 12:00:00', // 18:00 Dhaka
            'status' => 'late', 'late_minutes' => 0,
            'worked_minutes' => 0, 'break_minutes' => 0,
            'overtime_minutes' => 0,
        ]);
        $attendance = app(AttendanceService::class);

        // Hubhu ek-i time diye no-op correction: derived minute
        // bodle jeto bole released month e atke jabe.
        $result = $attendance->correct($session, $om, [
            'check_in_at' => Carbon::parse($day.' 10:00', 'Asia/Dhaka'),
            'check_out_at' => Carbon::parse($day.' 18:00', 'Asia/Dhaka'),
            'status' => 'late',
        ], 'No-op V165');
        $this->assertNull($result);
        $this->assertStringContainsString(
            'released', (string) $attendance->lastCorrectionError);
        $this->assertSame(0, (int) $session->fresh()->worked_minutes);
        $this->assertSame(0, (int) $session->fresh()->late_minutes);
    }

    public function test_v165_checkout_closes_all_open_breaks_with_union(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Breaks V165');
        $session = AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(5),
            'status' => 'present',
        ]);
        AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => now()->subHours(4),
        ]);
        AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => now()->subHour(),
        ]);

        app(AttendanceService::class)->checkOut($worker);

        // Duita break-i bondho; overlap union 240, worked 60.
        $this->assertSame(0, AttendanceBreak::where(
            'attendance_session_id', $session->id)
            ->whereNull('ended_at')->count());
        $this->assertSame(240, (int) $session->fresh()->break_minutes);
        $this->assertSame(60, (int) $session->fresh()->worked_minutes);
    }

    public function test_v165_rejected_forged_mirror_does_not_poison_real_overtime(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Forged V165');
        $worker = $this->staff(StaffRole::Social, 'Worker Forged V165');
        $other = $this->staff(StaffRole::Social, 'Other Forged V165');
        $overtime = OvertimeRequest::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => 60, 'reason' => 'Extra V165',
            'status' => 'pending',
        ]);
        $forged = ApprovalRequest::create([
            'type' => 'overtime', 'title' => 'Forged OT V165',
            'requester_id' => $other->id, 'status' => 'pending',
            'payload' => ['overtime_request_id' => $overtime->id],
        ]);
        $approvals = app(ApprovalService::class);

        // V163/V164 guidance moto forged mirror reject kore
        // queue clear; real OT tokhono approve hote parbe.
        $approvals->decide($om, $forged, 'rejected', 'Forged V165');
        $approvals->decideOvertime($om, $overtime->fresh(), 'approved');
        $this->assertSame('approved', $overtime->fresh()->status);
    }

    public function test_v165_desync_approved_leave_mirror_heals_attendance(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Desync V165');
        $worker = $this->staff(StaffRole::Social, 'Worker Desync V165');
        $day = now('Asia/Dhaka')->subDay()->toDateString();
        $leave = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => $day, 'to_date' => $day,
            'reason' => 'Family V165', 'status' => 'approved',
        ]);
        $mirror = ApprovalRequest::create([
            'type' => 'leave', 'title' => 'Leave V165',
            'requester_id' => $worker->id, 'status' => 'pending',
            'payload' => ['leave_request_id' => $leave->id],
        ]);
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $day,
            'status' => 'absent',
        ]);

        app(ApprovalService::class)->decide($om, $mirror, 'approved');

        $this->assertSame('approved', $mirror->fresh()->status);
        $this->assertSame('leave', $session->fresh()->status);
    }

    public function test_v165_negative_or_zero_money_amounts_rejected(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Money V165');
        $worker = $this->staff(StaffRole::Social, 'Worker Money V165');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $payroll->createAdvance($om, $worker, 5000, 'Advance V165');
        $run = $payroll->generateRun(
            $om, now('Asia/Dhaka')->format('Y-m'));
        $payslip = $this->payslip($run, $worker);
        $this->assertSame('21000.00', (string) $payslip->net);

        // Negative deduction net bariye dito, audit row 0.00.
        try {
            $payroll->adjustPayslip(
                $om, $payslip, 'deduction', -5000, 'Cut V165');
            $this->fail('Negative deduction save hoye gelo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'more than zero', $e->getMessage());
        }
        $this->assertSame('21000.00', (string) $payslip->fresh()->net);
        $this->assertSame(0, SalaryAdjustment::count());

        try {
            $payroll->createAdvance($om, $worker, 0, 'Zero V165');
            $this->fail('Zero advance save hoye gelo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'more than zero', $e->getMessage());
        }
        $this->assertSame(1, SalaryAdvance::count());

        try {
            app(PaymentService::class)->create($om, [
                'type' => 'expense', 'direction' => 'out',
                'party_name' => 'Supplier V165', 'amount' => -100,
            ]);
            $this->fail('Negative payment save hoye gelo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'more than zero', $e->getMessage());
        }
        $this->assertSame(0, Payment::count());
    }

    public function test_v165_dead_payslip_does_not_reserve_advance(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Dead V165');
        $worker = $this->staff(StaffRole::Social, 'Worker Dead V165');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $lastMonth = now('Asia/Dhaka')->subMonthNoOverflow();
        $oldRun = PayrollRun::create([
            'month' => $lastMonth->format('Y-m'), 'status' => 'draft',
        ]);
        Payslip::create([
            'payroll_run_id' => $oldRun->id, 'user_id' => $worker->id,
            'basic' => 26000, 'advance_adjusted' => 5000,
            'net' => 21000, 'status' => 'cancelled',
        ]);
        SalaryAdvance::create([
            'user_id' => $worker->id, 'amount' => 5000,
            'adjusted_amount' => 0, 'status' => 'outstanding',
            'given_at' => $lastMonth->copy()->startOfMonth(),
            'reason' => 'Advance V165', 'created_by' => $om->id,
        ]);

        $run = $payroll->generateRun(
            $om, now('Asia/Dhaka')->format('Y-m'));
        $payslip = $this->payslip($run, $worker);
        $this->assertSame('5000.00', (string) $payslip->advance_adjusted);
        $this->assertSame('21000.00', (string) $payslip->net);
    }

    public function test_v165_over_adjusted_advance_does_not_eat_reserve(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Over V165');
        $worker = $this->staff(StaffRole::Social, 'Worker Over V165');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $given = now('Asia/Dhaka')->subMonthNoOverflow()->startOfMonth();
        SalaryAdvance::create([
            'user_id' => $worker->id, 'amount' => 1000,
            'adjusted_amount' => 6000, 'status' => 'partially',
            'given_at' => $given, 'reason' => 'Old V165',
            'created_by' => $om->id,
        ]);
        SalaryAdvance::create([
            'user_id' => $worker->id, 'amount' => 10000,
            'adjusted_amount' => 0, 'status' => 'outstanding',
            'given_at' => $given, 'reason' => 'New V165',
            'created_by' => $om->id,
        ]);

        $run = $payroll->generateRun(
            $om, now('Asia/Dhaka')->format('Y-m'));
        $payslip = $this->payslip($run, $worker);
        $this->assertSame('10000.00', (string) $payslip->advance_adjusted);
        $this->assertSame('16000.00', (string) $payslip->net);
        $this->assertSame('10000.00', $payroll->advanceOutstandingTotal());
    }

    public function test_v165_payment_casing_variants_normalised(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM PayCase V165');
        $payments = app(PaymentService::class);
        $payment = $payments->create($om, [
            'type' => ' Expense ', 'direction' => ' In ',
            'party_name' => 'Buyer V165', 'amount' => 7000,
            'currency' => ' bdt', 'method' => ' Bank ',
        ]);

        $this->assertSame('expense', $payment->type);
        $this->assertSame('in', $payment->direction);
        $this->assertSame('bank', $payment->method);
        $this->assertSame('BDT', $payment->currency);
        $this->assertSame('7000.00', $payments->totals()['due_in_total']);
    }

    public function test_v165_shipment_without_status_past_dates_rejected(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V165');
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();

        // Status na pathale planned hisebe save hoto, kintu
        // past-date badha skip hoye jeto.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango V165',
            'destination' => 'United Kingdom',
            'departure_date' => $yesterday,
            'eta' => $yesterday,
        ])->assertSessionHasErrors('departure_date');
        $this->assertSame(0, Shipment::count());
    }

    public function test_v165_inactive_sop_template_rejected_not_dropped(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Template V165');
        $worker = $this->staff(StaffRole::Social, 'Worker Template V165');
        $template = TaskTemplate::create([
            'name' => 'SOP V165', 'brief' => 'Do the SOP steps.',
            'checklist' => ['Step one'], 'assets' => [],
            'is_active' => false,
        ]);

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Task V165',
            'assigned_to' => $worker->id,
            'asset_title' => 'Source V165',
            'template_id' => $template->id,
        ])->assertSessionHasErrors('template_id');
        $this->assertSame(0, Task::count());
    }
}
