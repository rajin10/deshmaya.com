<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V160 OM: assignee lock mask, attendance payroll, dead-run adjust/hold. */
class V160OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v160_assign_masks_contact_for_non_sales_and_rejects_inactive(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Assign V160');
        $worker = $this->staff(StaffRole::Social, 'Worker Assign V160');
        $tasks = app(TaskService::class);

        $task = $tasks->assign($om, [
            'title' => 'Call buyer 01712345678',
            'brief' => 'Email john@example.com',
            'assigned_to' => $worker->id,
        ], [['type' => 'source_link', 'title' => 'SOP',
            'url' => 'https://example.com/sop']]);
        $this->assertStringNotContainsString('01712345678', $task->title);
        $this->assertStringNotContainsString('john@example.com',
            (string) $task->brief);

        $worker->forceFill(['is_active' => false])->save();
        try {
            $tasks->assign($om, [
                'title' => 'Another task V160',
                'assigned_to' => $worker->id,
            ], [['type' => 'source_link', 'title' => 'SOP',
                'url' => 'https://example.com/sop']]);
            $this->fail('Inactive assignee should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('active staff', $e->getMessage());
        }
    }

    public function test_v160_checkout_demotes_approved_payroll(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Att V160');
        $worker = $this->staff(StaffRole::Social, 'Worker Att V160');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run);
        $this->assertSame('approved', $run->fresh()->status);

        AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(2),
            'status' => 'present',
        ]);
        $session = app(AttendanceService::class)->checkOut($worker);
        $this->assertNotNull($session?->check_out_at);
        // Worked minute bodleche — approved run draft e nambe.
        $this->assertSame('draft', $run->fresh()->status);
    }

    public function test_v160_checkin_released_payroll_message_reaches_user(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Rel V160');
        PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'released',
        ]);

        $this->actingAs($worker)->post(route('attendance.check-in'))
            ->assertSessionHas('attendance_error', fn ($m) => str_contains(
                (string) $m, 'already released'));
        $this->assertSame(0, AttendanceSession::count());
    }

    public function test_v160_dead_run_adjust_and_hold_rejected(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Dead V160');
        $worker = $this->staff(StaffRole::Social, 'Worker Dead V160');
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->subMonthNoOverflow()->format('Y-m'),
            'status' => 'cancelled',
        ]);
        $payslip = Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $worker->id,
            'status' => 'draft', 'net' => '1000.00',
        ]);
        $payroll = app(PayrollService::class);

        try {
            $payroll->adjustPayslip($om, $payslip, 'bonus', 100, 'Bonus V160');
            $this->fail('Dead run adjust should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('not live', $e->getMessage());
        }
        try {
            $payroll->holdPayslip($om, $payslip, true);
            $this->fail('Dead run hold should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('not live', $e->getMessage());
        }
        $this->assertSame('draft', $payslip->fresh()->status);
    }
}
