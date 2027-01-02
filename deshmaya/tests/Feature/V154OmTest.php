<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Task;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ExportImportService;
use App\Services\PayrollService;
use App\Services\ReportService;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V154 OM: bool ID, variant month, future task, cancelled run, night import, admin scorecard. */
class V154OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v154_bool_and_float_ids_are_422(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Bool V154');

        // JSON true/1.0 age integer rule e 1 hoye user 1 boshto.
        $this->actingAs($om)->postJson(route('salary.structures.store'), [
            'user_id' => true, 'basic' => 10000,
        ])->assertStatus(422)->assertJsonValidationErrors('user_id');
        // postJson 1.0 ke json_encode e 1 baniye dey — raw
        // JSON body tei float literal pathate hobe.
        $this->call('POST', route('tasks.store'), [], [], [],
            ['CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json'],
            '{"title":"Bool task V154","assigned_to":1.0}')
            ->assertStatus(422)->assertJsonValidationErrors('assigned_to');
        $this->postJson(route('overtime-requests.store'), [
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('minutes');
        $this->postJson(route('conversations.direct'), [
            'user_id' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->call('POST', route('attendance.correct'), [], [], [],
            ['CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json'],
            '{"user_id":1.0,"work_date":"'
                .now('Asia/Dhaka')->subDay()->toDateString()
                .'","status":"present","reason":"Bool check V154"}')
            ->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->assertDatabaseCount('tasks', 0);
        $this->assertSame(0, AttendanceSession::count());
    }

    public function test_v154_variant_month_released_blocks_overtime_approve(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Var V154');
        $worker = $this->staff(StaffRole::Social, 'Worker Var V154');
        $prev = now('Asia/Dhaka')->subMonth();
        PayrollRun::create(['month' => $prev->format('Y/m'),
            'status' => 'released', 'total_net' => 10000]);
        $ot = OvertimeRequest::create([
            'user_id' => $worker->id,
            'work_date' => $prev->copy()->startOfMonth()
                ->addDays(9)->toDateString(),
            'minutes' => 60, 'status' => 'pending',
        ]);

        try {
            app(ApprovalService::class)->decideOvertime($om, $ot, 'approved');
            $this->fail('Variant released month e OT approve holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already released', $e->getMessage());
        }
        $this->assertSame('pending', $ot->fresh()->status);
    }

    public function test_v154_variant_month_in_report_export_and_current_run(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Rep V154');
        $worker = $this->staff(StaffRole::Social, 'Worker Rep V154');
        $prev = now('Asia/Dhaka')->subMonth();
        $run = PayrollRun::create(['month' => $prev->format('Y/m'),
            'status' => 'released', 'total_net' => 12345]);
        Payslip::create(['payroll_run_id' => $run->id,
            'user_id' => $worker->id, 'basic' => 12345,
            'net' => 12345, 'status' => 'released']);

        $report = app(ReportService::class)->payroll(
            $prev->copy()->startOfMonth(), $prev->copy()->endOfMonth());
        $this->assertSame(1, $report['runs']);
        $this->assertSame('12345.00', $report['released_total']);

        [, $rows] = app(ExportImportService::class)->dataset(
            $om, 'payslips',
            $prev->copy()->startOfMonth()->toDateString(),
            $prev->copy()->endOfMonth()->toDateString());
        $this->assertCount(1, $rows);

        // Cholti month e draft age banano, released pore —
        // currentRun released tai dekhabe.
        $nowDhaka = now('Asia/Dhaka');
        PayrollRun::create(['month' => $nowDhaka->format('Y-m'),
            'status' => 'draft', 'total_net' => 1]);
        $released = PayrollRun::create([
            'month' => $nowDhaka->format('Y/m'),
            'status' => 'released', 'total_net' => 2]);
        $this->assertSame($released->id,
            app(PayrollService::class)->currentRun()?->id);
    }

    public function test_v154_future_task_hidden_and_reassign_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Fut V154');
        $worker = $this->staff(StaffRole::Social, 'Worker Fut V154');
        $other = $this->staff(StaffRole::Creative, 'Other Fut V154');
        $task = Task::create(['title' => 'Future task V154',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'blocked', 'priority' => 'normal',
            'due_at' => now()->subHour()]);
        $task->forceFill(['created_at' => now()->addDay()])->save();

        $tasks = app(TaskService::class);
        $this->assertCount(0, $tasks->myTasks($worker));
        $this->assertSame(0, $tasks->myTasksCount($worker));
        $this->assertSame(0, $tasks->counts()['blocked']);
        $this->assertSame(0, $tasks->counts()['overdue']);
        $this->assertCount(0, $tasks->todayMonitor()['overdue']);
        $report = app(ReportService::class)->tasks(
            now('Asia/Dhaka')->startOfMonth(),
            now('Asia/Dhaka')->endOfMonth(), $worker->id);
        $this->assertSame(0, $report['open']);
        $this->assertSame(0, $report['overdue']);
        $this->assertSame(0, $report['blocked']);

        try {
            $tasks->reassign($om, $task, ['assigned_to' => $other->id]);
            $this->fail('Future task reassign holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }
        $this->assertSame($worker->id, (int) $task->fresh()->assigned_to);
    }

    public function test_v154_cancelled_run_approve_and_generate_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Can V154');
        $worker = $this->staff(StaffRole::Social, 'Worker Can V154');
        $month = now('Asia/Dhaka')->subMonth()->format('Y-m');
        $run = PayrollRun::create(['month' => $month,
            'status' => 'cancelled', 'total_net' => 10000]);
        Payslip::create(['payroll_run_id' => $run->id,
            'user_id' => $worker->id, 'basic' => 10000,
            'net' => 10000, 'status' => 'draft']);
        $payroll = app(PayrollService::class);

        try {
            $payroll->approveRun($om, $run);
            $this->fail('Cancelled run approve holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cancelled', $e->getMessage());
        }
        try {
            $payroll->generateRun($om, $month);
            $this->fail('Cancelled run generate e draft holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cancelled', $e->getMessage());
        }
        $this->assertSame('cancelled', $run->fresh()->status);
    }

    public function test_v154_night_shift_import_and_status_only_row(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Night V154');
        $worker = $this->staff(StaffRole::Social, 'Worker Night V154');
        $date = now('Asia/Dhaka')->subDays(2)->toDateString();
        $exports = app(ExportImportService::class);
        $row = ['email' => $worker->email, 'date' => $date,
            'check_in' => '22:00', 'check_out' => '06:00',
            'status' => 'present'];

        $dry = $exports->importDryRun($om, 'attendance', [$row]);
        $this->assertSame([], $dry['errors']);
        $this->assertSame(1, $dry['ok']);
        $done = $exports->importConfirm($om, 'attendance', [$row]);
        $this->assertSame(1, $done['created']);
        $session = AttendanceSession::where('user_id', $worker->id)
            ->firstOrFail();
        $this->assertSame(480, (int) $session->worked_minutes);
        $this->assertSame(
            Carbon::parse($date, 'Asia/Dhaka')->addDay()->toDateString(),
            $session->check_out_at->copy()
                ->setTimezone('Asia/Dhaka')->toDateString());

        // Status-only row purono next-day check-out e error na,
        // check-out date o bodlabe na.
        $statusOnly = ['email' => $worker->email, 'date' => $date,
            'check_in' => '', 'check_out' => '', 'status' => 'present'];
        $dry = $exports->importDryRun($om, 'attendance', [$statusOnly]);
        $this->assertSame([], $dry['errors']);
        $done = $exports->importConfirm($om, 'attendance', [$statusOnly]);
        $this->assertSame(1, $done['updated']);
        $this->assertSame(
            Carbon::parse($date, 'Asia/Dhaka')->addDay()->toDateString(),
            $session->fresh()->check_out_at->copy()
                ->setTimezone('Asia/Dhaka')->toDateString());
        $this->assertSame(480, (int) $session->fresh()->worked_minutes);
    }

    public function test_v154_role_null_admin_in_scorecard(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Score V154');
        $admin = User::factory()->create(['name' => 'Admin Score V154']);
        $admin->forceFill(['role' => null, 'is_admin' => true,
            'is_active' => true])->save();

        $rows = app(ReportService::class)->scorecard($om,
            now('Asia/Dhaka')->startOfMonth(),
            now('Asia/Dhaka')->endOfMonth());
        $this->assertContains($admin->id,
            array_column($rows, 'user_id'));
    }
}
