<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Employees;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\LeaveRequest;
use App\Models\Message;
use App\Models\OvertimeRequest;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\SalaryAdjustment;
use App\Models\User;
use App\Services\ActionCentreService;
use App\Services\ApprovalService;
use App\Services\ConversationService;
use App\Services\PayrollService;
use App\Services\PresenceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V148 OM: padded month, employees role, split contact, payload id, payslip status, action centre, OT/advance. */
class V148OmTest extends TestCase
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

    protected function admin(string $name): User
    {
        $user = $this->staff(StaffRole::Social, $name);
        $user->forceFill(['role' => null, 'is_admin' => true])->save();

        return $user;
    }

    public function test_v148_padded_payroll_month_no_double_run(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Month V148');
        $worker = $this->staff(StaffRole::Social, 'Worker Month V148');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = PayrollRun::create([
            'month' => $month, 'status' => 'draft', 'total_net' => 0,
        ]);
        // Legacy padded month + padded orphan adjustment month.
        DB::table('payroll_runs')->where('id', $run->id)
            ->update(['month' => ' '.$month]);
        $adjustment = SalaryAdjustment::create([
            'user_id' => $worker->id, 'type' => 'bonus', 'amount' => 500,
            'reason' => 'Bonus V148', 'created_by' => $om->id,
        ]);
        DB::table('salary_adjustments')->where('id', $adjustment->id)
            ->update(['payroll_month' => ' '.$month]);

        $this->assertSame($run->id, $payroll->currentRun()?->id);
        $generated = $payroll->generateRun($om, $month);
        $this->assertSame($run->id, $generated->id);
        $this->assertSame($month, $generated->fresh()->month);
        $this->assertSame(1, PayrollRun::count());
        $payslip = $generated->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('500.00', (string) $payslip->bonus);

        // Released padded run: second generate (double pay) bondho.
        DB::table('payroll_runs')->where('id', $run->id)->update([
            'month' => ' '.$month, 'status' => 'released',
        ]);
        $this->assertSame($run->id, $payroll->currentRun()?->id);
        $this->expectException(\DomainException::class);
        $payroll->generateRun($om, $month);
    }

    public function test_v148_employees_role_null_admin_and_no_silent_promotion(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Emp V148');
        $admin = $this->admin('Admin Emp V148');
        $invalid = $this->staff(StaffRole::Creative, 'Invalid Emp V148');
        DB::table('users')->where('id', $invalid->id)
            ->update(['role' => 'legacy_x', 'designation' => 'Old job']);
        $worker = $this->staff(StaffRole::Social, 'Worker Emp V148');

        $this->actingAs($om);
        $page = new Employees;
        $page->mount(app(PresenceService::class));
        $ids = array_column($page->rows, 'id');
        $this->assertContains($admin->id, $ids);
        $this->assertContains($invalid->id, $ids);
        $this->assertSame(count($page->rows), $page->rowsTotal);
        $invalidRow = collect($page->rows)->firstWhere('id', $invalid->id);
        $this->assertNull($invalidRow['role']);

        // Designation-only save (role faka) role bodlabe na.
        $this->post(route('employees.update', $invalid), [
            'role' => '', 'designation' => 'Helper', 'is_active' => 1,
        ])->assertSessionHas('control_status');
        $this->assertSame('legacy_x',
            DB::table('users')->where('id', $invalid->id)->value('role'));
        $this->assertSame('Helper', $invalid->fresh()->designation);

        // Legacy scalar dashboard_options save/reset 500 na.
        DB::table('users')->where('id', $worker->id)
            ->update(['dashboard_options' => json_encode('legacy')]);
        $this->post(route('dashboard-options.update', $worker),
            ['reset' => 1])->assertSessionHas('control_status');
        DB::table('users')->where('id', $worker->id)
            ->update(['dashboard_options' => '5']);
        $this->post(route('dashboard-options.update', $worker), [
            'sidebar' => ['money' => []],
        ])->assertSessionHas('control_status');
        $this->assertIsArray($worker->fresh()->dashboard_options);
        $this->assertArrayHasKey('sidebar',
            $worker->fresh()->dashboard_options);
    }

    public function test_v148_split_contact_employee_and_message_task(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Split V148');
        $worker = $this->staff(StaffRole::Creative, 'Worker Split V148');

        // Create: name/designation e bhag kora phone.
        $this->actingAs($om)->post(route('employees.store'), [
            'name' => 'Buyer 01712', 'designation' => '345678',
            'email' => 'split148@example.com', 'role' => 'social',
            'password' => 'secret-password-148',
            'password_confirmation' => 'secret-password-148',
        ])->assertSessionHas('control_error');
        $this->assertDatabaseMissing('users',
            ['email' => 'split148@example.com']);

        // Update: existing name er sathe designation jora dile phone.
        $named = $this->staff(StaffRole::Social, 'Buyer 01712');
        $named->forceFill(['designation' => 'Old role'])->save();
        $this->post(route('employees.update', $named), [
            'role' => 'social', 'designation' => '345678',
            'is_active' => 1,
        ])->assertSessionHas('control_error');
        $this->assertSame('Old role', $named->fresh()->designation);

        // Message -> task: title/body split, non-Sales assignee.
        $team = Conversation::create(['type' => 'team',
            'title' => 'Team V148', 'created_by' => $om->id]);
        $message = Message::create([
            'conversation_id' => $team->id, 'sender_id' => $om->id,
            'body' => '345678', 'type' => 'text',
        ]);
        $task = app(ConversationService::class)->convertMessageToTask(
            $om, $message, $worker->id, null, 'Call 01712');
        $this->assertSame('Hidden', $task->title);
        $this->assertSame('Hidden', $task->brief);
    }

    public function test_v148_approval_array_payload_id_no_dead_end(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Payload V148');
        $worker = $this->staff(StaffRole::Social, 'Worker Payload V148');
        $leave = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => now('Asia/Dhaka')->toDateString(),
            'to_date' => now('Asia/Dhaka')->toDateString(),
            'status' => 'pending',
        ]);
        $approval = ApprovalRequest::create([
            'type' => 'leave', 'title' => 'Leave V148',
            'requester_id' => $worker->id, 'status' => 'pending',
            'payload' => ['leave_request_id' => [$leave->id]],
        ]);

        // V163/V164: array id = linked record nai — approve
        // hole approval approved kintu leave pending theke
        // jeto (ghost mirror). Approve atke, reject cholbe
        // (dead end na), leave pending-i thakbe.
        try {
            app(ApprovalService::class)->decide($om, $approval, 'approved');
            $this->fail('Ghost mirror approve holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'Linked leave record was not found', $e->getMessage());
        }
        $this->assertSame('pending', $approval->fresh()->status);
        $this->assertSame('pending', $leave->fresh()->status);
        $decided = app(ApprovalService::class)
            ->decide($om, $approval->fresh(), 'rejected', 'Stale request V148');
        $this->assertSame('rejected', $decided->status);
        $this->assertSame('pending', $leave->fresh()->status);

        // Digit-string id ager motoi sync hobe.
        $leave2 = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'to_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'status' => 'pending',
        ]);
        $approval2 = ApprovalRequest::create([
            'type' => 'leave', 'title' => 'Leave two V148',
            'requester_id' => $worker->id, 'status' => 'pending',
            'payload' => ['leave_request_id' => (string) $leave2->id],
        ]);
        app(ApprovalService::class)->decide($om, $approval2, 'approved');
        $this->assertSame('approved', $leave2->fresh()->status);
    }

    public function test_v148_release_and_adjust_unknown_payslip_status(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Status V148');
        $worker = $this->staff(StaffRole::Social, 'Worker Status V148');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $payroll->approveRun($om, $run->fresh());
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        DB::table('payslips')->where('id', $payslip->id)
            ->update(['status' => 'cancelled']);

        try {
            $payroll->adjustPayslip($om, $payslip->fresh(), 'bonus', 100,
                'Adjust V148');
            $this->fail('Cancelled payslip adjust holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cannot be adjusted',
                $e->getMessage());
        }

        try {
            $payroll->releaseRun($om, $run->fresh(), 'secret-password');
            $this->fail('Cancelled payslip release holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('not approved',
                $e->getMessage());
        }
        $this->assertSame('approved', $run->fresh()->status);
        $this->assertSame('cancelled', $payslip->fresh()->status);
    }

    public function test_v148_action_centre_urgent_and_payment_due_scope(): void
    {
        $sender = $this->staff(StaffRole::OperationManager, 'Sender Centre V148');
        $viewer = $this->staff(StaffRole::OperationManager, 'Viewer Centre V148');

        // Urgent broadcast, viewer participant na.
        $broadcast = Conversation::create(['type' => 'broadcast',
            'title' => 'Urgent news V148', 'created_by' => $sender->id]);
        $urgent = Message::create([
            'conversation_id' => $broadcast->id,
            'sender_id' => $sender->id, 'body' => 'Urgent V148',
            'type' => 'text', 'is_urgent' => true,
        ]);
        // Private direct urgent viewer er kache berobe na.
        $direct = Conversation::create(['type' => 'direct',
            'created_by' => $sender->id]);
        Message::create([
            'conversation_id' => $direct->id,
            'sender_id' => $sender->id, 'body' => 'Private urgent V148',
            'type' => 'text', 'is_urgent' => true,
        ]);

        // Payment due: sudhu money-out + config currency.
        foreach ([
            ['out', 'BDT', 'pending', 'Supplier Due V148'],
            ['in', 'BDT', 'pending', 'Buyer Receivable V148'],
            ['out', 'USD', 'pending', 'Foreign Due V148'],
            ['out', 'BDT', 'released', 'Paid Already V148'],
        ] as [$direction, $currency, $status, $party]) {
            Payment::create([
                'type' => 'other', 'direction' => $direction,
                'party_name' => $party, 'amount' => 1000,
                'currency' => $currency, 'method' => 'cash',
                'status' => $status, 'created_by' => $sender->id,
            ]);
        }

        $result = app(ActionCentreService::class)->forUser($viewer);
        $urgentItems = $result['items']
            ->where('type', 'urgent_message')->values();
        $this->assertCount(1, $urgentItems);
        $this->assertStringContainsString('message-'.$urgent->id,
            $urgentItems[0]['key']);
        $this->assertSame(1, $result['counts']['urgent_message'] ?? 0);

        $dueItems = $result['items']->where('type', 'payment_due')->values();
        $this->assertCount(1, $dueItems);
        $this->assertStringContainsString('Supplier Due V148',
            $dueItems[0]['title']);
        $this->assertSame(1, $result['counts']['payment_due'] ?? 0);
    }

    public function test_v148_duplicate_overtime_same_day_max_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Asia/Dhaka'));
        $om = $this->staff(StaffRole::OperationManager, 'Manager Ot V148');
        $worker = $this->staff(StaffRole::Social, 'Worker Ot V148');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 0, 'mode' => 'fixed',
            'overtime_rate_per_hour' => 600,
        ]);
        foreach ([['2026-12-10', 60], ['2026-12-10', 120],
            ['2026-12-11', 60]] as [$date, $minutes]) {
            OvertimeRequest::create([
                'user_id' => $worker->id, 'work_date' => $date,
                'minutes' => $minutes, 'status' => 'approved',
            ]);
        }

        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        // 120 (10 tarikh max) + 60 = 180 minute, 3 ghonta x 600.
        $this->assertSame(180, (int) $payslip->overtime_minutes);
        $this->assertSame('1800.00', (string) $payslip->overtime_amount);
    }

    public function test_v148_future_advance_not_deducted_early(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Asia/Dhaka'));
        $om = $this->staff(StaffRole::OperationManager, 'Manager Adv V148');
        $worker = $this->staff(StaffRole::Social, 'Worker Adv V148');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        $past = $payroll->createAdvance($om, $worker, 1000, 'Past V148');
        DB::table('salary_advances')->where('id', $past->id)
            ->update(['given_at' => '2026-12-10 00:00:00']);
        $future = $payroll->createAdvance($om, $worker, 4000, 'Future V148');
        DB::table('salary_advances')->where('id', $future->id)
            ->update(['given_at' => '2026-12-20 00:00:00']);

        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('1000.00', (string) $payslip->advance_adjusted);
        $this->assertSame('29000.00', (string) $payslip->net);

        $payroll->approveRun($om, $run->fresh());
        $payroll->releaseRun($om, $run->fresh(), 'secret-password');
        $this->assertSame('adjusted', $past->fresh()->status);
        $this->assertSame('outstanding', $future->fresh()->status);
        $this->assertSame('0.00', (string) $future->fresh()->adjusted_amount);
    }

    public function test_v148_padded_released_month_blocks_leave_approval(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Block V148');
        $worker = $this->staff(StaffRole::Social, 'Worker Block V148');
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = PayrollRun::create([
            'month' => $month, 'status' => 'released', 'total_net' => 0,
        ]);
        DB::table('payroll_runs')->where('id', $run->id)
            ->update(['month' => ' '.$month]);
        $leave = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'unpaid',
            'from_date' => now('Asia/Dhaka')->toDateString(),
            'to_date' => now('Asia/Dhaka')->toDateString(),
            'status' => 'pending',
        ]);

        $this->expectException(\DomainException::class);
        app(ApprovalService::class)->decideLeave($om, $leave, 'approved');
    }
}
