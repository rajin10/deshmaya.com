<?php
namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryAdvance;
use App\Models\SalaryAdjustment;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Salary/payroll (Step 8) — Operation Manager 100% control.
 * OM sets structures, generates payroll from attendance + approved
 * overtime + leave, adjusts with reason, approves and releases
 * (password re-auth + audit). User sees own payslip only.
 * Fixed vs attendance-deduction mode is config (default fixed,
 * pending Fahad lock); per-user override in structure.
 */
class PayrollService
{
    public function available(): bool
    {
        try { return Schema::hasTable('salary_structures') && Schema::hasTable('payslips'); }
        catch (\Throwable $e) { return false; }
    }

    public function isManager(?User $u): bool { return (bool) $u && ($u->isOperationManager() || $u->is_admin); }

    private function guardManager(User $actor): void
    {
        if (! $this->available()) throw new \DomainException('Salary is starting; database update pending.');
        if (! $this->isManager($actor)) throw new \DomainException('Only Operation Manager controls salary.');
    }

    private function reauth(User $actor, ?string $password): void
    {
        if (! $password || ! Hash::check($password, (string) $actor->password)) {
            throw new \DomainException('Password confirmation failed.');
        }
    }

    public function saveStructure(User $actor, User $user, array $data): SalaryStructure
    {
        $this->guardManager($actor);
        $allow = $data['allowances'] ?? null; $ded = $data['deductions'] ?? null;
        $payload = [
            'basic' => Money::maxZero($data['basic'] ?? 0),
            'allowances' => is_array($allow) ? $allow : null,
            'allowances_total' => Money::maxZero($data['allowances_total'] ?? (is_array($allow) ? Money::add(...array_values($allow)) : 0)),
            'overtime_rate_per_hour' => Money::maxZero($data['overtime_rate_per_hour'] ?? 0),
            'bonus_rules' => is_array($data['bonus_rules'] ?? null) ? $data['bonus_rules'] : null,
            'deductions' => is_array($ded) ? $ded : null,
            'deductions_total' => Money::maxZero($data['deductions_total'] ?? (is_array($ded) ? Money::add(...array_values($ded)) : 0)),
            'mode' => in_array($data['mode'] ?? null, ['fixed', 'attendance'], true) ? $data['mode'] : null,
            'effective_from' => $data['effective_from'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
        $before = SalaryStructure::where('user_id', $user->id)->first()?->toArray();
        $structure = SalaryStructure::updateOrCreate(['user_id' => $user->id], $payload);
        Audit::log('salary_structure.saved', $structure, $before, $structure->toArray(), $data['reason'] ?? null, $actor);
        return $structure;
    }

    public function structures(): Collection
    {
        if (! $this->available()) return collect();
        try { return SalaryStructure::with('user')->get(); } catch (\Throwable $e) { return collect(); }
    }

    public function generateRun(User $actor, string $month): PayrollRun
    {
        $this->guardManager($actor);
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) throw new \DomainException('Month must be YYYY-MM.');
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $run = PayrollRun::firstOrCreate(['month' => $month], ['status' => 'draft', 'generated_by' => $actor->id]);
        if ($run->status === 'released') throw new \DomainException('Payroll already released for '.$month.'.');
        $workingDays = max(1, (int) config('dashboard.salary.working_days', 26));

        DB::transaction(function () use ($run, $start, $end, $workingDays, $actor) {
            $total = 0;
            foreach (SalaryStructure::with('user')->where('is_active', true)->get() as $s) {
                if ($s->effective_from && $s->effective_from->gt($end)) continue;
                $uid = $s->user_id;
                $absent = $late = $otMinutes = 0;
                try {
                    $absent = AttendanceSession::where('user_id', $uid)->whereDate('work_date', '>=', $start->toDateString())->whereDate('work_date', '<=', $end->toDateString())->where('status', 'absent')->count();
                    $late = AttendanceSession::where('user_id', $uid)->whereDate('work_date', '>=', $start->toDateString())->whereDate('work_date', '<=', $end->toDateString())->where('status', 'late')->count();
                    $otMinutes = (int) OvertimeRequest::where('user_id', $uid)->where('status', 'approved')
                        ->whereDate('work_date', '>=', $start->toDateString())->whereDate('work_date', '<=', $end->toDateString())->sum('minutes');
                } catch (\Throwable $e) { /* attendance tables pending */ }
                $unpaidLeaveDays = 0;
                try {
                    foreach (LeaveRequest::where('user_id', $uid)->where('status', 'approved')->where('type', 'unpaid')
                        ->where('from_date', '<=', $end)->where('to_date', '>=', $start)->get() as $leave) {
                        $from = $leave->from_date->max($start); $to = $leave->to_date->min($end);
                        $unpaidLeaveDays += (int) $from->diffInDays($to) + 1;
                    }
                } catch (\Throwable $e) { }
                $gross = Money::add($s->basic, $s->allowances_total);
                $otAmount = Money::mul($s->overtime_rate_per_hour, $otMinutes / 60);
                $mode = $s->mode ?: config('dashboard.salary.mode', 'fixed');
                $deductions = Money::minor($s->deductions_total);
                if ($mode === 'attendance') {
                    $perDay = Money::minor($gross) / $workingDays;
                    $deductions += (int) round($perDay * $absent * (float) config('dashboard.salary.absent_day_fraction', 1));
                    $deductions += (int) round($perDay * $late * (float) config('dashboard.salary.late_day_fraction', 0));
                }
                if (config('dashboard.salary.unpaid_leave_deduct', true) && $unpaidLeaveDays > 0) {
                    $deductions += (int) round((Money::minor($gross) / $workingDays) * $unpaidLeaveDays);
                }
                $bonus = 0;
                try {
                    $bonus = SalaryAdjustment::where('user_id', $uid)->whereNull('payslip_id')
                        ->whereBetween('created_at', [$start, $end])->whereIn('type', ['bonus', 'commission'])
                        ->get()->sum(fn ($a) => Money::minor($a->amount));
                    $deductions += SalaryAdjustment::where('user_id', $uid)->whereNull('payslip_id')
                        ->whereBetween('created_at', [$start, $end])->where('type', 'deduction')
                        ->get()->sum(fn ($a) => Money::minor($a->amount));
                } catch (\Throwable $e) { }
                $netBeforeAdvance = max(0, Money::minor($gross) + Money::minor($otAmount) + $bonus - $deductions);
                $advanceOutstanding = SalaryAdvance::where('user_id', $uid)->whereIn('status', ['outstanding', 'partially'])
                    ->get()->sum(fn ($a) => Money::minor($a->outstanding()));
                $advanceAdjusted = min($netBeforeAdvance, max(0, $advanceOutstanding));
                $net = $netBeforeAdvance - $advanceAdjusted;
                Payslip::updateOrCreate(['payroll_run_id' => $run->id, 'user_id' => $uid], [
                    'basic' => $s->basic, 'allowances' => $s->allowances_total,
                    'overtime_minutes' => $otMinutes, 'overtime_amount' => $otAmount,
                    'bonus' => Money::str($bonus), 'deductions' => Money::str($deductions),
                    'advance_adjusted' => Money::str($advanceAdjusted),
                    'absent_days' => $absent, 'late_days' => $late,
                    'net' => Money::str($net),
                    'status' => Payslip::where('payroll_run_id', $run->id)->where('user_id', $uid)->value('status') === 'held' ? 'held' : 'draft',
                ]);
                $total += $net;
            }
            $run->update(['total_net' => Money::str($total), 'generated_by' => $actor->id,
                'status' => $run->status === 'approved' ? 'approved' : 'draft']);
        });
        Audit::log('payroll.generated', $run, null, ['month' => $month, 'total_net' => $run->total_net], null, $actor);
        return $run->fresh('payslips.user');
    }

    public function adjustPayslip(User $actor, Payslip $payslip, string $type, mixed $amount, string $reason): Payslip
    {
        $this->guardManager($actor);
        if ($payslip->status === 'released') throw new \DomainException('Released payslip cannot change.');
        if (! in_array($type, ['bonus', 'deduction', 'commission'], true)) throw new \DomainException('Unknown adjustment type.');
        $before = $payslip->toArray();
        SalaryAdjustment::create(['payslip_id' => $payslip->id, 'user_id' => $payslip->user_id,
            'type' => $type, 'amount' => Money::maxZero($amount), 'reason' => $reason, 'created_by' => $actor->id]);
        if ($type === 'deduction') {
            $payslip->deductions = Money::add($payslip->deductions, $amount);
            $payslip->net = Money::maxZero(Money::sub($payslip->net, $amount));
        } else {
            $payslip->bonus = Money::add($payslip->bonus, $amount);
            $payslip->net = Money::add($payslip->net, $amount);
        }
        $payslip->save();
        $run = $payslip->run;
        if ($run) $run->update(['total_net' => Money::str($run->payslips()->get()->sum(fn ($p) => Money::minor($p->net)))]);
        Audit::log('payslip.adjusted', $payslip, $before, $payslip->toArray(), $reason, $actor);
        return $payslip;
    }

    public function approveRun(User $actor, PayrollRun $run): PayrollRun
    {
        $this->guardManager($actor);
        $before = $run->toArray();
        $run->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
        $run->payslips()->where('status', 'draft')->update(['status' => 'approved']);
        Audit::log('payroll.approved', $run, $before, $run->toArray(), null, $actor);
        return $run;
    }

    public function releaseRun(User $actor, PayrollRun $run, ?string $password): PayrollRun
    {
        $this->guardManager($actor); $this->reauth($actor, $password);
        if ($run->status === 'released') throw new \DomainException('Already released.');
        $before = $run->toArray();
        DB::transaction(function () use ($run, $actor) {
            foreach ($run->payslips()->where('status', '!=', 'held')->get() as $payslip) {
                $this->applyAdvance($payslip);
                $payslip->update(['status' => 'released']);
            }
            $run->update(['status' => 'released', 'released_by' => $actor->id, 'released_at' => now()]);
        });
        Audit::log('payroll.released', $run, $before, $run->fresh()->toArray(), null, $actor);
        return $run;
    }

    public function holdPayslip(User $actor, Payslip $payslip, bool $hold = true): Payslip
    {
        $this->guardManager($actor);
        if ($payslip->status === 'released') throw new \DomainException('Released payslip cannot be held.');
        $before = $payslip->toArray();
        $payslip->update(['status' => $hold ? 'held' : 'approved']);
        Audit::log($hold ? 'payslip.held' : 'payslip.unheld', $payslip, $before, $payslip->toArray(), null, $actor);
        return $payslip;
    }

    private function applyAdvance(Payslip $payslip): void
    {
        $remaining = Money::minor($payslip->advance_adjusted);
        if ($remaining <= 0) return;
        foreach (SalaryAdvance::where('user_id', $payslip->user_id)->whereIn('status', ['outstanding', 'partially'])->orderBy('given_at')->get() as $advance) {
            if ($remaining <= 0) break;
            $take = min($remaining, Money::minor($advance->outstanding()));
            if ($take <= 0) continue;
            $adjusted = Money::minor($advance->adjusted_amount) + $take;
            $advance->update(['adjusted_amount' => Money::str($adjusted),
                'status' => $adjusted >= Money::minor($advance->amount) ? 'adjusted' : 'partially']);
            $remaining -= $take;
        }
    }

    public function createAdvance(User $actor, User $user, mixed $amount, string $reason): SalaryAdvance
    {
        $this->guardManager($actor);
        $advance = SalaryAdvance::create(['user_id' => $user->id, 'amount' => Money::maxZero($amount),
            'given_at' => now(), 'reason' => $reason, 'status' => 'outstanding', 'created_by' => $actor->id]);
        Audit::log('salary_advance.created', $advance, null, $advance->toArray(), $reason, $actor);
        return $advance;
    }

    /** OM79: cancel remaining advance. Reason required, audit-logged. */
    public function cancelAdvance(User $actor, SalaryAdvance $advance, string $reason): SalaryAdvance
    {
        $this->guardManager($actor);
        if (trim($reason) === '') {
            throw new \DomainException('Cancel needs a reason.');
        }
        if (! in_array($advance->status, ['outstanding', 'partially'], true)) {
            throw new \DomainException('Only an outstanding advance can be cancelled.');
        }
        $before = $advance->only(['status', 'amount', 'adjusted_amount']);
        $advance->update(['status' => 'cancelled']);
        Audit::log('salary_advance.cancelled', $advance, $before,
            $advance->only(['status', 'amount', 'adjusted_amount']), $reason, $actor);

        return $advance;
    }

    /** OM79: manual adjust (money returned / waived). Reason + audit. */
    public function adjustAdvance(User $actor, SalaryAdvance $advance, mixed $amount, string $reason): SalaryAdvance
    {
        $this->guardManager($actor);
        if (trim($reason) === '') {
            throw new \DomainException('Adjust needs a reason.');
        }
        if (! in_array($advance->status, ['outstanding', 'partially'], true)) {
            throw new \DomainException('Only an outstanding advance can be adjusted.');
        }
        $take = min(Money::minor($amount), Money::minor($advance->outstanding()));
        if ($take <= 0) {
            throw new \DomainException('Adjust amount must be more than 0.');
        }
        $before = $advance->only(['status', 'amount', 'adjusted_amount']);
        $adjusted = Money::minor($advance->adjusted_amount) + $take;
        $advance->update(['adjusted_amount' => Money::str($adjusted),
            'status' => $adjusted >= Money::minor($advance->amount) ? 'adjusted' : 'partially']);
        Audit::log('salary_advance.adjusted', $advance, $before,
            $advance->only(['status', 'amount', 'adjusted_amount']), $reason, $actor);

        return $advance;
    }

    public function ownPayslips(User $user): Collection
    {
        if (! $this->available()) return collect();
        try { return Payslip::with('run')->where('user_id', $user->id)->latest()->get(); }
        catch (\Throwable $e) { return collect(); }
    }

    public function runs(): Collection
    {
        if (! $this->available()) return collect();
        try { return PayrollRun::with('payslips.user')->latest('month')->get(); }
        catch (\Throwable $e) { return collect(); }
    }

    public function advancesFor(?User $viewer): Collection
    {
        if (! $this->available() || ! $viewer) return collect();
        try {
            $q = SalaryAdvance::with('user')->latest('given_at');
            if (! $this->isManager($viewer)) $q->where('user_id', $viewer->id);
            return $q->get();
        } catch (\Throwable $e) { return collect(); }
    }

    public function advanceOutstandingTotal(): string
    {
        if (! $this->available()) return '0.00';
        try {
            return Money::str(SalaryAdvance::whereIn('status', ['outstanding', 'partially'])->get()
                ->sum(fn ($a) => Money::minor($a->outstanding())));
        } catch (\Throwable $e) { return '0.00'; }
    }

    public function currentRun(): ?PayrollRun
    {
        if (! $this->available()) return null;
        try { return PayrollRun::where('month', now()->format('Y-m'))->first(); }
        catch (\Throwable $e) { return null; }
    }
}
