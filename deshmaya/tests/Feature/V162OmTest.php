<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\LeaveRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use App\Services\ExportImportService;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V162 OM: draft payroll, import lock, advance, future salary, self-correct, stale none. */
class V162OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v162_draft_payroll_allows_checkin_and_leave_decide(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Draft V162');
        $worker = $this->staff(StaffRole::Social, 'Worker Draft V162');
        $other = $this->staff(StaffRole::Social, 'Other Draft V162');
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'draft',
        ]);

        // Draft mane released na — check-in atkabe na.
        $session = app(AttendanceService::class)->checkIn($worker);
        $this->assertNotNull($session?->check_in_at);

        $date = now('Asia/Dhaka')->startOfMonth()->toDateString();
        $leave = LeaveRequest::create([
            'user_id' => $other->id, 'type' => 'casual',
            'from_date' => $date, 'to_date' => $date,
            'reason' => 'Family V162', 'status' => 'pending',
        ]);
        app(ApprovalService::class)->decideLeave($om, $leave, 'approved');
        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame('draft', $run->fresh()->status);
    }

    protected function importSession(User $worker, string $date): AttendanceSession
    {
        return AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $date,
            'check_in_at' => Carbon::parse($date.' 09:05', 'Asia/Dhaka')->utc(),
            'check_out_at' => Carbon::parse($date.' 18:00', 'Asia/Dhaka')->utc(),
            'status' => 'present', 'worked_minutes' => 535,
            'late_minutes' => 0, 'break_minutes' => 0,
            // 535 worked - 480 standard = 55 OT (formula
            // onujayi stored value; 0 thakle identical
            // re-import o derived-change bole lock e atke).
            'overtime_minutes' => 55,
        ]);
    }

    public function test_v162_attendance_import_released_month_blocked_unchanged(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Imp Rel V162');
        $worker = $this->staff(StaffRole::Social, 'Worker Imp Rel V162');
        $month = now('Asia/Dhaka')->subMonthNoOverflow()->format('Y-m');
        $date = $month.'-10';
        $session = $this->importSession($worker, $date);
        PayrollRun::create(['month' => $month, 'status' => 'released']);
        $exports = app(ExportImportService::class);
        $changed = ['email' => $worker->email, 'date' => $date,
            'check_in' => '08:55', 'check_out' => '18:00',
            'status' => 'present'];

        $dry = $exports->importDryRun($om, 'attendance', [$changed]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('already released',
            implode(' ', $dry['errors']));

        $done = $exports->importConfirm($om, 'attendance', [$changed]);
        $this->assertSame(1, $done['skipped']);
        $this->assertStringContainsString('already released',
            implode(' ', $done['errors']));
        $this->assertSame('09:05', $session->fresh()->check_in_at
            ->copy()->setTimezone('Asia/Dhaka')->format('H:i'));
        $this->assertSame(535, (int) $session->fresh()->worked_minutes);

        // Hubohu re-import e effective value bodlay na — cholbe.
        $same = ['email' => $worker->email, 'date' => $date,
            'check_in' => '09:05', 'check_out' => '18:00',
            'status' => 'present'];
        $done = $exports->importConfirm($om, 'attendance', [$same]);
        $this->assertSame(1, $done['updated']);
        $this->assertSame([], $done['errors']);
    }

    public function test_v162_attendance_import_approved_month_demotes_on_confirm_only(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Imp App V162');
        $worker = $this->staff(StaffRole::Social, 'Worker Imp App V162');
        $month = now('Asia/Dhaka')->subMonthNoOverflow()->format('Y-m');
        $date = $month.'-10';
        $session = $this->importSession($worker, $date);
        $run = PayrollRun::create(['month' => $month, 'status' => 'approved']);
        $exports = app(ExportImportService::class);
        $row = ['email' => $worker->email, 'date' => $date,
            'check_in' => '08:55', 'check_out' => '18:00',
            'status' => 'present'];

        // Dry-run read-only — approved run demote hobe na.
        $dry = $exports->importDryRun($om, 'attendance', [$row]);
        $this->assertSame([], $dry['errors']);
        $this->assertSame('approved', $run->fresh()->status);

        $done = $exports->importConfirm($om, 'attendance', [$row]);
        $this->assertSame(1, $done['updated']);
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('08:55', $session->fresh()->check_in_at
            ->copy()->setTimezone('Asia/Dhaka')->format('H:i'));
    }

    public function test_v162_advance_after_approve_demotes_and_regenerate_reserves(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Adv V162');
        $worker = $this->staff(StaffRole::Social, 'Worker Adv V162');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run);
        $this->assertSame('approved', $run->fresh()->status);

        $payroll->createAdvance($om, $worker, 5000, 'Advance V162');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('draft', Payslip::where(
            'payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail()->status);

        $payroll->generateRun($om, $month);
        $this->assertSame('5000.00', (string) Payslip::where(
            'payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail()
            ->advance_adjusted);
    }

    public function test_v162_future_effective_structure_keeps_approved_run_and_payslip(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Future V162');
        $worker = $this->staff(StaffRole::Social, 'Worker Future V162');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->subMonthNoOverflow()->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run);
        $this->assertSame('approved', $run->fresh()->status);

        $payroll->saveStructure($om, $worker, [
            'basic' => 30000,
            'effective_from' => now('Asia/Dhaka')
                ->addMonthNoOverflow()->startOfMonth()->toDateString(),
        ]);
        // Ager month e notun structure projojjo na.
        $this->assertSame('approved', $run->fresh()->status);

        $payroll->generateRun($om, $month);
        $payslip = Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->first();
        $this->assertNotNull($payslip);
        $this->assertSame('26000.00', (string) $payslip->basic);
        $this->assertSame((string) $payslip->net,
            (string) $run->fresh()->total_net);
    }

    public function test_v162_om_cannot_self_correct_when_another_om_exists(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Self V162');
        $om2 = $this->staff(StaffRole::OperationManager, 'OM Other V162');
        $session = AttendanceSession::create([
            'user_id' => $om->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(2), 'status' => 'present',
        ]);
        $attendance = app(AttendanceService::class);

        $result = $attendance->correct($session->fresh(), $om,
            ['status' => 'half_day'], 'Fix own V162');
        $this->assertNull($result);
        $this->assertStringContainsString('own attendance',
            (string) $attendance->lastCorrectionError);
        $this->assertSame('present', $session->fresh()->status);

        // Onno OM korle cholbe.
        $result = $attendance->correct($session->fresh(), $om2,
            ['status' => 'half_day'], 'Fix by other V162');
        $this->assertNotNull($result);
        $this->assertSame('half_day', $session->fresh()->status);
    }

    public function test_v162_sole_om_can_self_correct(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Sole V162');
        $session = AttendanceSession::create([
            'user_id' => $om->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(2), 'status' => 'present',
        ]);

        $result = app(AttendanceService::class)->correct(
            $session->fresh(), $om, ['status' => 'half_day'],
            'Fix own sole V162');
        $this->assertNotNull($result);
        $this->assertSame('half_day', $session->fresh()->status);
    }

    public function test_v162_stale_none_stamp_cannot_erase_checkin_but_create_works(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM None V162');
        $worker = $this->staff(StaffRole::Social, 'Worker None V162');
        $today = now('Asia/Dhaka')->toDateString();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $today,
            'check_in_at' => now()->subHours(2), 'status' => 'present',
        ]);

        // Form kholar somoy row chilo na, ekhon check-in ache.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $today,
            'check_in_at' => '', 'check_out_at' => '',
            'status' => 'absent', 'reason' => 'Stale absent V162',
            'expected_updated_at' => 'none',
        ])->assertSessionHas('attendance_error', fn ($m) =>
            str_contains((string) $m, 'Refresh'));
        $this->assertNotNull($session->fresh()->check_in_at);
        $this->assertSame('present', $session->fresh()->status);

        // Row ekhono na thakle 'none' diye normal create cholbe.
        $other = $this->staff(StaffRole::Social, 'Other None V162');
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $other->id, 'work_date' => $today,
            'check_in_at' => '', 'check_out_at' => '',
            'status' => 'absent', 'reason' => 'Mark absent V162',
            'expected_updated_at' => 'none',
        ])->assertSessionHas('attendance_status');
        $created = AttendanceSession::where('user_id', $other->id)
            ->whereDate('work_date', $today)->first();
        $this->assertNotNull($created);
        $this->assertSame('absent', $created->status);
    }
}
