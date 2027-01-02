<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\LeaveRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use App\Services\ReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V166 OM: new-worker demote, structure no-op, span cap, report filter. */
class V166OmTest extends TestCase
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

    public function test_v166_new_worker_structure_demotes_approved_run(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM New Worker V166');
        $workerA = $this->staff(StaffRole::Social, 'Worker A V166');
        $workerB = $this->staff(StaffRole::Social, 'Worker B V166');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $workerA, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run);
        $this->assertSame('approved', $run->fresh()->status);

        // Notun join kora B er payslip approved run e nai —
        // tobuo structure save e run demote hobe, na hole
        // release e B salary miss kore month lock hoto.
        $payroll->saveStructure($om, $workerB, [
            'basic' => 20000, 'mode' => 'fixed',
        ]);
        $this->assertSame('draft', $run->fresh()->status);

        $payroll->generateRun($om, $month);
        $this->assertTrue(Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $workerB->id)->exists());
    }

    public function test_v166_same_structure_resave_is_noop(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Noop V166');
        $worker = $this->staff(StaffRole::Social, 'Worker Noop V166');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'allowances_total' => 2000,
            'mode' => 'fixed',
        ]);
        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $payroll->approveRun($om, $run);

        // Form prefill hubohu ek-i value re-save — demote na.
        $payroll->saveStructure($om, $worker, [
            'basic' => '26000.00', 'allowances_total' => 2000,
            'mode' => 'fixed',
        ]);
        $this->assertSame('approved', $run->fresh()->status);

        // Asol bodol hole demote ekhono hobe.
        $payroll->saveStructure($om, $worker, [
            'basic' => 27000, 'allowances_total' => 2000,
            'mode' => 'fixed',
        ]);
        $this->assertSame('draft', $run->fresh()->status);
    }

    public function test_v166_correction_over_24h_span_rejected(): void
    {
        config(['dashboard.attendance.weekly_off' => []]);
        $om = $this->staff(StaffRole::OperationManager, 'OM Span V166');
        $worker = $this->staff(StaffRole::Social, 'Worker Span V166');
        $day = now('Asia/Dhaka')->subDays(2)->toDateString();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $day,
            'check_in_at' => $day.' 04:00:00',
            'check_out_at' => $day.' 12:00:00',
            'status' => 'present', 'late_minutes' => 0,
            'worked_minutes' => 480, 'break_minutes' => 0,
            'overtime_minutes' => 0,
        ]);

        // Check-out porer din 18:00 — 33 ghonta span.
        $result = app(AttendanceService::class)->correct(
            $session, $om, [
                'check_in_at' => Carbon::parse($day.' 10:00', 'Asia/Dhaka'),
                'check_out_at' => Carbon::parse($day.' 18:00', 'Asia/Dhaka')
                    ->addDay(),
                'status' => 'present',
            ], 'Date bhul V166');
        $this->assertNull($result);
        $this->assertSame(480, (int) $session->fresh()->worked_minutes);
    }

    public function test_v166_report_absent_late_excludes_off_and_leave(): void
    {
        config(['dashboard.attendance.weekly_off' => ['Friday']]);
        $worker = $this->staff(StaffRole::Social, 'Worker Report V166');
        // 2026-12-04 Friday, 05 Saturday, 06 Sunday, 07 Monday.
        foreach ([
            ['2026-12-04', 'absent'],   // weekly off — count na
            ['2026-12-05', 'late'],     // approved leave — count na
            ['2026-12-06', 'late'],     // asol late
            ['2026-12-07', 'absent'],   // asol absent
        ] as [$date, $status]) {
            AttendanceSession::create([
                'user_id' => $worker->id, 'work_date' => $date,
                'status' => $status, 'late_minutes' => 0,
                'worked_minutes' => 0, 'break_minutes' => 0,
                'overtime_minutes' => 0,
            ]);
        }
        LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'paid',
            'from_date' => '2026-12-05', 'to_date' => '2026-12-05',
            'reason' => 'Leave V166', 'status' => 'approved',
        ]);

        $report = app(ReportService::class)->attendance(
            Carbon::parse('2026-12-01', 'Asia/Dhaka'),
            Carbon::parse('2026-12-31', 'Asia/Dhaka'),
            $worker->id);
        $this->assertSame(1, $report['absent_days']);
        $this->assertSame(1, $report['late_days']);
    }
}
