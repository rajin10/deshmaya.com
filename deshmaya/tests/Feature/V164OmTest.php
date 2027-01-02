<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ApprovalRequest;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V164 OM: future salary advance reserve, release reserve, ghost mirror, end-break no-op. */
class V164OmTest extends TestCase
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

    protected function payslip(PayrollRun $run, User $worker): Payslip
    {
        return Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail();
    }

    protected function futureStructure(
        User $om, User $worker, PayrollService $payroll): void
    {
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000,
            'effective_from' => now('Asia/Dhaka')
                ->addMonthNoOverflow()->startOfMonth()->toDateString(),
        ]);
    }

    public function test_v164_future_structure_cancelled_advance_reserve_clears(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Future Cancel V164');
        $worker = $this->staff(StaffRole::Social, 'Worker Future Cancel V164');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $advance = $payroll->createAdvance($om, $worker, 5000, 'Advance V164');
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run);
        $this->assertSame('5000.00',
            (string) $this->payslip($run, $worker)->advance_adjusted);

        $this->futureStructure($om, $worker, $payroll);
        // Future structure cholti month er approved run demote korbe na.
        $this->assertSame('approved', $run->fresh()->status);

        $payroll->cancelAdvance($om, $advance, 'Returned V164');
        $this->assertSame('draft', $run->fresh()->status);

        // Regenerate e kept payslip er stale reserve clear hobe,
        // basic purono structure er-i thakbe.
        $payroll->generateRun($om, $month);
        $payslip = $this->payslip($run, $worker);
        $this->assertSame('26000.00', (string) $payslip->basic);
        $this->assertSame('0.00', (string) $payslip->advance_adjusted);
        $this->assertSame('26000.00', (string) $payslip->net);
        $this->assertSame('26000.00', (string) $run->fresh()->total_net);
    }

    public function test_v164_future_structure_new_advance_reserves_on_regenerate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Future New V164');
        $worker = $this->staff(StaffRole::Social, 'Worker Future New V164');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run);
        $this->assertSame('26000.00',
            (string) $this->payslip($run, $worker)->net);

        $this->futureStructure($om, $worker, $payroll);
        $payroll->createAdvance($om, $worker, 5000, 'Advance V164');
        $this->assertSame('draft', $run->fresh()->status);

        // Kept payslip ei notun advance reserve bosbe.
        $payroll->generateRun($om, $month);
        $payslip = $this->payslip($run, $worker);
        $this->assertSame('26000.00', (string) $payslip->basic);
        $this->assertSame('5000.00', (string) $payslip->advance_adjusted);
        $this->assertSame('21000.00', (string) $payslip->net);
        $this->assertSame('21000.00', (string) $run->fresh()->total_net);
    }

    public function test_v164_release_blocks_unreserved_advance_until_regenerate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Release V164');
        $worker = $this->staff(StaffRole::Social, 'Worker Release V164');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run);

        // Generate er pore advance: demote hobe, regenerate
        // na kore abar approve-o hobe na (V177: approve ei
        // advance freshness check, release porjonto na).
        $advance = $payroll->createAdvance($om, $worker, 5000, 'Advance V164');
        $this->assertSame('draft', $run->fresh()->status);

        try {
            $payroll->approveRun($om, $run->fresh());
            $this->fail('Reserve chara advance approve hoye gelo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'Advance changed', $e->getMessage());
        }
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('outstanding', $advance->fresh()->status);

        // Regenerate + approve er pore release hobe, advance katbe.
        $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run->fresh());
        $payroll->releaseRun($om, $run->fresh(), 'secret-password');
        $this->assertSame('released', $run->fresh()->status);
        $this->assertSame('adjusted', $advance->fresh()->status);
        $this->assertSame('21000.00',
            (string) $this->payslip($run, $worker)->net);
    }

    public function test_v164_ghost_mirror_without_linked_id_cannot_approve(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ghost V164');
        $worker = $this->staff(StaffRole::Social, 'Worker Ghost V164');
        $approvals = app(ApprovalService::class);

        // Payload e id nai / array id — duitai ghost.
        foreach ([
            ['leave', []],
            ['overtime', ['overtime_request_id' => [123]]],
        ] as [$type, $payload]) {
            $ghost = ApprovalRequest::create([
                'type' => $type, 'title' => 'Ghost '.$type.' V164',
                'requester_id' => $worker->id, 'status' => 'pending',
                'payload' => $payload,
            ]);
            try {
                $approvals->decide($om, $ghost, 'approved');
                $this->fail('Id chara ghost mirror approve hoye gelo.');
            } catch (\DomainException $e) {
                $this->assertStringContainsString(
                    'not found', $e->getMessage());
            }
            $this->assertSame('pending', $ghost->fresh()->status);

            // Reject cholbe, stale queue clear hobe.
            $approvals->decide($om, $ghost->fresh(), 'rejected', 'Stale V164');
            $this->assertSame('rejected', $ghost->fresh()->status);
        }
    }

    public function test_v164_end_break_without_open_break_keeps_approved_payroll(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Break V164');
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'approved',
        ]);
        $session = AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(2),
            'status' => 'present',
        ]);
        $attendance = app(AttendanceService::class);

        // Khola break nai: no-op, approved payroll demote hobe na.
        $attendance->endBreak($worker);
        $this->assertSame('approved', $run->fresh()->status);

        // Sotti break thakle end hobe, payroll demote o hobe.
        $break = AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => now()->subMinutes(30),
        ]);
        $attendance->endBreak($worker);
        $this->assertNotNull($break->fresh()->ended_at);
        $this->assertSame('draft', $run->fresh()->status);
    }
}
