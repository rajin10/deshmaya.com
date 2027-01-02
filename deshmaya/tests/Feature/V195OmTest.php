<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\DailyUpdate;
use App\Models\OvertimeRequest;
use App\Models\SalaryAdvance;
use App\Models\SalaryStructure;
use App\Models\Task;
use App\Models\User;
use App\Services\DailyUpdateService;
use App\Services\PayrollService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V195 OM: negative structure, blank advance, negative OT, blank task counts, deactivated daily today. */
class V195OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v195_negative_structure_fields_clamped(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Neg V195');
        $a = $this->staff(StaffRole::Creative, 'Neg A V195');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $a, ['basic' => 30000]);
        DB::table('salary_structures')->where('user_id', $a->id)
            ->update(['deductions_total' => -5000,
                'allowances_total' => -2000]);

        // Legacy negative deduction net gross er upore
        // tulte parbe na, negative allowance gross komabe na.
        $run = $payroll->generateRun($om,
            now('Asia/Dhaka')->format('Y-m'));
        $slip = $run->payslips->firstWhere('user_id', $a->id);
        $this->assertSame('0.00', (string) $slip->deductions);
        $this->assertSame('0.00', (string) $slip->allowances);
        $this->assertSame('30000.00', (string) $slip->net);
    }

    public function test_v195_blank_status_advance_outstanding_and_cancel(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Adv V195');
        $a = $this->staff(StaffRole::Creative, 'Adv A V195');
        $advance = SalaryAdvance::create([
            'user_id' => $a->id, 'amount' => 5000,
            'given_at' => now()->subDay(), 'reason' => 'Test V195',
            'status' => 'outstanding', 'adjusted_amount' => 0,
            'created_by' => $om->id,
        ]);
        DB::table('salary_advances')->where('id', $advance->id)
            ->update(['status' => '']);

        // Blank status = outstanding — total e gonbe,
        // cancel o cholbe, chirodin atke thakbe na.
        $payroll = app(PayrollService::class);
        $this->assertSame('5000.00',
            $payroll->advanceOutstandingTotal());
        $cancelled = $payroll->cancelAdvance($om,
            $advance->fresh(), 'Blank status cleanup V195');
        $this->assertSame('cancelled', $cancelled->status);
    }

    public function test_v195_negative_overtime_minutes_clamped(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM OT V195');
        $a = $this->staff(StaffRole::Creative, 'OT A V195');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $a,
            ['basic' => 30000, 'overtime_rate_per_hour' => 100]);
        OvertimeRequest::create([
            'user_id' => $a->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => 60, 'reason' => 'Test V195',
            'status' => 'approved', 'decided_by' => $om->id,
        ]);
        DB::table('overtime_requests')->where('user_id', $a->id)
            ->update(['minutes' => -600]);

        $run = $payroll->generateRun($om,
            now('Asia/Dhaka')->format('Y-m'));
        $slip = $run->payslips->firstWhere('user_id', $a->id);
        $this->assertSame(0, (int) $slip->overtime_minutes);
        $this->assertSame('30000.00', (string) $slip->net);
    }

    public function test_v195_blank_status_task_in_counts_and_monitor(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Task V195');
        $a = $this->staff(StaffRole::Creative, 'Task A V195');
        $task = Task::create([
            'title' => 'Blank overdue V195', 'assigned_to' => $a->id,
            'assigned_by' => $om->id, 'status' => 'new',
            'due_at' => now()->subDay(),
            'planned_start_at' => now()->subDay(),
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => '']);

        // Blank = new sob jaygay — overdue count, monitor,
        // open load e dekhabe, OM er chokher arale na.
        $service = app(TaskService::class);
        $this->assertSame(1, $service->counts()['overdue']);
        $monitor = $service->todayMonitor();
        $this->assertContains($task->id,
            $monitor['overdue']->pluck('id')->all());
        $this->assertContains($task->id,
            $monitor['not_started']->pluck('id')->all());
        $this->assertSame(1,
            (int) ($service->openLoadByUser()[$a->id] ?? 0));
    }

    public function test_v195_deactivated_author_today_and_old_correction_visible(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Daily V195');
        $a = $this->staff(StaffRole::Creative, 'Daily A V195');
        $today = DailyUpdate::create([
            'user_id' => $a->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'plan' => 'Plan V195', 'done' => 'Done V195',
            'status' => 'submitted', 'submitted_at' => now(),
        ]);
        $old = DailyUpdate::create([
            'user_id' => $a->id,
            'work_date' => now('Asia/Dhaka')->subDays(3)->toDateString(),
            'plan' => 'Old plan V195', 'done' => 'Old done V195',
            'status' => 'needs_correction',
            'submitted_at' => now()->subDays(3),
        ]);
        $a->forceFill(['is_active' => false])->save();

        // Ajker submitted row team list e review kora jabe,
        // purono needs_correction pending list e asbe.
        $service = app(DailyUpdateService::class);
        $teamIds = collect($service->teamForDate())
            ->map(fn ($row) => $row['update']?->id)->all();
        $this->assertContains($today->id, $teamIds);
        $this->assertContains($old->id,
            $service->pendingOlder()->pluck('id')->all());
        $this->assertSame(1, $service->pendingOlderTotal());
    }
}
