<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\OvertimeRequest;
use App\Models\Payment;
use App\Models\Task;
use App\Models\User;
use App\Services\ActionCentreService;
use App\Services\AttendanceService;
use App\Services\PaymentService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V143 OM: invalid legacy role, absent+time correction, legacy money status. */
class V143OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name = 'Staff V143'): User
    {
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create([
            'name' => $name, 'password' => $passwordHash,
        ]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function legacyRole(User $user): User
    {
        DB::table('users')->where('id', $user->id)
            ->update(['role' => 'legacy_role']);

        return $user->fresh();
    }

    public function test_v143_invalid_role_overview_employees_and_employee_edit_safe(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager V143');
        $legacy = $this->legacyRole(
            $this->staff(StaffRole::Social, 'Legacy V143'));

        $this->actingAs($om)->get('/operations')->assertOk();
        $this->get('/operations/employees')->assertOk()
            ->assertSee('Legacy V143');

        // Role na bodle designation edit hobe, 500 na.
        $this->post(route('employees.update', $legacy->id), [
            'designation' => 'Fixed Designation V143',
        ])->assertSessionHas('control_status');
        $this->assertSame('Fixed Designation V143',
            $legacy->fresh()->designation);
        $this->assertSame('legacy_role', $legacy->fresh()->rawRoleValue());
    }

    public function test_v143_invalid_role_payroll_generate_skips_and_money_guard(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Payroll V143');
        $worker = $this->staff(StaffRole::Social, 'Worker Payroll V143');
        $legacy = $this->staff(StaffRole::Creative, 'Legacy Payroll V143');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        $payroll->saveStructure($om, $legacy, [
            'basic' => 20000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        $legacy = $this->legacyRole($legacy);

        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $this->assertNotNull($run->payslips->firstWhere('user_id', $worker->id));
        $this->assertNull($run->payslips->firstWhere('user_id', $legacy->id));

        try {
            $payroll->createAdvance($om, $legacy, 1000, 'Advance');
            $this->fail('Invalid-role user must not get an advance.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('active staff', $e->getMessage());
        }
    }

    public function test_v143_my_profile_admin_invalid_role_safe(): void
    {
        $admin = $this->staff(StaffRole::Social, 'Admin Legacy V143');
        $admin->forceFill(['is_admin' => true])->save();
        $admin = $this->legacyRole($admin);

        $this->actingAs($admin)->get('/operations/my-profile')
            ->assertOk()->assertSee('Team Member');
    }

    public function test_v143_correction_absent_with_times_rejected_row_unchanged(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Att V143');
        $worker = $this->staff(StaffRole::Social, 'Worker Att V143');
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'check_in_at' => '2026-12-28 03:05:00',
            'check_out_at' => '2026-12-28 12:10:00',
            'status' => 'present', 'worked_minutes' => 480,
            'break_minutes' => 60, 'overtime_minutes' => 0,
            'late_minutes' => 0,
        ]);
        $attendance = app(AttendanceService::class);

        $this->assertNull($attendance->correct($session->fresh(), $om,
            ['status' => 'absent'], 'Wrong status'));
        $fresh = $session->fresh();
        $this->assertSame('present', $fresh->status);
        $this->assertSame(480, (int) $fresh->worked_minutes);
        $this->assertNull($fresh->corrected_by);

        // Time clear kore absent dile hobe — over-block na.
        $corrected = $attendance->correct($session->fresh(), $om, [
            'check_in_at' => null, 'check_out_at' => null,
            'status' => 'absent',
        ], 'Really absent');
        $this->assertNotNull($corrected);
        $this->assertSame('absent', $corrected->status);
    }

    public function test_v143_legacy_pending_payment_totals_and_approve(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Pay V143');
        $payments = app(PaymentService::class);
        $payment = $payments->create($om, [
            'type' => 'supplier', 'direction' => 'out',
            'party_name' => 'Legacy Co', 'amount' => 12000,
            'method' => 'bank', 'currency' => 'BDT',
        ]);
        DB::table('payments')->where('id', $payment->id)
            ->update(['status' => ' Pending ']);
        Payment::create([
            'type' => 'supplier', 'direction' => 'out',
            'party_name' => 'Released Co', 'amount' => 5000,
            'currency' => 'BDT', 'method' => 'bank',
            'status' => ' Released ', 'created_by' => $om->id,
        ]);

        $totals = $payments->totals();
        $this->assertSame(1, $totals['due_count']);
        $this->assertSame('12000.00', $totals['due_total']);
        $this->assertSame('5000.00', $totals['out_released']);
        $this->assertSame(1, $payments->dueCount());

        $payments->transition($om, $payment->fresh(), 'approve');
        $this->assertSame('approved', $payment->fresh()->status);
    }

    public function test_v143_legacy_outstanding_advance_and_approved_overtime_paid(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager OT V143');
        $worker = $this->staff(StaffRole::Social, 'Worker OT V143');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 0,
            'overtime_rate_per_hour' => 100, 'mode' => 'fixed',
        ]);
        $advance = $payroll->createAdvance($om, $worker, 4000, 'Emergency');
        DB::table('salary_advances')->where('id', $advance->id)
            ->update(['status' => ' Outstanding ']);
        OvertimeRequest::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => 120, 'reason' => 'Extra work',
            'status' => ' Approved ',
        ]);

        $this->assertSame('4000.00', $payroll->advanceOutstandingTotal());
        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertNotNull($payslip);
        $this->assertSame('4000.00', (string) $payslip->advance_adjusted);
        $this->assertSame('200.00', (string) $payslip->overtime_amount);
        $this->assertSame('26200.00', (string) $payslip->net);
    }

    public function test_v143_action_centre_legacy_blocked_task_exact_count(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager AC V143');
        $worker = $this->staff(StaffRole::Social, 'Worker AC V143');
        for ($i = 0; $i < 55; $i++) {
            Task::create([
                'title' => 'Blocked V143 '.$i,
                'assigned_to' => $worker->id, 'assigned_by' => $om->id,
                'status' => 'blocked', 'priority' => 'normal',
            ]);
        }
        // Legacy casing/space + purono updated_at (exact count path).
        DB::table('tasks')->update([
            'status' => ' Blocked ',
            'updated_at' => now()->subHours(5),
        ]);

        $counts = app(ActionCentreService::class)->countsFor($om);
        $this->assertSame(55, $counts['blocked']);
    }
}
