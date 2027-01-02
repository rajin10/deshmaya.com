<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ApprovalRequest;
use App\Models\LeaveRequest;
use App\Models\Message;
use App\Models\PayrollRun;
use App\Models\Task;
use App\Models\TaskChecklist;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ConversationService;
use App\Services\DailyUpdateService;
use App\Services\PaymentService;
use App\Services\PayrollService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V149 OM: twin payroll, announcement pin, idem replay, daily admin scope, split assign, string-id mirror. */
class V149OmTest extends TestCase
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

    public function test_v149_twin_payroll_run_cannot_both_approve_or_release(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Twin V149');
        $worker = $this->staff(StaffRole::Social, 'Worker Twin V149');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run->fresh());

        // Legacy variant-month twin, payslip shoho. Exact
        // month unique index e dhukbe na, variant tai legacy.
        $twin = PayrollRun::create([
            'month' => str_replace('-', '/', $month),
            'status' => 'draft', 'total_net' => 30000,
        ]);
        $twin->payslips()->create([
            'user_id' => $worker->id, 'basic' => 30000,
            'net' => 30000, 'status' => 'draft',
        ]);

        try {
            $payroll->approveRun($om, $twin->fresh());
            $this->fail('Twin run approve holo — double pay risk.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('twin run', $e->getMessage());
        }
        $this->assertSame('draft', $twin->fresh()->status);

        // Twin jodi agei approved thake, release o bondho
        // (prothom run released hole).
        DB::table('payroll_runs')->where('id', $twin->id)
            ->update(['status' => 'approved']);
        $twin->payslips()->update(['status' => 'approved']);
        $payroll->releaseRun($om, $run->fresh(), 'secret-password');
        try {
            $payroll->releaseRun($om, $twin->fresh(), 'secret-password');
            $this->fail('Twin run release holo — double salary.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('twin run', $e->getMessage());
        }
        $this->assertSame('approved', $twin->fresh()->status);
    }

    public function test_v149_worker_pinned_reply_is_not_announcement(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Ann V149');
        $workerA = $this->staff(StaffRole::Social, 'Worker A Ann V149');
        $workerB = $this->staff(StaffRole::Creative, 'Worker B Ann V149');
        $service = app(ConversationService::class);
        $broadcast = $service->broadcast($om, 'users',
            [$workerA->id, $workerB->id], 'Office closed Friday V149',
            'Notice V149');
        $original = Message::where('conversation_id', $broadcast->id)
            ->orderBy('id')->firstOrFail();
        $service->togglePin($om, $original, true);

        $reply = $service->send($workerA, $broadcast, 'My own notice V149');
        $service->togglePin($workerA, $reply, true);

        $ids = $service->announcements($workerB)->pluck('id')->all();
        $this->assertContains($original->id, $ids);
        $this->assertNotContains($reply->id, $ids);
    }

    public function test_v149_idem_replay_after_cancel_throws(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Idem V149');
        $worker = $this->staff(StaffRole::Social, 'Worker Idem V149');
        $payments = app(PaymentService::class);
        $data = ['type' => 'other', 'direction' => 'out',
            'party_name' => 'Vendor V149', 'amount' => 1000,
            'idem_key' => 'v149-payment-token'];
        $payment = $payments->create($om, $data);
        // Normal replay ek-i row ferot.
        $this->assertSame($payment->id, $payments->create($om, $data)->id);
        $payment->update(['status' => 'cancelled']);
        try {
            $payments->create($om, $data);
            $this->fail('Cancelled payment replay success holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cancelled or refunded',
                $e->getMessage());
        }

        $payroll = app(PayrollService::class);
        $advance = $payroll->createAdvance($om, $worker, 500,
            'Advance V149', 'v149-advance-token');
        $this->assertSame($advance->id, $payroll->createAdvance(
            $om, $worker, 500, 'Advance V149', 'v149-advance-token')->id);
        $payroll->cancelAdvance($om, $advance->fresh(), 'No need V149');
        try {
            $payroll->createAdvance($om, $worker, 500,
                'Advance V149', 'v149-advance-token');
            $this->fail('Cancelled advance replay success holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cancelled or adjusted',
                $e->getMessage());
        }
    }

    public function test_v149_admin_daily_update_visible_in_team_and_counts(): void
    {
        $admin = $this->staff(StaffRole::Social, 'Admin Daily V149');
        $admin->forceFill(['role' => null, 'is_admin' => true])->save();
        $service = app(DailyUpdateService::class);
        $service->submit($admin, [
            'plan' => 'Plan V149', 'done' => 'Done V149',
        ], 'submitted');

        $teamIds = $service->teamForDate()
            ->map(fn ($row) => $row['user']->id)->all();
        $this->assertContains($admin->id, $teamIds);
        $this->assertGreaterThanOrEqual(1, $service->staffCount());
        $this->assertSame(1, $service->countsToday()['submitted']);
        $this->assertSame(0, $service->missingCount($admin));
    }

    public function test_v149_split_contact_assign_masked_and_big_checklist_guard(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Split V149');
        $content = $this->staff(StaffRole::ContentLead, 'Content Split V149');
        $tasks = app(TaskService::class);
        $task = $tasks->assign($om, [
            'title' => 'Call buyer 01712', 'brief' => 'Normal brief',
            'assigned_to' => $content->id, 'priority' => 'normal',
        ], [['type' => 'brief', 'title' => 'Brief',
            'note' => 'Normal brief', 'is_required' => true]],
            ['345678']);
        $stored = $task->fresh(['checklist']);
        $json = json_encode([$stored->title,
            $stored->checklist->pluck('label')->all()]);
        $this->assertFalse(
            str_contains($json, '01712') && str_contains($json, '345678'),
            'Split phone fragments stored raw: '.$json);

        // 81-line checklist e bhag kora contact o dhora porbe.
        $big = Task::create([
            'title' => 'Big checklist V149',
            'assigned_to' => $content->id, 'assigned_by' => $om->id,
            'status' => 'accepted', 'priority' => 'normal',
        ]);
        for ($i = 0; $i < 79; $i++) {
            TaskChecklist::create(['task_id' => $big->id,
                'label' => 'Step '.($i + 1).' check', 'sort' => $i]);
        }
        TaskChecklist::create(['task_id' => $big->id,
            'label' => 'Call 01712', 'sort' => 79]);
        TaskChecklist::create(['task_id' => $big->id,
            'label' => '345678', 'sort' => 80]);
        $this->assertTrue($tasks->taskHasBuyerContact($big->fresh()));
    }

    public function test_v149_string_id_leave_mirror_syncs_on_decide_leave(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Mirror V149');
        $worker = $this->staff(StaffRole::Social, 'Worker Mirror V149');
        $leave = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => now('Asia/Dhaka')->addDays(2)->toDateString(),
            'to_date' => now('Asia/Dhaka')->addDays(2)->toDateString(),
            'status' => 'pending',
        ]);
        $approval = ApprovalRequest::create([
            'type' => 'leave', 'title' => 'Leave V149',
            'requester_id' => $worker->id, 'status' => 'pending',
            'payload' => ['leave_request_id' => (string) $leave->id],
        ]);

        app(ApprovalService::class)->decideLeave($om, $leave, 'rejected',
            'Busy day V149');
        $this->assertSame('rejected', $leave->fresh()->status);
        $this->assertSame('rejected', $approval->fresh()->status);
    }
}
