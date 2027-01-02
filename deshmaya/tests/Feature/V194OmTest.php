<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\Payslip;
use App\Models\SalaryAdjustment;
use App\Models\Task;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\DailyUpdateService;
use App\Services\PayrollService;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V194 OM: held payslip regenerate, deactivated daily author, negative adjustment, live break clamp, progress payload. */
class V194OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v194_held_payslip_not_deleted_on_regenerate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Held V194');
        $a = $this->staff(StaffRole::Creative, 'Held A V194');
        $b = $this->staff(StaffRole::Creative, 'Held B V194');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $a, ['basic' => 30000]);
        $payroll->saveStructure($om, $b, ['basic' => 30000]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $slipA = $run->payslips->firstWhere('user_id', $a->id);
        $payroll->holdPayslip($om, $slipA);
        $payroll->saveStructure($om, $a,
            ['basic' => 30000, 'is_active' => false]);

        // Held salary chupchap muche jabe na — regenerate
        // atke OM ke janabe, row thakbe.
        try {
            $payroll->generateRun($om, $month);
            $this->fail('Held payslip regenerate e atkano uchit chilo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsStringIgnoringCase(
                'held', $e->getMessage());
        }
        $this->assertDatabaseHas('payslips',
            ['user_id' => $a->id, 'status' => 'held']);
        $this->assertSame(2, Payslip::count());
    }

    public function test_v194_deactivated_author_daily_update_still_reviewable(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Daily V194');
        $staff = $this->staff(StaffRole::Creative, 'Gone Daily V194');
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $old = DailyUpdate::create([
            'user_id' => $staff->id, 'work_date' => $yesterday,
            'plan' => 'Plan V194', 'done' => 'Done V194',
            'status' => 'submitted', 'submitted_at' => now()->subDay(),
        ]);
        $staff->forceFill(['is_active' => false])->save();

        $service = app(DailyUpdateService::class);
        $this->assertSame(1, $service->pendingOlderTotal());
        $this->assertContains($old->id,
            $service->pendingOlder()->pluck('id')->all());

        // Correction chaoyar pore author chole gele row
        // chirodin atke thakbe na — OM close korte parbe.
        $service->review($om, $old, 'needs_correction', 'Fix V194');
        $service->review($om, $old->fresh(), 'approved');
        $this->assertSame('approved', $old->fresh()->status);
    }

    public function test_v194_negative_deduction_adjustment_clamped(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Neg V194');
        $worker = $this->staff(StaffRole::Creative, 'Worker Neg V194');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker,
            ['basic' => 30000, 'mode' => 'fixed']);
        $adj = SalaryAdjustment::create([
            'user_id' => $worker->id, 'type' => 'deduction',
            'amount' => -5000, 'reason' => 'Legacy V194',
            'created_by' => $om->id,
        ]);
        $adj->forceFill(['payroll_month' => now('Asia/Dhaka')
            ->format('Y-m')])->save();

        $run = $payroll->generateRun($om,
            now('Asia/Dhaka')->format('Y-m'));
        $slip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('0.00', (string) $slip->deductions);
        $this->assertSame('30000.00', (string) $slip->net);
    }

    public function test_v194_live_break_before_check_in_not_subtracted(): void
    {
        Carbon::setTestNow(Carbon::parse(
            '2027-01-14 14:00:00', 'Asia/Dhaka'));
        try {
            $om = $this->staff(StaffRole::OperationManager, 'OM Live V194');
            $worker = $this->staff(StaffRole::Creative, 'Worker Live V194');
            $session = AttendanceSession::create([
                'user_id' => $worker->id, 'work_date' => '2027-01-14',
                'check_in_at' => Carbon::parse(
                    '2027-01-14 09:00:00', 'Asia/Dhaka')
                    ->setTimezone(config('app.timezone', 'UTC')),
                'status' => 'present',
            ]);
            AttendanceBreak::create([
                'attendance_session_id' => $session->id,
                'started_at' => Carbon::parse(
                    '2027-01-14 10:00:00', 'Asia/Dhaka')
                    ->setTimezone(config('app.timezone', 'UTC')),
                'ended_at' => Carbon::parse(
                    '2027-01-14 11:00:00', 'Asia/Dhaka')
                    ->setTimezone(config('app.timezone', 'UTC')),
            ]);

            // Check-in 12:00 e correction: 10-11 break window
            // er baire, worked 120, break 0.
            $this->actingAs($om)->post(route('attendance.correct'), [
                'user_id' => $worker->id, 'work_date' => '2027-01-14',
                'check_in_at' => '2027-01-14T12:00',
                'reason' => 'Check-in fix V194',
            ])->assertSessionMissing('attendance_error');

            $fresh = $session->fresh();
            $this->assertSame(120, (int) $fresh->worked_minutes);
            $this->assertSame(0, (int) $fresh->break_minutes);
            $this->assertSame(120, app(AttendanceService::class)
                ->liveWorkedMinutes($fresh->load('breaks')));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_v194_progress_payload_cannot_defeat_rework_qa(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Prog V194');
        $worker = $this->staff(StaffRole::Creative, 'Worker Prog V194');
        $task = Task::create([
            'title' => 'Progress V194', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'proof_type' => 'note', 'proof_note' => 'Done V194',
            'progress_percent' => 100, 'submitted_at' => now(),
        ]);
        $service = app(TaskService::class);

        $qa = $service->transition($om, $task, 'qa_review',
            ['progress' => 0]);
        $this->assertSame(100, (int) $qa->progress_percent);

        $rework = $service->transition($om, $qa, 'rework',
            ['reason' => 'Fix V194', 'progress' => 100]);
        $this->assertLessThan(100, (int) $rework->progress_percent);
    }
}
