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
        // V123: basic/allowances alada alada decimal(12,2) cap
        // e thakleo jogfol payslip net (decimal 12,2) charate
        // parto — generate e overflow crash. Deductions jog
        // hoy na (bad jay), kintu array theke ele nijer column
        // cap o charate pare, setao atkai.
        if (Money::minor($payload['basic']) + Money::minor($payload['allowances_total'])
            > 999999999999) {
            throw new \DomainException('Basic + allowances together cannot exceed 9999999999.99.');
        }
        if (Money::minor($payload['deductions_total']) > 999999999999) {
            throw new \DomainException('Deductions total cannot exceed 9999999999.99.');
        }
        $before = $existing?->toArray();
        $structure = SalaryStructure::updateOrCreate(['user_id' => $user->id], $payload);
        Audit::log('salary_structure.saved', $structure, $before, $structure->toArray(), $data['reason'] ?? null, $actor);
        return $structure;
    }

    /**
     * Advance month end in Dhaka time, converted to UTC for
     * given_at comparisons (stored UTC). Age UTC month end diye
     * porer month er 1 tarikh Dhaka sokale deya advance ager
     * month ei kete jeto, ar 1 tarikh er advance ager month e
     * dhuke jeto.
     */
    private function advanceMonthEndUtc(string $month): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $month.'-01', 'Asia/Dhaka')
            ->endOfMonth()->endOfDay()->utc();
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
        // V121: 0999-01 er moto purono month eo run banto.
        // 2020 er ager payroll ekhane hobe na.
        if ($month < '2020-01') throw new \DomainException('Payroll month cannot be before 2020-01.');
        // 'Y-m' alone fills day from today; on the 31st a short
        // month would overflow into the next month.
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();
        $end = $start->copy()->endOfMonth();
        // V101: cholti month er future din er approved overtime /
        // unpaid leave / absent agei pay/deduct hoto (5 tarikh e
        // generate korle 28 tarikh er OT o taka peto). Aj porjonto.
        $capEnd = $end->copy()->min(now('Asia/Dhaka')->startOfDay());
        // V111: unlinked bonus/deduction UTC month diye kata
        // hoto — Dhaka maser prothom 6 ghontar adjustment ager
        // mashe jeto. Dhaka month window UTC te nao.
        $adjStart = Carbon::createFromFormat('Y-m-d', $month.'-01', 'Asia/Dhaka')->startOfMonth()->utc();
        $adjEnd = Carbon::createFromFormat('Y-m-d', $month.'-01', 'Asia/Dhaka')->endOfMonth()->endOfDay()->utc();
        $run = PayrollRun::firstOrCreate(['month' => $month], ['status' => 'draft', 'generated_by' => $actor->id]);
        if ($run->status === 'released') throw new \DomainException('Payroll already released for '.$month.'.');
        $workingDays = max(1, (int) config('dashboard.salary.working_days', 26));

        $generatedCount = 0;
        DB::transaction(function () use (&$run, &$generatedCount, $start, $end, $capEnd, $adjStart, $adjEnd, $workingDays, $actor) {
            // V110: generate cholakale onno tab e release hole
            // generate seshe released run abar draft hoye jeto,
            // advance duibar katto. Lock kore fresh check.
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status === 'released') {
                throw new \DomainException('Payroll already released for '.$run->month.'.');
            }
            $total = 0;
            $generatedUserIds = [];
            // V120: manual adjustment er payroll_month thakle
            // stale unlink er poreo oi month ei fire asbe.
            try {
                $hasPayrollMonth = Schema::hasColumn(
                    'salary_adjustments', 'payroll_month');
            } catch (\Throwable $e) { $hasPayrollMonth = false; }
            foreach (SalaryStructure::with('user')->where('is_active', true)->get() as $s) {
                // V111: future effective structure (28 tarikh) 5
                // tarikh ei full month payslip peto. Aj porjonto
                // effective na hole ei generate e nai.
                // V112: date string diye tulona — effective_from
                // UTC midnight, capEnd Dhaka midnight, tai aj
                // effective holeo gt hoye payslip bad jeto.
                if ($s->effective_from
                    && $s->effective_from->toDateString() > $capEnd->toDateString()) continue;
                // V100: deactivated / non-staff account gets no payslip.
                // V134: soft-deleted user relation e null — age
                // guard bypass kore deleted loker payslip banto.
                if (! $s->user || ($s->user->role === null && ! $s->user->is_admin)
                    || $s->user->is_active === false) continue;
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
                    // V137: capEnd Dhaka midnight (UTC ager din
                    // 18:00) — ajker leave to_date (UTC midnight)
                    // min() e ajker din-i baad jeto, deduction
                    // hoto na. Date string diyei hisab.
                    $capDate = min($end->toDateString(),
                        now('Asia/Dhaka')->toDateString());
                    foreach (LeaveRequest::where('user_id', $uid)->where('status', 'approved')->where('type', 'unpaid')
                        ->whereDate('from_date', '<=', $capDate)
                        ->whereDate('to_date', '>=', $start->toDateString())->get() as $leave) {
                        $fromDate = max($leave->from_date->toDateString(),
                            $start->toDateString());
                        $toDate = min($leave->to_date->toDateString(), $capDate);
                        for ($date = $fromDate; $date <= $toDate;
                            $date = Carbon::parse($date)->addDay()->toDateString()) {
                            $unpaidLeaveDates[$date] = true;
                            if (in_array(Carbon::parse($date)->format('l'), $weeklyOff, true)) continue;
                            if (isset($worked[$date])) continue;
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
                $orphanAdjustmentIds = [];
                try {
                    // V120: unlinked adjustment sudhu created_at
                    // month diye dhora hoto — stale payslip unlink
                    // er pore onno month e regenerate hole manual
                    // bonus hariye jeto. payroll_month millei hobe;
                    // purono row (month null) created_at window.
                    $orphans = SalaryAdjustment::where('user_id', $uid)
                        ->whereNull('payslip_id')
                        ->when($hasPayrollMonth,
                            fn ($q) => $q->where(fn ($inner) => $inner
                                ->where('payroll_month', $run->month)
                                ->orWhere(fn ($legacy) => $legacy
                                    ->whereNull('payroll_month')
                                    ->whereBetween('created_at', [$adjStart, $adjEnd]))),
                            fn ($q) => $q->whereBetween('created_at', [$adjStart, $adjEnd]))
                        ->get();
                    $orphanAdjustmentIds = $orphans->pluck('id')->all();
                    $bonus = $orphans->whereIn('type', ['bonus', 'commission'])
                        ->sum(fn ($a) => Money::minor($a->amount));
                    $deductions += $orphans->where('type', 'deduction')
                        ->sum(fn ($a) => Money::minor($a->amount));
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
                    ->where('given_at', '<=', $this->advanceMonthEndUtc($run->month))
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
                // V126: OT rate typo / boro bonus e decimal(12,2)
                // overflow crash hoto. Column cap agei check.
                if (Money::minor($otAmount) > 999999999999
                    || $net > 999999999999 || $bonus > 999999999999) {
                    throw new \DomainException('Overtime/bonus total is too large. Check the overtime rate and bonus amounts.');
                }
                // Deductions column o decimal(12,2): absent +
                // orphan deduction jog hoye cap charale generate
                // overflow crash korto (net 0 holeo).
                if ($deductions > 999999999999) {
                    throw new \DomainException('Deductions total is too large. Check deduction amounts.');
                }
                $payslip = Payslip::updateOrCreate(['payroll_run_id' => $run->id, 'user_id' => $uid], [
                    'basic' => $s->basic, 'allowances' => $s->allowances_total,
                    'overtime_minutes' => $otMinutes, 'overtime_amount' => $otAmount,
                    'bonus' => Money::str($bonus), 'deductions' => Money::str($deductions),
                    'advance_adjusted' => Money::str($advanceAdjusted),
                    'absent_days' => $absent, 'late_days' => $late,
                    'net' => Money::str($net),
                    'status' => $heldBefore ? 'held' : 'draft',
                ]);
                // V120: orphan adjustment notun payslip e abar
                // link — pore stale unlink holeo month dhore thakbe.
                if ($orphanAdjustmentIds !== []) {
                    SalaryAdjustment::whereIn('id', $orphanAdjustmentIds)
                        ->update(['payslip_id' => $payslip->id]);
                }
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
                // V120: unlink er age month stamp (purono row).
                if ($hasPayrollMonth) {
                    SalaryAdjustment::where('payslip_id', $stalePayslip->id)
                        ->whereNull('payroll_month')
                        ->update(['payroll_month' => $run->month]);
                }
                SalaryAdjustment::where('payslip_id', $stalePayslip->id)
                    ->update(['payslip_id' => null]);
                $stalePayslip->delete();
            }
            // V97: approved run regenerate korle number bodle jeto
            // kintu status approved thakto — unapproved taka release
            // hoto. Regenerate mane abar draft, abar approve lagbe.
            $run->update(['total_net' => Money::str($total), 'generated_by' => $actor->id,
                'status' => 'draft']);
            $generatedCount = count($generatedUserIds);
        });
        // V118: inactive / future-effective structure skip hole
        // OM result message ei janbe, chupchap bad jabe na.
        $run->setAttribute('_skipped_structures',
            max(0, SalaryStructure::count() - $generatedCount));
        Audit::log('payroll.generated', $run, null, ['month' => $month, 'total_net' => $run->total_net], null, $actor);
        $fresh = $run->fresh('payslips.user');
        $fresh->setAttribute('_skipped_structures',
            $run->getAttribute('_skipped_structures'));

        return $fresh;
    }

    /** V109: token thakle ar column ready thakle-i idempotency on. */
    private function idemKey(string $table, mixed $token): ?string
    {
        $token = is_string($token) ? trim($token) : '';
        if ($token === '') return null;
        try {
            return Schema::hasColumn($table, 'idem_key')
                ? mb_substr($token, 0, 64) : null;
        } catch (\Throwable $e) { return null; }
    }

    public function adjustPayslip(User $actor, Payslip $payslip, string $type, mixed $amount, string $reason, ?string $idemKey = null): Payslip
    {
        $this->guardManager($actor);
        $idemKey = $this->idemKey('salary_adjustments', $idemKey);

        return DB::transaction(function () use ($actor, $payslip, $type, $amount, $reason, $idemKey) {
            // V111: lock order sob jaygay run age, payslip pore
            // (release er ulta order e deadlock + 500 hoto).
            $runId = Payslip::whereKey($payslip->id)->value('payroll_run_id');
            $lockedRun = $runId ? PayrollRun::whereKey($runId)->lockForUpdate()->first() : null;
            $payslip = Payslip::whereKey($payslip->id)->lockForUpdate()->firstOrFail();
            // V109: ek _idem token e adjust ekbar-i; double
            // submit e net duibar bodlabe na.
            // V118: token onno actor/payslip/type/amount e reuse
            // hole duplicate-OK na — clear error, kichu hobe na.
            if ($idemKey !== null) {
                $existing = SalaryAdjustment::where('idem_key', $idemKey)->first();
                if ($existing) {
                    if ((int) $existing->created_by !== $actor->id
                        || (int) $existing->payslip_id !== $payslip->id
                        || $existing->type !== $type
                        || Money::minor($existing->amount) !== Money::minor($amount)) {
                        throw new \DomainException(
                            'This form token was already used for a different adjustment. Refresh and try again.');
                    }

                    return $payslip;
                }
            }
            // V92: held payslip run release er poreo adjust kora jeto —
            // released month er total pore bodle jeto. Run released hole bondho.
            if ($payslip->status === 'released' || $lockedRun?->status === 'released') {
                throw new \DomainException('Released payslip cannot change.');
            }
            if (! in_array($type, ['bonus', 'deduction', 'commission'], true)) throw new \DomainException('Unknown adjustment type.');
            // V105: net er cheye boro deduction record hole net 0 te
            // atke jeto kintu full deduction theke jeto — regenerate
            // korle net bodle jeto. Agei atkai, clear error.
            // V126: bonus/commission jog kore net/bonus column
            // cap charale overflow crash hoto.
            if ($type !== 'deduction'
                && (Money::minor($payslip->bonus) + Money::minor($amount) > 999999999999
                    || Money::minor($payslip->net) + Money::minor($amount) > 999999999999)) {
                throw new \DomainException('Bonus total is too large for this payslip.');
            }
            if ($type === 'deduction' && Money::minor($amount) > Money::minor($payslip->net)) {
                throw new \DomainException('Deduction is more than the payslip net. Reduce it or regenerate first.');
            }
            // Ager deductions cap er kache thakle notun deduction
            // jog hoye column overflow crash korto.
            if ($type === 'deduction'
                && Money::minor($payslip->deductions) + Money::minor($amount) > 999999999999) {
                throw new \DomainException('Deductions total is too large for this payslip.');
            }
            $before = $payslip->toArray();
            $adjustment = new SalaryAdjustment(['payslip_id' => $payslip->id, 'user_id' => $payslip->user_id,
                'type' => $type, 'amount' => Money::maxZero($amount), 'reason' => $reason, 'created_by' => $actor->id]);
            $extra = [];
            if ($idemKey !== null) $extra['idem_key'] = $idemKey;
            // V120: kon month er adjustment, row tei thakbe.
            try {
                if ($lockedRun && Schema::hasColumn('salary_adjustments', 'payroll_month')) {
                    $extra['payroll_month'] = $lockedRun->month;
                }
            } catch (\Throwable $e) { /* column pending */ }
            if ($extra !== []) $adjustment->forceFill($extra);
            $adjustment->save();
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
            $run = $lockedRun;
            if ($run) $run->update([
                'total_net' => Money::str($run->payslips()->where('status', '!=', 'held')->get()->sum(fn ($p) => Money::minor($p->net))),
                'status' => $run->status === 'approved' ? 'draft' : $run->status,
            ]);
            Audit::log('payslip.adjusted', $payslip, $before, $payslip->toArray(), $reason, $actor);

            return $payslip;
        });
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
            // V116: payslip chara run approve/release hole month
            // lock hoye jeto, karo salary hoto na.
            if (! $fresh->payslips()->exists()) {
                throw new \DomainException(
                    'No payslips in this run. Generate payroll first, then approve.');
            }
            // V115: already approved + draft payslip nai hole
            // false audit / approved_by overwrite na.
            if ($fresh->status === 'approved'
                && ! $fresh->payslips()->where('status', 'draft')->exists()) {
                return $fresh;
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
            // V116: empty approved run (purono data) release eo atkai.
            if (! $run->payslips()->exists()) {
                throw new \DomainException(
                    'No payslips in this run. Generate payroll first, then release.');
            }
            // V102: held payslip rekhe release hole oi salary ar
            // kokhono pay kora jeto na. Age unhold korte hobe.
            if ($run->payslips()->where('status', 'held')->exists()) {
                throw new \DomainException('Unhold held payslip first, then release.');
            }
            // V101: generate er pore advance cancel/adjust hole
            // payslip net kom thakto, release e onno advance
            // kete jeto. Outstanding kom hole age regenerate.
            // V118: check ar apply er majhe cancel/adjust race
            // kore reserved taka hariye jeto (net kom, advance
            // kata holo na). Candidate advance id order e lock
            // kore ek-i locked set diye check + apply; cancel/
            // adjust o row lock ney, tai serialize hobe.
            $monthEnd = $this->advanceMonthEndUtc($run->month);
            $payslips = $run->payslips()->where('status', '!=', 'held')
                ->orderBy('id')->get();
            $lockedAdvances = [];
            foreach ($payslips as $check) {
                $reserved = Money::minor($check->advance_adjusted);
                if ($reserved <= 0) continue;
                $advances = SalaryAdvance::where('user_id', $check->user_id)
                    ->whereIn('status', ['outstanding', 'partially'])
                    ->where('given_at', '<=', $monthEnd)
                    ->orderBy('id')->lockForUpdate()->get();
                $lockedAdvances[$check->user_id] = $advances;
                $outstanding = $advances->sum(
                    fn ($a) => Money::minor($a->outstanding()));
                if ($outstanding < $reserved) {
                    throw new \DomainException(
                        'Advance changed after generate. Regenerate payroll first.');
                }
            }
            foreach ($payslips as $payslip) {
                $reserved = Money::minor($payslip->advance_adjusted);
                $applied = $this->applyAdvance($payslip,
                    $lockedAdvances[$payslip->user_id] ?? collect());
                // V118: reserved er soman kata na hole release
                // rollback — net kom rekhe taka hariye jabe na.
                if ($applied !== $reserved) {
                    throw new \DomainException(
                        'Advance changed after generate. Regenerate payroll first.');
                }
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

        // V110: lock chara hold release er sathe race kore
        // released payslip held kore dito. Lock + fresh check.
        return DB::transaction(function () use ($actor, $payslip, $hold) {
            // V111: run age lock (release er sathe deadlock na).
            $runId = Payslip::whereKey($payslip->id)->value('payroll_run_id');
            $run = $runId ? PayrollRun::whereKey($runId)->lockForUpdate()->first() : null;
            $payslip = Payslip::whereKey($payslip->id)->lockForUpdate()->firstOrFail();
            // V97: released run er held payslip unhold hole approved
            // hoto kintu ar release hoto na — taka atke jeto. Unhold
            // draft run e draft ei thakbe, approved banabe na.
            if ($payslip->status === 'released' || $run?->status === 'released') {
                throw new \DomainException('Released payslip cannot be held.');
            }
            // V115: same state e hold/unhold false audit na.
            $target = $hold ? 'held'
                : ($run?->status === 'approved' ? 'approved' : 'draft');
            if ($payslip->status === $target) {
                return $payslip;
            }
            // V119: stale tab e unhold non-held payslip ke
            // draft/approved baniye dito (false audit shoho).
            // Hold sudhu draft/approved theke, unhold sudhu held.
            if ($hold && ! in_array($payslip->status, ['draft', 'approved'], true)) {
                throw new \DomainException('Only a draft or approved payslip can be held.');
            }
            if (! $hold && $payslip->status !== 'held') {
                throw new \DomainException('This payslip is not held.');
            }
            $before = $payslip->toArray();
            $payslip->update(['status' => $hold ? 'held'
                : ($run?->status === 'approved' ? 'approved' : 'draft')]);
            // V101: hold/unhold e run total bodlato na.
            if ($run) {
                $run->update(['total_net' => Money::str(
                    $run->payslips()->where('status', '!=', 'held')
                        ->get()->sum(fn ($p) => Money::minor($p->net)))]);
            }
            Audit::log($hold ? 'payslip.held' : 'payslip.unheld', $payslip, $before, $payslip->toArray(), null, $actor);

            return $payslip;
        });
    }

    /**
     * V118: release er locked advance set diyei kata hoy;
     * kata total ferot dey, caller reserved er sathe milay.
     * Apply order ager motoi given_at (purono advance age).
     */
    private function applyAdvance(Payslip $payslip, ?Collection $advances = null): int
    {
        $remaining = Money::minor($payslip->advance_adjusted);
        if ($remaining <= 0) return 0;
        if ($advances === null) {
            $monthEnd = $payslip->run
                ? $this->advanceMonthEndUtc($payslip->run->month)
                : now();
            $advances = SalaryAdvance::where('user_id', $payslip->user_id)
                ->whereIn('status', ['outstanding', 'partially'])
                ->where('given_at', '<=', $monthEnd)
                ->orderBy('id')->lockForUpdate()->get();
        }
        $applied = 0;
        foreach ($advances->sortBy([['given_at', 'asc'], ['id', 'asc']]) as $advance) {
            if ($remaining <= 0) break;
            $take = min($remaining, Money::minor($advance->outstanding()));
            if ($take <= 0) continue;
            $adjusted = Money::minor($advance->adjusted_amount) + $take;
            $advance->update(['adjusted_amount' => Money::str($adjusted),
                'status' => $adjusted >= Money::minor($advance->amount) ? 'adjusted' : 'partially']);
            $remaining -= $take;
            $applied += $take;
        }

        return $applied;
    }

    public function createAdvance(User $actor, User $user, mixed $amount, string $reason, ?string $idemKey = null): SalaryAdvance
    {
        $this->guardManager($actor);
        $this->guardMoneyTarget($user);
        // V109: double click / retry te advance duibar record
        // hoto. Ek _idem token e ekbar-i; token na thakle ager moto.
        $idemKey = $this->idemKey('salary_advances', $idemKey);
        if ($idemKey !== null) {
            $existing = SalaryAdvance::where('idem_key', $idemKey)->first();
            // V118: token onno actor/person/amount e reuse hole
            // ager advance duplicate-OK hobe na.
            if ($existing) {
                $this->assertAdvanceIdemMatch($existing, $actor, $user, $amount);

                return $existing;
            }
        }
        $advance = new SalaryAdvance(['user_id' => $user->id, 'amount' => Money::maxZero($amount),
            'given_at' => now(), 'reason' => $reason, 'status' => 'outstanding', 'created_by' => $actor->id]);
        if ($idemKey !== null) $advance->forceFill(['idem_key' => $idemKey]);
        try {
            $advance->save();
        } catch (\Illuminate\Database\QueryException $e) {
            $existing = $idemKey !== null
                ? SalaryAdvance::where('idem_key', $idemKey)->first() : null;
            if (! $existing) throw $e;
            $this->assertAdvanceIdemMatch($existing, $actor, $user, $amount);

            return $existing;
        }
        Audit::log('salary_advance.created', $advance, null, $advance->toArray(), $reason, $actor);
        return $advance;
    }

    /** V118: _idem token sudhu ek-i actor/person/amount e dedupe. */
    private function assertAdvanceIdemMatch(SalaryAdvance $existing, User $actor, User $user, mixed $amount): void
    {
        if ((int) $existing->created_by !== $actor->id
            || (int) $existing->user_id !== $user->id
            || Money::minor($existing->amount) !== Money::minor($amount)) {
            throw new \DomainException(
                'This form token was already used for a different advance. Refresh and try again.');
        }
    }

    /** OM79: cancel remaining advance. Reason required, audit-logged. */
    public function cancelAdvance(User $actor, SalaryAdvance $advance, string $reason): SalaryAdvance
    {
        $this->guardManager($actor);
        if (trim($reason) === '') {
            throw new \DomainException('Cancel needs a reason.');
        }
        // V110: lock chara cancel release er sathe race kore
        // settled advance cancel kore dito.
        return DB::transaction(function () use ($actor, $advance, $reason) {
            $advance = SalaryAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            if (! in_array($advance->status, ['outstanding', 'partially'], true)) {
                throw new \DomainException('Only an outstanding advance can be cancelled.');
            }
            $before = $advance->only(['status', 'amount', 'adjusted_amount']);
            $advance->update(['status' => 'cancelled']);
            Audit::log('salary_advance.cancelled', $advance, $before,
                $advance->only(['status', 'amount', 'adjusted_amount']), $reason, $actor);

            return $advance;
        });
    }

    /** OM79: manual adjust (money returned / waived). Reason + audit. */
    public function adjustAdvance(User $actor, SalaryAdvance $advance, mixed $amount, string $reason, ?string $idemKey = null): SalaryAdvance
    {
        $this->guardManager($actor);
        if (trim($reason) === '') {
            throw new \DomainException('Adjust needs a reason.');
        }
        // V120: double submit e adjust duibar kata hoto (create
        // e _idem chilo, adjust e chilo na). Ek token e ekbar.
        $idemKey = $this->idemKey('salary_advance_adjustments', $idemKey);

        try {
            return $this->adjustAdvanceLocked($actor, $advance, $amount, $reason, $idemKey);
        } catch (\Illuminate\Database\QueryException $e) {
            // Onno advance e ek-i token ekshathe: unique atkale
            // prothom tai thakbe, mismatch hole clear error.
            $existing = $idemKey !== null
                ? DB::table('salary_advance_adjustments')
                    ->where('idem_key', $idemKey)->first() : null;
            if (! $existing) throw $e;
            $this->assertAdvanceAdjustIdemMatch($existing, $actor, $advance, $amount);
            $fresh = SalaryAdvance::whereKey($advance->id)->firstOrFail();
            $fresh->setAttribute('_duplicate_adjust', true);

            return $fresh;
        }
    }

    private function adjustAdvanceLocked(User $actor, SalaryAdvance $advance, mixed $amount, string $reason, ?string $idemKey): SalaryAdvance
    {
        return DB::transaction(function () use ($actor, $advance, $amount, $reason, $idemKey) {
            // Stale model / ekshathe duita adjust e outstanding
            // hisab hariye jeto. Lock kore fresh row thekei hisab.
            $advance = SalaryAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            // V120: token age use hole duplicate — status check
            // er age, na hole full adjust er retry error dito.
            if ($idemKey !== null) {
                $existing = DB::table('salary_advance_adjustments')
                    ->where('idem_key', $idemKey)->first();
                if ($existing) {
                    $this->assertAdvanceAdjustIdemMatch($existing, $actor, $advance, $amount);
                    $advance->setAttribute('_duplicate_adjust', true);

                    return $advance;
                }
            }
            if (! in_array($advance->status, ['outstanding', 'partially'], true)) {
                throw new \DomainException('Only an outstanding advance can be adjusted.');
            }
            // V119: outstanding er beshi adjust chupchap cap hoye
            // "done" bolto — OM mone korto puro takai kata hoise.
            if (Money::minor($amount) > Money::minor($advance->outstanding())) {
                throw new \DomainException(
                    'Adjust amount is more than outstanding '
                    .Money::format($advance->outstanding()).'.');
            }
            $take = Money::minor($amount);
            if ($take <= 0) {
                throw new \DomainException('Adjust amount must be more than 0.');
            }
            $before = $advance->only(['status', 'amount', 'adjusted_amount']);
            $adjusted = Money::minor($advance->adjusted_amount) + $take;
            $advance->update(['adjusted_amount' => Money::str($adjusted),
                'status' => $adjusted >= Money::minor($advance->amount) ? 'adjusted' : 'partially']);
            if ($idemKey !== null) {
                DB::table('salary_advance_adjustments')->insert([
                    'advance_id' => $advance->id,
                    'amount' => Money::str($take),
                    'reason' => $reason,
                    'created_by' => $actor->id,
                    'idem_key' => $idemKey,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            Audit::log('salary_advance.adjusted', $advance, $before,
                $advance->only(['status', 'amount', 'adjusted_amount']), $reason, $actor);

            return $advance;
        });
    }

    /** V120: adjust token sudhu ek-i actor/advance/amount e dedupe. */
    private function assertAdvanceAdjustIdemMatch(object $existing, User $actor, SalaryAdvance $advance, mixed $amount): void
    {
        if ((int) $existing->created_by !== $actor->id
            || (int) $existing->advance_id !== $advance->id
            || Money::minor($existing->amount) !== Money::minor($amount)) {
            throw new \DomainException(
                'This form token was already used for a different advance adjustment. Refresh and try again.');
        }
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
