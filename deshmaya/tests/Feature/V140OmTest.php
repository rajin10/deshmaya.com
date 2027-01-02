<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ApprovalRequest;
use App\Models\DailyUpdate;
use App\Models\LeaveRequest;
use App\Models\Task;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V140: OM/shared legacy casing + invisible text + demotion guard. */
class V140OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role): User
    {
        // One shared hash, V139OmTest pattern.
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create(['password' => $passwordHash]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function om(): User
    {
        return $this->staff(StaffRole::OperationManager);
    }

    public function test_v140_held_payslip_legacy_casing_stays_held_on_regenerate(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::ContentLead);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000, 'mode' => 'fixed']);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertNotNull($payslip);

        // Legacy row: casing variant direct DB te (model hook nai).
        DB::table('payslips')->where('id', $payslip->id)
            ->update(['status' => 'Held']);

        $rerun = $payroll->generateRun($om, $month);
        $this->assertSame('held', $payslip->fresh()->status);
        // Held taka total_net e dhukbe na (ekmatro payslip).
        $this->assertSame('0.00', (string) $rerun->fresh()->total_net);
    }

    public function test_v140_released_run_legacy_casing_regenerate_throws(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::ContentLead);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000, 'mode' => 'fixed']);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        DB::table('payroll_runs')->where('id', $run->id)
            ->update(['status' => 'Released']);

        $this->expectException(\DomainException::class);
        $payroll->generateRun($om, $month);
    }

    public function test_v140_sales_demotion_blocked_with_open_buyer_contact_task(): void
    {
        $om = $this->om();
        $sales = $this->staff(StaffRole::SalesManager);
        $task = Task::create([
            'title' => 'Follow up buyer',
            'brief' => 'Buyer email buyer@example.com',
            'assigned_to' => $sales->id,
            'assigned_by' => $om->id,
            'status' => 'in_progress',
            'priority' => 'normal',
        ]);

        $this->actingAs($om)->post(route('employees.update', $sales), [
            'role' => StaffRole::BusinessDevelopment->value,
            'reason' => 'Move to BD',
            'password' => 'secret-password',
        ])->assertSessionHas('control_error');
        $this->assertSame(StaffRole::SalesManager, $sales->fresh()->role);

        // Contact task sore gele demotion cholbe.
        $task->delete();
        $this->actingAs($om)->post(route('employees.update', $sales), [
            'role' => StaffRole::BusinessDevelopment->value,
            'reason' => 'Move to BD',
            'password' => 'secret-password',
        ])->assertSessionHas('control_status');
        $this->assertSame(StaffRole::BusinessDevelopment, $sales->fresh()->role);
    }

    public function test_v140_legacy_pending_leave_syncs_on_mirror_approve(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $day = now('Asia/Dhaka')->addDay()->toDateString();
        $leave = LeaveRequest::create([
            'user_id' => $worker->id,
            'type' => 'casual',
            'from_date' => $day,
            'to_date' => $day,
            'reason' => 'Family work',
            'status' => 'Pending',
        ]);
        $mirror = ApprovalRequest::create([
            'type' => 'leave',
            'title' => 'Leave '.$day.' to '.$day.' (Casual)',
            'requester_id' => $worker->id,
            'status' => 'Pending',
            'payload' => ['leave_request_id' => $leave->id],
        ]);

        app(ApprovalService::class)->decide($om, $mirror, 'approved');

        $this->assertSame('approved', $mirror->fresh()->status);
        $this->assertSame('approved', $leave->fresh()->status);
    }

    public function test_v140_team_dashboard_array_date_and_legacy_statuses(): void
    {
        $user = $this->staff(StaffRole::TeamMember);
        $task = Task::create([
            'title' => 'Legacy casing task',
            'assigned_to' => $user->id,
            'status' => 'in_progress',
            'priority' => 'high',
            'due_at' => now('Asia/Dhaka')->setTime(18, 0)->setTimezone('UTC'),
        ]);
        // Model saving hook canonical kore, tai legacy row DB diye.
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => 'In_Progress']);
        DailyUpdate::create([
            'user_id' => $user->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'plan' => 'Plan text',
            'done' => 'Done text',
            'blockers' => 'None',
            'status' => 'Submitted',
        ]);

        $this->actingAs($user)->get('/team?date[]=x')
            ->assertOk()
            // In_Progress task e proof + submit option dekhabe.
            ->assertSee('Proof link (for Review)')
            ->assertSee('Review / Complete')
            // Submitted daily read-only, editable form na.
            ->assertSee('Submitted. Waiting for OM review', false)
            ->assertDontSee('Send update');
    }

    public function test_v140_role_overview_array_all_param_ok(): void
    {
        $sales = $this->staff(StaffRole::SalesManager);

        $this->actingAs($sales)->get('/sales?all[]=x')->assertOk();
        $this->actingAs($sales)->get('/sales?all=1')->assertOk();
    }

    public function test_v140_invisible_brief_rejected_and_checklist_line_filtered(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        // U+202E TrimStrings kate na, TextGuard visible dhore.
        $invisible = "\u{202E}";

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Real task',
            'assigned_to' => $worker->id,
            'brief' => $invisible,
        ])->assertSessionHasErrors('brief');
        $this->assertSame(0, Task::count());

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Real task',
            'assigned_to' => $worker->id,
            'brief' => 'Do the work',
            'checklist' => "First step\n".$invisible,
        ])->assertSessionHas('task_status');
        $task = Task::firstOrFail();
        $this->assertSame(['First step'],
            $task->checklist->pluck('label')->all());
    }

    public function test_v140_role_removed_progress_update_rejected(): void
    {
        $worker = $this->staff(StaffRole::Social);
        $task = Task::create([
            'title' => 'Progress task',
            'assigned_to' => $worker->id,
            'status' => 'in_progress',
            'priority' => 'normal',
            'progress_percent' => 10,
        ]);
        $worker->forceFill(['role' => null])->save();

        $this->actingAs($worker)->post(route('tasks.transition', $task), [
            'status' => 'in_progress',
            'progress' => 50,
        ])->assertSessionHas('task_error',
            'Your role was removed. Ask Operation Manager.');
        $this->assertSame(10, (int) $task->fresh()->progress_percent);
    }
}
