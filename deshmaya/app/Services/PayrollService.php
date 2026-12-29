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

    /** V100: money target must be active staff, like task assign. */
    private function guardMoneyTarget(User $user): void
    {
        if (($user->role === null && ! $user->is_admin)
            || $user->is_active === false) {
            throw new \DomainException('Choose an active staff member for salary.');
        }
    }

    public function saveStructure(User $actor, User $user, array $data): SalaryStructure
    {
        $this->guardManager($actor);
        // Existing structure of a now-inactive person may still be
        // switched off; a new/active one may not be created.
        if (! SalaryStructure::where('user_id', $user->id)->exists()
            || ($data['is_active'] ?? true)) {
            $this->guardMoneyTarget($user);
        }
        $existing = SalaryStructure::where('user_id', $user->id)->first();
        // V96: field na pathale (stale/partial form) ager value thakbe —
        // age allowances/overtime/deductions/mode 0/null hoye jeto, ar
        // inactive structure nije nije active hoye jeto. Explicit
        // null/0 pathale clear/set hobe, absent mane clear na.
        $has = fn (string $key) => array_key_exists($key, $data);
        $allow = $data['allowances'] ?? null; $ded = $data['deductions'] ?? null;
        $payload = [
            'basic' => $has('basic')
                ? Money::maxZero($data['basic'] ?? 0)
                : Money::maxZero($existing?->basic ?? 0),
            'allowances' => $has('allowances')
                ? (is_array($allow) ? $allow : null)
                : $existing?->allowances,
            'allowances_total' => $has('allowances_total') || $has('allowances')
                ? Money::maxZero($data['allowances_total'] ?? (is_array($allow) ? Money::add(...array_values($allow)) : 0))
                : Money::maxZero($existing?->allowances_total ?? 0),
            'overtime_rate_per_hour' => $has('overtime_rate_per_hour')
                ? Money::maxZero($data['overtime_rate_per_hour'] ?? 0)
                : Money::maxZero($existing?->overtime_rate_per_hour ?? 0),
            'bonus_rules' => $has('bonus_rules')
                ? (is_array($data['bonus_rules'] ?? null) ? $data['bonus_rules'] : null)
                : $existing?->bonus_rules,
            'deductions' => $has('deductions')
                ? (is_array($ded) ? $ded : null)
                : $existing?->deductions,
            'deductions_total' => $has('deductions_total') || $has('deductions')
                ? Money::maxZero($data['deductions_total'] ?? (is_array($ded) ? Money::add(...array_values($ded)) : 0))
                : Money::maxZero($existing?->deductions_total ?? 0),
            'mode' => $has('mode')
                ? (in_array($data['mode'] ?? null, ['fixed', 'attendance'], true) ? $data['mode'] : null)
                : $existing?->mode,
            'effective_from' => $has('effective_from')
                ? ($data['effective_from'] ?? null)
                : $existing?->effective_from?->toDateString(),
            'is_active' => $has('is_active')
                ? (bool) $data['is_active']
                : (bool) ($existing?->is_active ?? true),
        ];
        $before = $existing?->toArray();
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
        // V99: future month er payroll generate/approve/release
        // kore advance ekhon-i kata jeto. Cholti month porjonto.
        if ($month > now('Asia/Dhaka')->format('Y-m')) throw new \DomainException('Future month payroll cannot be generated yet.');
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        // V101: cholti month er future din er approved overtime /
        // unpaid leave / absent agei pay/deduct hoto (5 tarikh e
        // generate korle 28 tarikh er OT o taka peto). Aj porjonto.
        $capEnd = $end->copy()->min(now('Asia/Dhaka')->startOfDay());
        $run = PayrollRun::firstOrCreate(['month' => $month], ['status' => 'draft', 'generated_by' => $actor->id]);
        if ($run->status === 'released') throw new \DomainException('Payroll already released for '.$month.'.');
        $workingDays = max(1, (int) config('dashboard.salary.working_days', 26));

        DB::transaction(function () use ($run, $start, $end, $capEnd, $workingDays, $actor) {
            $total = 0;
            $generatedUserIds = [];
            foreach (SalaryStructure::with('user')->where('is_active', true)->get() as $s) {
                if ($s->effective_from && $s->effective_from->gt($end)) continue;
                // V100: deactivated / non-staff account gets no payslip.
                if ($s->user && (($s->user->role === null && ! $s->user->is_admin)
                    || $s->user->is_active === false)) continue;
                $uid = $s->user_id;
                $absent = $late = $otMinutes = 0;
                $absentDates = [];
                try {
                    // V102: absent date list rakha hoy, weekly-off ar
                    // approved unpaid-leave din pore baad jabe (double
                    // deduction na hoy).
                    $absentDates = AttendanceSession::where('user_id', $uid)->whereDate('work_date', '>=', $start->toDateString())->whereDate('work_date', '<=', $capEnd->toDateString())->where('status', 'absent')
                        ->pluck('work_date')
                        ->map(fn ($d) => Carbon::parse($d)->toDateString())
                        ->all();
                    $absent = count($absentDates);
                    $late = AttendanceSession::where('user_id', $uid)->whereDate('work_date', '>=', $start->toDateString())->whereDate('work_date', '<=', $capEnd->toDateString())->where('status', 'late')->count();
                    $otMinutes = (int) OvertimeRequest::where('user_id', $uid)->where('status', 'approved')
                        ->whereDate('work_date', '>=', $start->toDateString())->whereDate('work_date', '<=', $capEnd->toDateString())->sum('minutes');
                } catch (\Throwable $e) { /* attendance tables pending */ }
                $unpaidLeaveDays = 0;
                $unpaidLeaveDates = [];
                try {
                    // V100: calendar days charged weekly-off (Friday)
                    // and days actually worked. Count only working
                    // days with no check-in.
                    $weeklyOff = (array) config('dashboard.attendance.weekly_off', ['Friday']);
                    $worked = AttendanceSession::where('user_id', $uid)
                        ->whereDate('work_date', '>=', $start->toDateString())
                        ->whereDate('work_date', '<=', $capEnd->toDateString())
                        ->whereNotNull('check_in_at')
                        ->pluck('work_date')
                        ->map(fn ($d) => Carbon::parse($d)->toDateString())
                        ->flip();
                    foreach (LeaveRequest::where('user_id', $uid)->where('status', 'approved')->where('type', 'unpaid')
                        ->where('from_date', '<=', $end)->where('to_date', '>=', $start)->get() as $leave) {
                        $from = $leave->from_date->max($start); $to = $leave->to_date->min($capEnd);
                        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                            $unpaidLeaveDates[$day->toDateString()] = true;
                            if (in_array($day->format('l'), $weeklyOff, true)) continue;
                            if (isset($worked[$day->toDateString()])) continue;
                            $unpaidLeaveDays++;
                        }
                    }
                } catch (\Throwable $e) { }
                // V102: weekly-off (Friday) / unpaid-leave dine absent
                // row thakleo absent deduction hobe na.
                $weeklyOffDays = (array) config('dashboard.attendance.weekly_off', ['Friday']);
                $absent = count(array_filter($absentDates, fn ($d) =>
                    ! in_array(Carbon::parse($d)->format('l'), $weeklyOffDays, true)
                    && ! isset($unpaidLeaveDates[$d])));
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
                    // V99: Adjust diye deya bonus/deduction payslip
                    // er sathe linked thake. Regenerate e sudhu
                    // unlinked dhora hoto, tai manual adjustment
                    // chupchap hariye jeto. Linked gulao abar jog.
                    $existingPayslipId = Payslip::where('payroll_run_id', $run->id)
                        ->where('user_id', $uid)->value('id');
                    if ($existingPayslipId) {
                        $bonus += SalaryAdjustment::where('payslip_id', $existingPayslipId)
                            ->whereIn('type', ['bonus', 'commission'])
                            ->get()->sum(fn ($a) => Money::minor($a->amount));
                        $deductions += SalaryAdjustment::where('payslip_id', $existingPayslipId)
                            ->where('type', 'deduction')
                            ->get()->sum(fn ($a) => Money::minor($a->amount));
                    }
                } catch (\Throwable $e) { }
                $netBeforeAdvance = max(0, Money::minor($gross) + Money::minor($otAmount) + $bonus - $deductions);
                // V100: advance given after this month must not cut
                // this month, and the same advance reserved in
                // another unreleased run must not cut twice.
                $advanceOutstanding = SalaryAdvance::where('user_id', $uid)->whereIn('status', ['outstanding', 'partially'])
                    ->where('given_at', '<=', $end->copy()->endOfDay())
                    ->get()->sum(fn ($a) => Money::minor($a->outstanding()));
                $reservedElsewhere = Payslip::where('user_id', $uid)
                    ->where('payroll_run_id', '!=', $run->id)
                    ->whereHas('run', fn ($q) => $q->whereIn('status', ['draft', 'approved']))
                    ->get()->sum(fn ($p) => Money::minor($p->advance_adjusted));
                $advanceOutstanding = max(0, $advanceOutstanding - $reservedElsewhere);
                $advanceAdjusted = min($netBeforeAdvance, max(0, $advanceOutstanding));
                $net = $netBeforeAdvance - $advanceAdjusted;
                $heldBefore = Payslip::where('payroll_run_id', $run->id)
                    ->where('user_id', $uid)->value('status') === 'held';
                Payslip::updateOrCreate(['payroll_run_id' => $run->id, 'user_id' => $uid], [
                    'basic' => $s->basic, 'allowances' => $s->allowances_total,
                    'overtime_minutes' => $otMinutes, 'overtime_amount' => $otAmount,
                    'bonus' => Money::str($bonus), 'deductions' => Money::str($deductions),
                    'advance_adjusted' => Money::str($advanceAdjusted),
                    'absent_days' => $absent, 'late_days' => $late,
                    'net' => Money::str($net),
                    'status' => $heldBefore ? 'held' : 'draft',
                ]);
                // V101: held payslip total e dhukto, release e
                // jaito na — confirm + report e taka beshi dekhato.
                if (! $heldBefore) $total += $net;
                $generatedUserIds[] = $uid;
            }
            // V100: structure deactivated / effective_from moved
            // after first generate left a stale payslip: total
            // excluded it but approve+release still paid it.
            // Remove payslips not regenerated this time; unlink
            // manual adjustments so bonus/deduction is not lost.
            $stale = Payslip::where('payroll_run_id', $run->id)
                ->when($generatedUserIds !== [],
                    fn ($q) => $q->whereNotIn('user_id', $generatedUserIds))
                ->get();
            foreach ($stale as $stalePayslip) {
                SalaryAdjustment::where('payslip_id', $stalePayslip->id)
                    ->update(['payslip_id' => null]);
                $stalePayslip->delete();
            }
            // V97: approved run regenerate korle number bodle jeto
            // kintu status approved thakto — unapproved taka release
            // hoto. Regenerate mane abar draft, abar approve lagbe.
            $run->update(['total_net' => Money::str($total), 'generated_by' => $actor->id,
                'status' => 'draft']);
        });
        Audit::log('payroll.generated', $run, null, ['month' => $month, 'total_net' => $run->total_net], null, $actor);
        return $run->fresh('payslips.user');
    }

    public function adjustPayslip(User $actor, Payslip $payslip, string $type, mixed $amount, string $reason): Payslip
    {
        $this->guardManager($actor);
        // V92: held payslip run release er poreo adjust kora jeto —
        // released month er total pore bodle jeto. Run released hole bondho.
        if ($payslip->status === 'released' || $payslip->run?->status === 'released') {
            throw new \DomainException('Released payslip cannot change.');
        }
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
        // V97: approved payslip/run adjust korle approved total
        // bodle jeto re-approve charai. Adjust mane abar draft.
        if ($payslip->status === 'approved') $payslip->status = 'draft';
        $payslip->save();
        $run = $payslip->run;
        if ($run) $run->update([
            'total_net' => Money::str($run->payslips()->where('status', '!=', 'held')->get()->sum(fn ($p) => Money::minor($p->net))),
            'status' => $run->status === 'approved' ? 'draft' : $run->status,
        ]);
        Audit::log('payslip.adjusted', $payslip, $before, $payslip->toArray(), $reason, $actor);
        return $payslip;
    }

    public function approveRun(User $actor, PayrollRun $run): PayrollRun
    {
        $this->guardManager($actor);

        return DB::transaction(function () use ($actor, $run) {
            // V102: stale model diye released run abar approve hoto.
            // Lock kore fresh status check korei approve.
            $fresh = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            // V92: released run abar approve hole status approved e neme
            // jeto, tarpor abar release kore advance duibar kata jeto.
            if ($fresh->status === 'released') {
                throw new \DomainException('Payroll already released for '.$fresh->month.'.');
            }
            $before = $fresh->toArray();
            $fresh->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $fresh->payslips()->where('status', 'draft')->update(['status' => 'approved']);
            Audit::log('payroll.approved', $fresh, $before, $fresh->toArray(), null, $actor);

            return $fresh;
        });
    }

    public function releaseRun(User $actor, PayrollRun $run, ?string $password): PayrollRun
    {
        $this->guardManager($actor); $this->reauth($actor, $password);
        $before = $run->toArray();
        $released = DB::transaction(function () use ($run, $actor) {
            // V102: stale model diye duibar release / draft release
            // hoto. Lock kore fresh status check korei release.
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status === 'released') throw new \DomainException('Already released.');
            // V97: draft run approve charai release hoto.
            if ($run->status !== 'approved') throw new \DomainException('Approve payroll first, then release.');
            // V102: held payslip rekhe release hole oi salary ar
            // kokhono pay kora jeto na. Age unhold korte hobe.
            if ($run->payslips()->where('status', 'held')->exists()) {
                throw new \DomainException('Unhold held payslip first, then release.');
            }
            // V101: generate er pore advance cancel/adjust hole
            // payslip net kom thakto, release e onno advance
            // kete jeto. Outstanding kom hole age regenerate.
            $monthEnd = Carbon::createFromFormat('Y-m', $run->month)
                ->endOfMonth()->endOfDay();
            foreach ($run->payslips()->where('status', '!=', 'held')->get() as $check) {
                $reserved = Money::minor($check->advance_adjusted);
                if ($reserved <= 0) continue;
                $outstanding = SalaryAdvance::where('user_id', $check->user_id)
                    ->whereIn('status', ['outstanding', 'partially'])
                    ->where('given_at', '<=', $monthEnd)
                    ->get()->sum(fn ($a) => Money::minor($a->outstanding()));
                if ($outstanding < $reserved) {
                    throw new \DomainException(
                        'Advance changed after generate. Regenerate payroll first.');
                }
            }
            foreach ($run->payslips()->where('status', '!=', 'held')->get() as $payslip) {
                $this->applyAdvance($payslip);
                $payslip->update(['status' => 'released']);
            }
            $run->update(['status' => 'released', 'released_by' => $actor->id, 'released_at' => now(),
                'total_net' => Money::str($run->payslips()->where('status', 'released')
                    ->get()->sum(fn ($p) => Money::minor($p->net)))]);

            return $run;
        });
        Audit::log('payroll.released', $released, $before, $released->fresh()->toArray(), null, $actor);
        return $released;
    }

    public function holdPayslip(User $actor, Payslip $payslip, bool $hold = true): Payslip
    {
        $this->guardManager($actor);
        // V97: released run er held payslip unhold hole approved
        // hoto kintu ar release hoto na — taka atke jeto. Unhold
        // draft run e draft ei thakbe, approved banabe na.
        if ($payslip->status === 'released' || $payslip->run?->status === 'released') {
            throw new \DomainException('Released payslip cannot be held.');
        }
        $before = $payslip->toArray();
        $payslip->update(['status' => $hold ? 'held'
            : ($payslip->run?->status === 'approved' ? 'approved' : 'draft')]);
        // V101: hold/unhold e run total bodlato na.
        if ($payslip->run) {
            $payslip->run->update(['total_net' => Money::str(
                $payslip->run->payslips()->where('status', '!=', 'held')
                    ->get()->sum(fn ($p) => Money::minor($p->net)))]);
        }
        Audit::log($hold ? 'payslip.held' : 'payslip.unheld', $payslip, $before, $payslip->toArray(), null, $actor);
        return $payslip;
    }

    private function applyAdvance(Payslip $payslip): void
    {
        $remaining = Money::minor($payslip->advance_adjusted);
        if ($remaining <= 0) return;
        $monthEnd = $payslip->run
            ? Carbon::createFromFormat('Y-m', $payslip->run->month)->endOfMonth()->endOfDay()
            : now();
        foreach (SalaryAdvance::where('user_id', $payslip->user_id)->whereIn('status', ['outstanding', 'partially'])
            ->where('given_at', '<=', $monthEnd)->orderBy('given_at')->get() as $advance) {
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
        $this->guardMoneyTarget($user);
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
        try { return PayrollRun::where('month', now('Asia/Dhaka')->format('Y-m'))->first(); }
        catch (\Throwable $e) { return null; }
    }
}
