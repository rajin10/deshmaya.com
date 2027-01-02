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
        // Advance given_at = aj; run month 2026-12 fixed, tai
        // clock oi month ei rakho (na hole advance porer
        // month er bole reserve hobe na — V100 rule).
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-15 12:00:00', 'Asia/Dhaka'));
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

    public function test_v118_release_applies_exactly_reserved_advance(): void
    {
        // Advance given_at = aj; run month 2026-12 fixed, tai
        // clock oi month ei rakho (na hole advance porer
        // month er bole reserve hobe na — V100 rule).
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-15 12:00:00', 'Asia/Dhaka'));
        $om = $this->om(); $worker = $this->staff(StaffRole::ContentLead);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000, 'mode' => 'fixed']);
        $first = $payroll->createAdvance($om, $worker, 4000, 'One');
        $second = $payroll->createAdvance($om, $worker, 6000, 'Two');
        $run = $payroll->generateRun($om, '2026-12');
        $payroll->approveRun($om, $run);
        $payroll->releaseRun($om, $run, 'secret-password');
        $this->assertSame('adjusted', $first->fresh()->status);
        $this->assertSame('adjusted', $second->fresh()->status);
        $this->assertSame('released', $run->fresh()->status);
    }

    public function test_v118_release_blocked_when_advance_cancelled_after_generate(): void
    {
        // V118: cancel race e reserved taka hariye release hobe
        // na. V163: cancel approved run demote kore dey, tai
        // release approve-first error e atke, regenerate lagbe.
        // Advance given_at = aj; run month 2026-12 fixed, tai
        // clock oi month ei rakho (na hole advance porer
        // month er bole reserve hobe na — V100 rule).
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-15 12:00:00', 'Asia/Dhaka'));
        $om = $this->om(); $worker = $this->staff(StaffRole::Social);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000, 'mode' => 'fixed']);
        $advance = $payroll->createAdvance($om, $worker, 5000, 'Emergency');
        $run = $payroll->generateRun($om, '2026-12');
        $payroll->approveRun($om, $run);
        $payroll->cancelAdvance($om, $advance, 'Returned cash');
        $this->assertSame('draft', $run->fresh()->status);
        try {
            $payroll->releaseRun($om, $run, 'secret-password');
            $this->fail('Release must block when reserved advance is gone.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Approve payroll first', $e->getMessage());
        }
        $this->assertDatabaseMissing('payslips', ['status' => 'released']);
    }

    public function test_v118_idem_token_mismatch_blocked_same_retry_dedupes(): void
    {
        $om = $this->om(); $worker = $this->staff(StaffRole::Creative);
        $accounts = $this->staff(StaffRole::Accounts);
        $payroll = app(PayrollService::class);
        $token = 'v118-token-advance';

        $advance = $payroll->createAdvance($om, $worker, 500, 'Advance', $token);
        $retry = $payroll->createAdvance($om, $worker, 500, 'Advance', $token);
        $this->assertSame($advance->id, $retry->id);
        try {
            $payroll->createAdvance($om, $worker, 900, 'Advance', $token);
            $this->fail('Different amount with same token must block.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('different advance', $e->getMessage());
        }
        $this->assertDatabaseCount('salary_advances', 1);

        $payments = app(PaymentService::class);
        $payment = $payments->create($om, ['type' => 'supplier', 'direction' => 'out',
            'party_name' => 'Supplier', 'amount' => 100, 'idem_key' => 'v118-token-payment']);
        $retryPayment = $payments->create($om, ['type' => 'supplier', 'direction' => 'out',
            'party_name' => 'Supplier', 'amount' => 100, 'idem_key' => 'v118-token-payment']);
        $this->assertSame($payment->id, $retryPayment->id);
        try {
            $payments->create($om, ['type' => 'supplier', 'direction' => 'out',
                'party_name' => 'Other Party', 'amount' => 100, 'idem_key' => 'v118-token-payment']);
            $this->fail('Different party with same token must block.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('different payment', $e->getMessage());
        }
        $this->assertDatabaseCount('payments', 1);

        $payroll->saveStructure($om, $worker, ['basic' => 20000, 'mode' => 'fixed']);
        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $payroll->adjustPayslip($om, $payslip, 'bonus', 1000, 'Bonus', 'v118-token-adjust');
        $netAfter = (string) $payslip->fresh()->net;
        $payroll->adjustPayslip($om, $payslip, 'bonus', 1000, 'Bonus', 'v118-token-adjust');
        $this->assertSame($netAfter, (string) $payslip->fresh()->net);
        try {
            $payroll->adjustPayslip($om, $payslip, 'bonus', 2000, 'Bonus', 'v118-token-adjust');
            $this->fail('Different amount with same token must block.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('different adjustment', $e->getMessage());
        }

        // Non-manager duplicate token diye payslip net pabe na.
        $this->actingAs($accounts)->postJson(route('payslips.adjust', $payslip), [
            'type' => 'bonus', 'amount' => 1000, 'reason' => 'Bonus',
            '_idem' => 'v118-token-adjust',
        ])->assertStatus(422)->assertJsonMissingPath('net');
    }

    public function test_v118_structure_active_effective_and_skipped_message(): void
    {
        $om = $this->om();
        $inactive = $this->staff(StaffRole::Social);
        $active = $this->staff(StaffRole::Creative);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $active, ['basic' => 20000, 'mode' => 'fixed']);

        $this->actingAs($om)->postJson(route('salary.structures.store'), [
            'user_id' => $inactive->id, 'basic' => 15000, 'mode' => 'fixed',
            'is_active' => '0', 'effective_from' => '2027-01-15',
        ])->assertOk();
        $this->assertDatabaseHas('salary_structures', [
            'user_id' => $inactive->id, 'is_active' => 0,
        ]);

        $run = $payroll->generateRun($om, '2026-12');
        $this->assertSame(1, (int) $run->getAttribute('_skipped_structures'));
        $this->assertNull($run->payslips->firstWhere('user_id', $inactive->id));

        $this->actingAs($om)->postJson(route('payroll.generate'), ['month' => '2026-12'])
            ->assertOk()
            ->assertJsonPath('skipped_structures', 1)
            ->assertJsonFragment(['message' => 'Payroll generated for 2026-12. 1 structure(s) skipped (inactive or future effective date).']);

        // Page e Active/Effective column + inactive picker option.
        $inactive->forceFill(['is_active' => false])->save();
        $this->actingAs($om)->get('/operations/salary-payroll')->assertOk()
            ->assertSee('Inactive')
            ->assertSee('2027-01-15')
            ->assertSee($inactive->name.' (inactive)');
    }

    public function test_v137_unpaid_leave_today_is_deducted(): void
    {
        // Ajker unpaid leave timezone compare e baad jeto.
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-30 10:00:00', 'Asia/Dhaka'));
        config(['dashboard.salary.working_days' => 26]);
        $om = $this->om(); $worker = $this->staff(StaffRole::ContentLead);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 26000, 'mode' => 'fixed']);
        \App\Models\LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'unpaid',
            'from_date' => '2026-12-30', 'to_date' => '2026-12-30',
            'reason' => 'Personal', 'status' => 'approved',
        ]);
        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('1000.00', (string) $payslip->deductions); // 26000/26 x 1
        $this->assertSame('25000.00', (string) $payslip->net);
    }

}
