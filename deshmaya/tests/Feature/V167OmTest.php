<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\QaReview;
use App\Models\Task;
use App\Models\User;
use App\Services\ActionCentreService;
use App\Services\PayrollService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V167 OM: stale approve, dead payslip total, payroll twin, report cap. */
class V167OmTest extends TestCase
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

    public function test_v167_approve_stale_new_worker_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Stale V167');
        $workerA = $this->staff(StaffRole::Social, 'Worker A V167');
        $workerB = $this->staff(StaffRole::Social, 'Worker B V167');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $workerA, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);

        // Draft generate er pore basic bodlale approve hobe na.
        $payroll->saveStructure($om, $workerA, ['basic' => 27000]);
        try {
            $payroll->approveRun($om, $run);
            $this->fail('Stale basic approve holo.');
        } catch (\DomainException $e) {
            $this->assertSame(
                'Salary structure changed after generate. Regenerate payroll first.',
                $e->getMessage());
        }
        $this->assertSame('draft', $run->fresh()->status);

        // Regenerate er pore notun worker join korleo ek-i.
        $payroll->generateRun($om, $month);
        $payroll->saveStructure($om, $workerB, [
            'basic' => 20000, 'mode' => 'fixed',
        ]);
        try {
            $payroll->approveRun($om, $run->fresh());
            $this->fail('New worker chara approve holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'Regenerate payroll first', $e->getMessage());
        }

        $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run->fresh());
        $this->assertSame('approved', $run->fresh()->status);
    }

    public function test_v167_dead_payslip_not_in_total(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Dead V167');
        $workerA = $this->staff(StaffRole::Social, 'Worker Dead A V167');
        $workerB = $this->staff(StaffRole::Social, 'Worker Dead B V167');
        $workerC = $this->staff(StaffRole::Social, 'Worker Dead C V167');
        $payroll = app(PayrollService::class);
        foreach ([$workerA, $workerB] as $worker) {
            $payroll->saveStructure($om, $worker, [
                'basic' => 10000, 'mode' => 'fixed',
            ]);
        }
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $this->assertSame('20000.00', (string) $run->fresh()->total_net);

        // B er payslip dead — adjust/hold recompute e total
        // e dhukbe na, sudhu A er live taka.
        Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $workerB->id)
            ->update(['status' => 'cancelled']);
        $payslipA = Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $workerA->id)->firstOrFail();
        $payroll->adjustPayslip($om, $payslipA, 'bonus', 500, 'Bonus V167');
        $this->assertSame('10500.00', (string) $run->fresh()->total_net);

        $payroll->holdPayslip($om, $payslipA->fresh(), true);
        $this->assertSame('0.00', (string) $run->fresh()->total_net);
        $payroll->holdPayslip($om, $payslipA->fresh(), false);
        $this->assertSame('10500.00', (string) $run->fresh()->total_net);

        // Future-effective structure er dead kept payslip
        // regenerate e delete hobe, total eo dhukbe na.
        $payroll->saveStructure($om, $workerC, [
            'basic' => 7000, 'mode' => 'fixed',
            'effective_from' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $workerC->id,
            'basic' => 7000, 'net' => 7000, 'status' => 'unknown',
        ]);
        $payroll->generateRun($om, $month);
        $this->assertFalse(Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $workerC->id)->exists());
        // A 10500 (bonus shoho) + B 10000 abar draft.
        $this->assertSame('20500.00', (string) $run->fresh()->total_net);
    }

    public function test_v167_action_centre_payroll_twin_once(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Twin V167');
        $month = now('Asia/Dhaka')->format('Y-m');
        $prev = now('Asia/Dhaka')->subMonthNoOverflow()->format('Y-m');
        // Cholti month released, variant draft twin baki.
        PayrollRun::create(['month' => $month,
            'status' => 'released', 'total_net' => 10000]);
        PayrollRun::create(['month' => str_replace('-', '/', $month),
            'status' => 'draft', 'total_net' => 10000]);
        // Ager month draft + approved twin — ekta-i item.
        PayrollRun::create(['month' => $prev,
            'status' => 'draft', 'total_net' => 9000]);
        PayrollRun::create(['month' => str_replace('-', '/', $prev),
            'status' => 'approved', 'total_net' => 9000]);

        $result = app(ActionCentreService::class)->forUser($om);
        $payrollItems = collect($result['items'])
            ->where('type', 'payroll_draft')->values();
        $this->assertSame(1, $result['counts']['payroll_draft']);
        $this->assertCount(1, $payrollItems);
        $this->assertStringContainsString(
            'approved', $payrollItems[0]['title']);
    }

    public function test_v167_report_future_qa_not_counted(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Report V167');
        $task = Task::create([
            'title' => 'QA task V167', 'assigned_to' => $worker->id,
            'assigned_by' => $worker->id, 'status' => 'approved',
            'priority' => 'normal',
        ]);
        QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $worker->id,
            'decision' => 'approved', 'score' => 5,
        ]);
        $future = QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $worker->id,
            'decision' => 'rework', 'score' => 1,
        ]);
        $future->forceFill(['created_at' => now()->addHours(3)])->save();

        // Ajker attendance thakbe, future work_date bad.
        foreach ([
            now('Asia/Dhaka')->toDateString(),
            now('Asia/Dhaka')->addDay()->toDateString(),
        ] as $date) {
            AttendanceSession::create([
                'user_id' => $worker->id, 'work_date' => $date,
                'status' => 'present', 'late_minutes' => 0,
                'worked_minutes' => 480, 'break_minutes' => 0,
                'overtime_minutes' => 0,
            ]);
        }

        $report = app(ReportService::class);
        [$from, $to] = $report->periodRange('monthly');
        $quality = $report->quality($from, $to, $worker->id);
        $this->assertSame(1, $quality['reviews']);
        $this->assertSame(1, $quality['approved']);
        $attendance = $report->attendance($from, $to, $worker->id);
        $this->assertSame(1, $attendance['present_days']);
        $this->assertSame(480, $attendance['worked_minutes']);
    }
}
