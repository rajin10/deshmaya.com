<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Task;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V159 OM: structure demote, assignee-only submit, check-in payroll lock, twin lock. */
class V159OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v159_structure_change_demotes_approved_run(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Struct V159');
        $worker = $this->staff(StaffRole::Social, 'Worker Struct V159');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->subMonthNoOverflow()->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run);
        $this->assertSame('approved', $run->fresh()->status);

        // Structure bodlale approved run purono takay
        // release hobe na — draft e neme jabe.
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('draft', Payslip::where(
            'payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail()->status);
        $this->assertTrue(AuditLog::where('action', 'payroll.demoted')
            ->where('subject_id', $run->id)->exists());
    }

    public function test_v159_only_assignee_can_submit_proof(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Submit V159');
        $worker = $this->staff(StaffRole::Social, 'Worker Submit V159');
        $task = Task::create([
            'title' => 'Proof task V159', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'in_progress',
            'priority' => 'normal',
        ]);
        $tasks = app(TaskService::class);

        // OM nije proof submit kore nije QA approve parbe na.
        try {
            $tasks->transition($om, $task, 'submitted',
                ['proof_note' => 'OM proof V159']);
            $this->fail('Manager submit for assignee should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('assignee', $e->getMessage());
        }
        $this->assertSame('in_progress', $task->fresh()->status);

        $submitted = $tasks->transition($worker, $task->fresh(),
            'submitted', ['proof_note' => 'Worker proof V159']);
        $this->assertSame('submitted', $submitted->status);
    }

    public function test_v159_check_in_demotes_approved_payroll(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker CheckIn V159');
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = PayrollRun::create([
            'month' => $month, 'status' => 'approved',
            'total_net' => 26000,
        ]);
        AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'status' => 'absent',
        ]);

        $session = app(AttendanceService::class)->checkIn($worker);
        $this->assertNotNull($session?->check_in_at);
        // Absent -> present hole approved run draft hobe.
        $this->assertSame('draft', $run->fresh()->status);
    }

    public function test_v159_twin_run_second_approve_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Twin V159');
        $worker = $this->staff(StaffRole::Social, 'Worker Twin V159');
        $month = now('Asia/Dhaka')->subMonthNoOverflow()->format('Y-m');
        $first = PayrollRun::create([
            'month' => $month, 'status' => 'draft', 'total_net' => 10000,
        ]);
        // Exact month unique — legacy twin variant month e.
        $second = PayrollRun::create([
            'month' => str_replace('-', '/', $month),
            'status' => 'draft', 'total_net' => 10000,
        ]);
        foreach ([$first, $second] as $run) {
            Payslip::create([
                'payroll_run_id' => $run->id, 'user_id' => $worker->id,
                'basic' => 10000, 'net' => 10000, 'status' => 'draft',
            ]);
        }
        $payroll = app(PayrollService::class);
        $payroll->approveRun($om, $first);
        $this->assertSame('approved', $first->fresh()->status);

        try {
            $payroll->approveRun($om, $second);
            $this->fail('Twin approve should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('twin', $e->getMessage());
        }
        $this->assertSame('draft', $second->fresh()->status);
    }
}
