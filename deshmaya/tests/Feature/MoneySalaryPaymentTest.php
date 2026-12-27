<?php
namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Step 8: payment + salary/payroll, OM 100% control. Written, not run in Step 8. */
class MoneySalaryPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role): User
    {
        $user = User::factory()->create(['password' => Hash::make('secret-password')]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();
        return $user;
    }

    protected function om(): User { return $this->staff(StaffRole::OperationManager); }

    public function test_structure_is_om_only(): void
    {
        $accounts = $this->staff(StaffRole::Accounts);
        $worker = $this->staff(StaffRole::ContentLead);
        $this->expectException(\DomainException::class);
        app(PayrollService::class)->saveStructure($accounts, $worker, ['basic' => 30000]);
    }

    public function test_payroll_fixed_mode_with_advance_adjust(): void
    {
        $om = $this->om(); $worker = $this->staff(StaffRole::ContentLead);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000, 'allowances_total' => 5000, 'mode' => 'fixed']);
        $payroll->createAdvance($om, $worker, 10000, 'Emergency');
        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('10000.00', (string) $payslip->advance_adjusted);
        $this->assertSame('25000.00', (string) $payslip->net);
        // Advance applies only on release.
        $payroll->approveRun($om, $run);
        $payroll->releaseRun($om, $run, 'secret-password');
        $this->assertDatabaseHas('salary_advances', ['user_id' => $worker->id, 'status' => 'adjusted']);
        $this->assertSame('released', $payslip->fresh()->status);
    }

    public function test_attendance_mode_absent_deduction(): void
    {
        config(['dashboard.salary.working_days' => 26]);
        $om = $this->om(); $worker = $this->staff(StaffRole::Social);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 26000, 'mode' => 'attendance']);
        foreach (['2026-12-01', '2026-12-02'] as $date) {
            AttendanceSession::create(['user_id' => $worker->id, 'work_date' => $date, 'status' => 'absent']);
        }
        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame(2, $payslip->absent_days);
        $this->assertSame('2000.00', (string) $payslip->deductions); // 26000/26 x 2
        $this->assertSame('24000.00', (string) $payslip->net);
    }

    public function test_release_requires_om_and_password(): void
    {
        $om = $this->om(); $accounts = $this->staff(StaffRole::Accounts);
        $worker = $this->staff(StaffRole::Creative);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 20000]);
        $run = $payroll->generateRun($om, '2026-12');
        try {
            $payroll->releaseRun($accounts, $run, 'secret-password');
            $this->fail('Accounts must not release salary.');
        } catch (\DomainException $e) { $this->assertStringContainsString('Operation Manager', $e->getMessage()); }
        $this->expectException(\DomainException::class);
        $payroll->releaseRun($om, $run, 'wrong-password');
    }

    public function test_own_payslip_isolation(): void
    {
        $om = $this->om();
        $a = $this->staff(StaffRole::ContentLead); $b = $this->staff(StaffRole::Creative);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $a, ['basic' => 20000]);
        $payroll->saveStructure($om, $b, ['basic' => 22000]);
        $payroll->generateRun($om, '2026-12');
        $own = $payroll->ownPayslips($a);
        $this->assertCount(1, $own);
        $this->assertSame($a->id, $own->first()->user_id);
    }

    public function test_payment_release_refund_om_password_audit_and_accounts_cannot_release(): void
    {
        $om = $this->om(); $accounts = $this->staff(StaffRole::Accounts);
        $payments = app(PaymentService::class);
        $payment = $payments->create($accounts, [
            'type' => 'supplier', 'direction' => 'out', 'party_name' => 'Packaging Co',
            'amount' => 12000, 'method' => 'bank',
        ]);
        $this->assertSame('pending', $payment->status);
        try {
            $payments->transition($accounts, $payment, 'release', 'secret-password');
            $this->fail('Accounts must not release payment.');
        } catch (\DomainException $e) { $this->assertStringContainsString('Operation Manager', $e->getMessage()); }
        try {
            $payments->transition($om, $payment, 'release', 'wrong');
            $this->fail('Wrong password must block release.');
        } catch (\DomainException $e) { $this->assertStringContainsString('Password', $e->getMessage()); }
        $payments->transition($om, $payment, 'approve');
        $payments->transition($om, $payment, 'release', 'secret-password');
        $this->assertSame('released', $payment->fresh()->status);
        $payments->transition($om, $payment, 'refund', 'secret-password', 'Wrong account');
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'payment.release')->exists());
        $this->assertTrue(AuditLog::where('action', 'payment.refund')->exists());
    }

    public function test_payment_limit_blocks_accounts_over_limit(): void
    {
        config(['dashboard.payment.limits.accounts' => 50000]);
        $accounts = $this->staff(StaffRole::Accounts);
        $this->expectException(\DomainException::class);
        app(PaymentService::class)->create($accounts, [
            'type' => 'supplier', 'direction' => 'out', 'party_name' => 'Big Co', 'amount' => 60000,
        ]);
    }
}
