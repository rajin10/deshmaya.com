<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\Conversation;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use App\Services\ConversationService;
use App\Services\ExportImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** V157 OM: payroll lock correction, orphan break, OT/leave, broadcast dedupe, payslip twin, import identity. */
class V157OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v157_attendance_correction_demotes_approved_payroll(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Pay V157');
        $worker = $this->staff(StaffRole::Social, 'Worker Pay V157');
        $date = now('Asia/Dhaka')->subDay();
        AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $date->toDateString(),
            'status' => 'absent',
        ]);
        $run = PayrollRun::create(['month' => $date->format('Y-m'),
            'status' => 'approved', 'total_net' => 9000]);
        $slip = Payslip::create(['payroll_run_id' => $run->id,
            'user_id' => $worker->id, 'basic' => 9000, 'net' => 9000,
            'status' => 'approved']);

        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $date->toDateString(),
            'check_in_at' => $date->toDateString().' 09:00',
            'check_out_at' => $date->toDateString().' 18:00',
            'status' => 'present', 'reason' => 'Was present V157',
        ])->assertSessionHas('attendance_status');
        // Approved run demote na hole vul taka release hoto.
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('draft', $slip->fresh()->status);
    }

    public function test_v157_attendance_correction_blocked_released_payroll(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Rel V157');
        $worker = $this->staff(StaffRole::Social, 'Worker Rel V157');
        $date = now('Asia/Dhaka')->subDay();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $date->toDateString(),
            'status' => 'absent',
        ]);
        PayrollRun::create(['month' => $date->format('Y/m'),
            'status' => 'released', 'total_net' => 9000]);

        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $date->toDateString(),
            'check_in_at' => $date->toDateString().' 09:00',
            'check_out_at' => $date->toDateString().' 18:00',
            'status' => 'present', 'reason' => 'Was present V157',
        ])->assertSessionHas('attendance_error');
        $this->assertStringContainsString('released',
            (string) session('attendance_error'));
        $this->assertSame('absent', $session->fresh()->status);
        $this->assertNull($session->fresh()->check_in_at);
    }

    public function test_v157_correction_to_absent_voids_orphan_breaks(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Break V157');
        $worker = $this->staff(StaffRole::Social, 'Worker Break V157');
        $date = now('Asia/Dhaka')->subDay()->toDateString();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $date,
            'status' => 'present',
            'check_in_at' => $date.' 03:00:00',
        ]);
        AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => $date.' 07:00:00', 'minutes' => 0,
        ]);

        $corrected = app(AttendanceService::class)->correct(
            $session, $om,
            ['check_in_at' => null, 'check_out_at' => null,
                'status' => 'absent'],
            'Wrong check-in V157');
        $this->assertNotNull($corrected);
        $this->assertSame(0, AttendanceBreak::count());
        $this->assertSame(0, (int) $corrected->fresh()->break_minutes);
    }

    public function test_v157_approved_leave_voids_orphan_breaks(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Leave V157');
        $worker = $this->staff(StaffRole::Social, 'Worker Leave V157');
        $date = now('Asia/Dhaka')->addDay()->toDateString();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $date,
            'status' => 'absent', 'break_minutes' => 45,
        ]);
        AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => $date.' 07:00:00', 'minutes' => 45,
        ]);
        $leave = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => $date, 'to_date' => $date,
            'reason' => 'Family V157', 'status' => 'pending',
        ]);

        app(ApprovalService::class)->decideLeave($om, $leave, 'approved');
        $this->assertSame('leave', $session->fresh()->status);
        $this->assertSame(0, AttendanceBreak::count());
    }

    public function test_v157_overtime_blocked_on_leave_and_future_approve(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ot V157');
        $worker = $this->staff(StaffRole::Social, 'Worker Ot V157');
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();
        LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => $tomorrow, 'to_date' => $tomorrow,
            'reason' => 'Family V157', 'status' => 'approved',
        ]);

        try {
            app(ApprovalService::class)->requestOvertime($worker, [
                'work_date' => $tomorrow, 'minutes' => 120,
                'reason' => 'Extra V157',
            ]);
            $this->fail('OT on leave date should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Leave', $e->getMessage());
        }

        $future = OvertimeRequest::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'minutes' => 60, 'reason' => 'Plan V157', 'status' => 'pending',
        ]);
        try {
            app(ApprovalService::class)->decideOvertime($om, $future, 'approved');
            $this->fail('Future OT approve should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('future', $e->getMessage());
        }
        $this->assertSame('pending', $future->fresh()->status);
    }

    public function test_v157_leave_blocked_by_approved_overtime(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker LvOt V157');
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        OvertimeRequest::create([
            'user_id' => $worker->id, 'work_date' => $yesterday,
            'minutes' => 60, 'reason' => 'Done V157', 'status' => 'approved',
        ]);

        try {
            app(ApprovalService::class)->requestLeave($worker, [
                'type' => 'casual', 'from_date' => $yesterday,
                'to_date' => $yesterday, 'reason' => 'Late V157',
            ]);
            $this->fail('Leave over approved OT should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('overtime', $e->getMessage());
        }
    }

    public function test_v157_broadcast_dedupe_survives_observer_read(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Bc V157');
        $om2 = $this->staff(StaffRole::OperationManager, 'OM Bc2 V157');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Bc V157');
        $service = app(ConversationService::class);

        $first = $service->broadcast($om, 'users', [$sales->id],
            'Hello team V157', 'Notice V157');
        $service->markRead($om2, $first);
        $second = $service->broadcast($om, 'users', [$sales->id],
            'Hello team V157', 'Notice V157');
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Conversation::where('type', 'broadcast')->count());
    }

    public function test_v157_my_payslip_twin_run_shown_once(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Slip V157');
        $month = now('Asia/Dhaka')->subMonth();
        $canonical = PayrollRun::create(['month' => $month->format('Y-m'),
            'status' => 'approved', 'total_net' => 9000]);
        Payslip::create(['payroll_run_id' => $canonical->id,
            'user_id' => $worker->id, 'basic' => 9000, 'net' => 9000,
            'status' => 'approved']);
        $variant = PayrollRun::create(['month' => $month->format('Y/m'),
            'status' => 'released', 'total_net' => 10000]);
        Payslip::create(['payroll_run_id' => $variant->id,
            'user_id' => $worker->id, 'basic' => 10000, 'net' => 10000,
            'status' => 'released']);

        Auth::login($worker);
        $page = new \App\Filament\Staff\Pages\MyPayslip;
        $page->mount();
        $this->assertSame(1, $page->payslipsTotal);
        $this->assertCount(1, $page->payslips);
        $this->assertStringContainsString('10,000', $page->payslips[0]['net']);
    }

    public function test_v157_import_identity_guards_and_bangla_phone(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Imp V157');
        $exports = app(ExportImportService::class);
        $row = fn (array $extra) => array_merge([
            'name' => 'Good Name', 'email' => 'good157@example.com',
            'role' => 'social', 'employee_code' => '',
            'designation' => '', 'phone' => '',
        ], $extra);

        foreach ([
            ['name' => '---'],
            ['name' => 'A'],
            ['name' => "Good\nName"],
            ['designation' => "\u{200B}"],
            ['employee_code' => "\u{200B}"],
        ] as $bad) {
            $result = $exports->importDryRun($om, 'employees', [$row($bad)]);
            $this->assertSame(0, $result['ok'], json_encode($bad));
        }

        $result = $exports->importDryRun($om, 'employees', [
            $row(['phone' => '০১৭১২৩৪৫৬৭৮']),
        ]);
        $this->assertSame(1, $result['ok']);
    }
}
