<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\LeaveRequest;
use App\Models\Payslip;
use App\Models\User;
use App\Services\ActionCentreService;
use App\Services\AttendanceService;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V172 OM: stale unpaid leave / OT rate approve block, leave missing check-in. */
class V172OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    /** @return array{0: string, 1: array<int, string>} prev month + non-Friday dates */
    protected function prevMonthDates(int $count): array
    {
        $start = now('Asia/Dhaka')->subMonthNoOverflow()->startOfMonth();
        $dates = [];
        for ($day = $start->copy(); count($dates) < $count; $day->addDay()) {
            if ($day->format('l') !== 'Friday') {
                $dates[] = $day->toDateString();
            }
        }

        return [$start->format('Y-m'), $dates];
    }

    protected function slip(int $runId, int $userId): Payslip
    {
        return Payslip::where('payroll_run_id', $runId)
            ->where('user_id', $userId)->firstOrFail();
    }

    public function test_v172_unpaid_leave_after_draft_blocks_approve(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Leave V172');
        $worker = $this->staff(StaffRole::Social, 'Worker Leave V172');
        [$month, $dates] = $this->prevMonthDates(2);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $run = $payroll->generateRun($om, $month);
        $this->assertSame(0,
            (int) $this->slip($run->id, $worker->id)->unpaid_leave_days);

        // Paid leave pore approve hole atkabe na.
        LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => $dates[0], 'to_date' => $dates[0],
            'reason' => 'Paid V172', 'status' => 'approved',
        ]);
        $payroll->approveRun($om, $run->fresh());
        $this->assertSame('approved', $run->fresh()->status);

        // Unpaid leave draft er pore — purono payslip
        // approve hobe na, regenerate lagbe.
        $payroll->generateRun($om, $month);
        LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'unpaid',
            'from_date' => $dates[1], 'to_date' => $dates[1],
            'reason' => 'Unpaid V172', 'status' => 'approved',
        ]);
        try {
            $payroll->approveRun($om, $run->fresh());
            $this->fail('Stale unpaid leave payslip approve holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'Regenerate payroll first', $e->getMessage());
        }
        $this->assertSame('draft', $run->fresh()->status);

        $payroll->generateRun($om, $month);
        $slip = $this->slip($run->id, $worker->id);
        $this->assertSame(1, (int) $slip->unpaid_leave_days);
        $this->assertSame('25000.00', (string) $slip->net);
        $payroll->approveRun($om, $run->fresh());
        $this->assertSame('approved', $run->fresh()->status);
    }

    public function test_v172_ot_rate_change_after_draft_blocks_approve(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Rate V172');
        $worker = $this->staff(StaffRole::Social, 'Worker Rate V172');
        [$month] = $this->prevMonthDates(1);
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
            'overtime_rate_per_hour' => 100, 'deductions_total' => 500,
        ]);
        $run = $payroll->generateRun($om, $month);
        $slip = $this->slip($run->id, $worker->id);
        $this->assertSame('100.00', (string) $slip->overtime_rate_per_hour);
        $this->assertSame('500.00', (string) $slip->structure_deductions);
        $this->assertSame('fixed', $slip->salary_mode);

        // Draft er pore OT rate bodlale approve atkabe.
        $payroll->saveStructure($om, $worker, [
            'overtime_rate_per_hour' => 200,
        ]);
        try {
            $payroll->approveRun($om, $run->fresh());
            $this->fail('Stale OT rate payslip approve holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'Salary structure changed after generate',
                $e->getMessage());
        }
        $this->assertSame('draft', $run->fresh()->status);

        $payroll->generateRun($om, $month);
        $this->assertSame('200.00', (string) $this->slip(
            $run->id, $worker->id)->overtime_rate_per_hour);
        $payroll->approveRun($om, $run->fresh());
        $this->assertSame('approved', $run->fresh()->status);
    }

    public function test_v172_approved_leave_worker_not_missing_check_in(): void
    {
        // Monday 12:00 Dhaka — shift+grace par.
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Asia/Dhaka'));
        try {
            $om = $this->staff(StaffRole::OperationManager, 'OM Miss V172');
            $worker = $this->staff(StaffRole::Social, 'Worker Miss V172');
            $attendance = app(AttendanceService::class);
            $baseline = $attendance->missingCheckInCount();
            $this->assertGreaterThanOrEqual(2, $baseline);

            // Leave session row nai, sudhu approved leave.
            $onLeave = $this->staff(StaffRole::ContentLead, 'Leave Miss V172');
            LeaveRequest::create([
                'user_id' => $onLeave->id, 'type' => 'casual',
                'from_date' => '2026-12-28', 'to_date' => '2026-12-28',
                'reason' => 'Leave V172', 'status' => 'approved',
            ]);

            $this->assertSame($baseline, $attendance->missingCheckInCount());
            $result = app(ActionCentreService::class)->forUser($om);
            $missing = collect($result['items'])
                ->where('type', 'missing_check_in');
            $this->assertSame($baseline,
                $result['counts']['missing_check_in'] ?? 0);
            $this->assertFalse($missing->contains(
                fn (array $i) => ($i['person'] ?? null) === 'Leave Miss V172'));
            $own = app(ActionCentreService::class)->forUser($onLeave);
            $this->assertSame(0, $own['counts']['missing_check_in'] ?? 0);
        } finally {
            Carbon::setTestNow();
        }
    }
}
