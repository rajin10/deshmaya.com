<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\DailyUpdate;
use App\Models\Payslip;
use App\Models\SalaryAdvance;
use App\Models\Task;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ConversationService;
use App\Services\DailyUpdateService;
use App\Services\PayrollService;
use App\Services\QualityService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V191 OM: NBSP observer/approval/payroll/task/daily status SQL+PHP. */
class V191OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v191_nbsp_observer_no_private_thread_access(): void
    {
        $a = $this->staff(StaffRole::Social, 'A V191');
        $b = $this->staff(StaffRole::Creative, 'B V191');
        $c = $this->staff(StaffRole::SalesManager, 'C V191');
        $conversations = app(ConversationService::class);
        $thread = $conversations->directBetween($a, $b);
        DB::table('conversation_participants')->insert([
            'conversation_id' => $thread->id, 'user_id' => $c->id,
            'role' => "\u{00A0}Observer\u{200B}",
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse($conversations->canAccess($c, $thread->fresh()));
        $this->assertNotContains($thread->id,
            $conversations->accessibleIds($c)->all());
        try {
            $conversations->send($c, $thread->fresh(), 'Leak V191');
            $this->fail('NBSP observer send korte parlo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('access', $e->getMessage());
        }
    }

    public function test_v191_nbsp_pending_approval_queue_and_decide(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Approval V191');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Approval V191');
        $approvals = app(ApprovalService::class);
        $approval = $approvals->request($sales, 'other', 'NBSP V191', ['x' => 1]);
        DB::table('approval_requests')->where('id', $approval->id)
            ->update(['status' => "\u{00A0}pending\u{200B}"]);

        $this->assertSame(1, $approvals->pendingCount());
        $this->assertContains($approval->id,
            $approvals->pending()->pluck('id')->all());
        $decided = $approvals->decide($om, $approval->fresh(), 'approved');
        $this->assertSame('approved', $decided->status);
    }

    public function test_v191_nbsp_draft_payslip_approve_and_advance_total(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Payroll V191');
        $worker = $this->staff(StaffRole::Social, 'Worker Payroll V191');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        DB::table('payslips')->where('payroll_run_id', $run->id)
            ->update(['status' => "\u{00A0}draft\u{200B}"]);
        $payroll->approveRun($om, $run->fresh());
        $this->assertSame('approved', $run->fresh()->status);
        $this->assertSame('approved', Payslip::where(
            'payroll_run_id', $run->id)->value('status'));

        $advance = SalaryAdvance::create([
            'user_id' => $worker->id, 'amount' => 5000,
            'adjusted_amount' => 0, 'status' => 'outstanding',
            'given_at' => now(), 'created_by' => $om->id,
        ]);
        DB::table('salary_advances')->where('id', $advance->id)
            ->update(['status' => "\u{00A0}outstanding"]);
        $this->assertSame('5000.00', $payroll->advanceOutstandingTotal());
    }

    public function test_v191_nbsp_qa_review_queue_and_approved_not_cancellable(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Task V191');
        $worker = $this->staff(StaffRole::Social, 'Worker Task V191');
        $qa = Task::create([
            'title' => 'QA NBSP V191', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
        ]);
        DB::table('tasks')->where('id', $qa->id)
            ->update(['status' => "qa\u{00A0}review"]);
        $quality = app(QualityService::class);
        $this->assertSame(1, $quality->queueCount());
        $this->assertContains($qa->id, $quality->queue()->pluck('id')->all());
        $this->assertSame(1, app(TaskService::class)->counts()['qa']);

        $done = Task::create([
            'title' => 'Done NBSP V191', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'approved',
        ]);
        DB::table('tasks')->where('id', $done->id)
            ->update(['status' => "\u{00A0}approved\u{200B}"]);
        try {
            app(TaskService::class)->transition($om, $done->fresh(), 'cancelled');
            $this->fail('NBSP approved task cancel holo.');
        } catch (\DomainException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertSame("\u{00A0}approved\u{200B}", $done->fresh()->status);
    }

    public function test_v191_nbsp_daily_approved_locked_correction_resubmit(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Daily V191');
        $today = now('Asia/Dhaka')->toDateString();
        $row = DailyUpdate::create([
            'user_id' => $worker->id, 'work_date' => $today,
            'done' => 'Done V191', 'status' => 'approved',
        ]);
        DB::table('daily_updates')->where('id', $row->id)
            ->update(['status' => "\u{00A0}approved"]);
        $daily = app(DailyUpdateService::class);
        try {
            $daily->submit($worker, ['done' => 'Rewrite V191'], 'draft');
            $this->fail('NBSP approved daily rewrite holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('approved', $e->getMessage());
        }

        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $past = DailyUpdate::create([
            'user_id' => $worker->id, 'work_date' => $yesterday,
            'done' => 'Past V191', 'status' => 'needs_correction',
        ]);
        DB::table('daily_updates')->where('id', $past->id)
            ->update(['status' => "needs\u{00A0}correction"]);
        $resubmitted = $daily->submit($worker,
            ['done' => 'Fixed V191'], 'submitted', $yesterday);
        $this->assertSame('submitted', $resubmitted->status);
        $this->assertSame('Fixed V191', $resubmitted->done);
    }
}
