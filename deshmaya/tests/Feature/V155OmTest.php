<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\ConversationController;
use App\Models\ApprovalRequest;
use App\Models\AttendanceSession;
use App\Models\Conversation;
use App\Models\LeaveRequest;
use App\Models\Message;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryAdjustment;
use App\Models\Task;
use App\Models\User;
use App\Services\ActionCentreService;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use App\Services\ConversationService;
use App\Services\ExportImportService;
use App\Services\PayrollService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V155 OM: viewer leak, variant orphan, twin payslip, future task, long leave. */
class V155OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function adminViewer(string $name): User
    {
        $user = $this->staff(StaffRole::Viewer, $name);
        $user->forceFill(['is_admin' => true])->save();

        return $user;
    }

    /** Middleware chara controller direct — guard service/controller ei. */
    protected function jsonRequest(User $user, array $params = []): Request
    {
        $request = Request::create('/v155', 'POST', $params, [], [],
            ['HTTP_ACCEPT' => 'application/json']);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    protected function assertViewerBlocked(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Viewer write holo.');
        } catch (\DomainException $e) {
            $this->assertSame('Viewer account is read-only.', $e->getMessage());
        }
    }

    public function test_v155_viewer_attendance_and_direct_blocked_admin_exempt(): void
    {
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Att V155');
        $worker = $this->staff(StaffRole::Social, 'Worker Att V155');
        $attendance = new AttendanceController;
        $service = app(AttendanceService::class);

        $response = $attendance->checkIn(
            $this->jsonRequest($viewer), $service);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Viewer account is read-only.',
            $response->getData(true)['message']);
        $response = $attendance->startBreak(
            $this->jsonRequest($viewer), $service);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, AttendanceSession::count());

        $response = (new ConversationController)->direct(
            $this->jsonRequest($viewer, ['user_id' => $worker->id]),
            app(ConversationService::class));
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(0, Conversation::count());

        // Admin Viewer role holeo check-in + direct parbe.
        $admin = $this->adminViewer('Admin Att V155');
        $response = $attendance->checkIn(
            $this->jsonRequest($admin), $service);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, AttendanceSession::where(
            'user_id', $admin->id)->count());
        $response = (new ConversationController)->direct(
            $this->jsonRequest($admin, ['user_id' => $worker->id]),
            app(ConversationService::class));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, Conversation::count());
    }

    public function test_v155_viewer_conversation_write_blocked_admin_exempt(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Conv V155');
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Conv V155');
        $conversations = app(ConversationService::class);
        $thread = $conversations->directBetween($om, $viewer);
        $conversations->send($om, $thread, 'Hello V155');
        $own = Message::create(['conversation_id' => $thread->id,
            'sender_id' => $viewer->id, 'body' => 'Old V155',
            'type' => 'text']);

        $this->assertViewerBlocked(
            fn () => $conversations->send($viewer, $thread, 'New V155'));
        $this->assertViewerBlocked(
            fn () => $conversations->editMessage($viewer, $own, 'Edited V155'));
        $this->assertViewerBlocked(
            fn () => $conversations->deleteMessage($viewer, $own));
        $this->assertViewerBlocked(
            fn () => $conversations->togglePin($viewer, $own, true));
        $this->assertSame('Old V155', $own->fresh()->body);
        $this->assertFalse((bool) $own->fresh()->is_pinned);
        $this->assertSame(2, Message::count());

        $admin = $this->adminViewer('Admin Conv V155');
        $adminThread = $conversations->directBetween($admin, $om);
        $sent = $conversations->send($admin, $adminThread, 'Admin V155');
        $this->assertSame('Admin V155', $sent->body);
    }

    public function test_v155_viewer_approval_leave_overtime_blocked(): void
    {
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Appr V155');
        $approvals = app(ApprovalService::class);
        $today = now('Asia/Dhaka')->toDateString();

        $this->assertViewerBlocked(
            fn () => $approvals->request($viewer, 'other', 'Ask V155'));
        $this->assertViewerBlocked(fn () => $approvals->requestLeave(
            $viewer, ['from_date' => $today, 'to_date' => $today,
                'type' => 'casual', 'reason' => 'Rest V155']));
        $this->assertViewerBlocked(fn () => $approvals->requestOvertime(
            $viewer, ['work_date' => $today, 'minutes' => 60,
                'reason' => 'Late V155']));
        $this->assertSame(0, ApprovalRequest::count());
        $this->assertSame(0, LeaveRequest::count());
        $this->assertSame(0, OvertimeRequest::count());

        $admin = $this->adminViewer('Admin Appr V155');
        $made = $approvals->request($admin, 'other', 'Admin ask V155');
        $this->assertSame('pending', $made->status);
    }

    public function test_v155_variant_orphan_adjustment_and_canonical_stamp(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Orph V155');
        $worker = $this->staff(StaffRole::Social, 'Worker Orph V155');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 10000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        $prev = now('Asia/Dhaka')->subMonth();
        $orphan = SalaryAdjustment::create(['user_id' => $worker->id,
            'type' => 'bonus', 'amount' => 500, 'reason' => 'Bonus V155',
            'created_by' => $om->id]);
        $orphan->forceFill(['payroll_month' => $prev->format('Y/m')])->save();

        $run = $payroll->generateRun($om, $prev->format('Y-m'));
        $slip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('500.00', (string) $slip->bonus);
        $this->assertSame('10500.00', (string) $slip->net);
        $this->assertSame($slip->id, (int) $orphan->fresh()->payslip_id);

        // Variant run e adjust hole stamp canonical month ei.
        $variantRun = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y/m'),
            'status' => 'draft', 'total_net' => 10000]);
        $variantSlip = Payslip::create([
            'payroll_run_id' => $variantRun->id, 'user_id' => $worker->id,
            'basic' => 10000, 'net' => 10000, 'status' => 'draft']);
        $payroll->adjustPayslip($om, $variantSlip, 'bonus', 100, 'Top V155');
        $stamped = SalaryAdjustment::where('payslip_id', $variantSlip->id)
            ->firstOrFail();
        $this->assertSame(now('Asia/Dhaka')->format('Y-m'),
            $stamped->payroll_month);
    }

    public function test_v155_twin_run_payslip_deduped_own_and_export(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Twin V155');
        $worker = $this->staff(StaffRole::Social, 'Worker Twin V155');
        $prev = now('Asia/Dhaka')->subMonth();
        $draft = PayrollRun::create(['month' => $prev->format('Y-m'),
            'status' => 'draft', 'total_net' => 9000]);
        Payslip::create(['payroll_run_id' => $draft->id,
            'user_id' => $worker->id, 'basic' => 9000,
            'net' => 9000, 'status' => 'approved']);
        $released = PayrollRun::create(['month' => $prev->format('Y/m'),
            'status' => 'released', 'total_net' => 10000]);
        Payslip::create(['payroll_run_id' => $released->id,
            'user_id' => $worker->id, 'basic' => 10000,
            'net' => 10000, 'status' => 'released']);
        $older = now('Asia/Dhaka')->subMonths(2);
        $approved = PayrollRun::create(['month' => $older->format('Y-m'),
            'status' => 'approved', 'total_net' => 8000]);
        Payslip::create(['payroll_run_id' => $approved->id,
            'user_id' => $worker->id, 'basic' => 8000,
            'net' => 8000, 'status' => 'approved']);

        $own = app(PayrollService::class)->ownPayslips($worker);
        $this->assertCount(2, $own);
        $nets = $own->map(fn ($p) => (string) $p->net)->all();
        $this->assertContains('10000.00', $nets);
        $this->assertContains('8000.00', $nets);
        $this->assertNotContains('9000.00', $nets);

        $from = $prev->copy()->startOfMonth()->toDateString();
        $to = $prev->copy()->endOfMonth()->toDateString();
        [, $rows] = app(ExportImportService::class)
            ->dataset($om, 'payslips', $from, $to);
        $this->assertCount(1, $rows);
        $this->assertSame('10000.00', (string) $rows[0][11]);
        [, $ownRows] = app(ExportImportService::class)
            ->dataset($worker, 'payslips', $from, $to);
        $this->assertCount(1, $ownRows);
        $this->assertSame('10000.00', (string) $ownRows[0][11]);
    }

    public function test_v155_future_task_not_in_counts_current_or_load(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Fut V155');
        $worker = $this->staff(StaffRole::Social, 'Worker Fut V155');
        Task::create(['title' => 'Normal task V155',
            'assigned_to' => $om->id, 'assigned_by' => $om->id,
            'status' => 'in_progress', 'priority' => 'normal']);
        $future = [
            ['title' => 'Future overdue V155', 'status' => 'in_progress',
                'due_at' => now()->subHour()],
            ['title' => 'Future blocked V155', 'status' => 'blocked'],
            ['title' => 'Future new V155', 'status' => 'new',
                'planned_start_at' => now()->subHour()],
        ];
        foreach ($future as $data) {
            $task = Task::create(array_merge($data, [
                'assigned_to' => $worker->id, 'assigned_by' => $om->id,
                'priority' => 'normal']));
            DB::table('tasks')->where('id', $task->id)->update([
                'created_at' => now()->addDay(),
                'updated_at' => now()->subHours(5),
            ]);
        }

        $counts = app(ActionCentreService::class)->countsFor($om);
        $this->assertSame(0, $counts['overdue']);
        $this->assertSame(0, $counts['blocked']);
        $this->assertSame(0, $counts['not_started']);

        $tasks = app(TaskService::class);
        $current = $tasks->currentTaskByUser();
        $this->assertFalse($current->has($worker->id));
        $this->assertTrue($current->has($om->id));
        $load = $tasks->openLoadByUser();
        $this->assertFalse($load->has($worker->id));
        $this->assertEquals(1, $load->get($om->id));
    }

    public function test_v155_long_legacy_leave_marks_full_attendance(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Leave V155');
        $worker = $this->staff(StaffRole::Social, 'Worker Leave V155');
        $from = now('Asia/Dhaka')->addDay()->startOfDay();
        $to = $from->copy()->addDays(89);
        $leave = LeaveRequest::create(['user_id' => $worker->id,
            'type' => 'casual', 'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(), 'reason' => 'Long V155',
            'status' => 'pending']);

        app(ApprovalService::class)->decideLeave($om, $leave, 'approved');

        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame(90, AttendanceSession::where(
            'user_id', $worker->id)
            ->where('status', AttendanceSession::LEAVE)->count());
        $this->assertTrue(AttendanceSession::where('user_id', $worker->id)
            ->whereDate('work_date', $to->toDateString())->exists());
    }
}
