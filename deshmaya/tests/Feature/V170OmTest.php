<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\OvertimeRequest;
use App\Models\Payslip;
use App\Models\Task;
use App\Models\User;
use App\Services\PayrollService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V170 OM: task dedupe path/start, payroll stale OT input. */
class V170OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v170_task_dedupe_sees_file_path_and_start(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Task V170');
        $worker = $this->staff(StaffRole::Social, 'Worker Task V170');
        $tasks = app(TaskService::class);
        $data = ['title' => 'Photo check V170',
            'assigned_to' => $worker->id];
        $asset = fn (string $path) => [[
            'type' => 'file', 'title' => 'Photo V170', 'path' => $path,
        ]];

        $first = $tasks->assign($om, $data, $asset('task-assets/a.jpg'));
        // Hubhu double-submit ek-i task-i ferot.
        $again = $tasks->assign($om, $data, $asset('task-assets/a.jpg'));
        $this->assertSame($first->id, $again->id);
        // Corrected file hole notun task, file hariye jabe na.
        $fixed = $tasks->assign($om, $data, $asset('task-assets/b.jpg'));
        $this->assertNotSame($first->id, $fixed->id);
        $this->assertSame('task-assets/b.jpg',
            $fixed->assets->first()->path);
        // Planned start alada holeo notun task.
        $later = $tasks->assign($om, $data + [
            'planned_start_at' => now()->addDay()->format('Y-m-d H:i:s'),
        ], $asset('task-assets/a.jpg'));
        $this->assertNotSame($first->id, $later->id);
        $this->assertSame(3, Task::count());
    }

    public function test_v170_approve_blocked_when_ot_changed(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM OT V170');
        $worker = $this->staff(StaffRole::Social, 'Worker OT V170');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
            'overtime_rate_per_hour' => 100,
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);

        // Draft generate er pore OT approve — purono payslip
        // approve hobe na, regenerate lagbe.
        OvertimeRequest::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => 120, 'reason' => 'Extra V170',
            'status' => 'approved',
        ]);
        try {
            $payroll->approveRun($om, $run);
            $this->fail('Stale OT payslip approve holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'Regenerate payroll first', $e->getMessage());
        }
        $this->assertSame('draft', $run->fresh()->status);

        $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run->fresh());
        $this->assertSame('approved', $run->fresh()->status);
        $this->assertSame(120, (int) Payslip::where(
            'payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->value('overtime_minutes'));
    }
}
