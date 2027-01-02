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

    /** V140: legacy 'Held'/'Released' casing o ek-i status. */
    private function normStatus(mixed $status): string
    {
        return \App\Support\TextGuard::statusKey((string) $status);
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
        if (($user->staffRole() === null && ! $user->is_admin)
            || $user->is_active === false) {
            throw new \DomainException('Choose an active staff member for salary.');
        }
    }

    public function saveStructure(User $actor, User $user, array $data): SalaryStructure
    {
        $this->guardManager($actor);

        // V158: existing read + payload + cap check transaction
        // er baire chilo — ekshathe duita partial save e porer ta
        // ager save er field purono value diye overwrite korto
        // (lost update). User row lock er porei sob poro/banao,
        // jate second save first save er value-i dekhe.
        return DB::transaction(function () use ($actor, $user, $data) {
            User::whereKey($user->id)->lockForUpdate()->first();
            $existing = SalaryStructure::where('user_id', $user->id)->first();
            // V178: purono tab er form stamp niye ele ar majhe
            // structure bodle gele save badha — na hole purono
            // prefill onno tab er change chupchap muche dito.
            // Stamp na pathale ager motoi cholbe (purono form).
            if ($existing && \App\Support\StaleStamp::isStale(
                    isset($data['expected_updated_at'])
                        && is_string($data['expected_updated_at'])
                        ? $data['expected_updated_at'] : null,
                    $existing,
                    \App\Support\StaleStamp::SALARY_STRUCTURE)) {
                throw new \DomainException(
                    'Salary structure changed in another tab. Refresh the page, check the latest values, then save again.');
            }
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
            // V166: hubohu ek-i structure re-save (form
            // prefill) approved payroll demote kore dito,
            // false audit o porto. Payload existing er
            // hubohu ek hole no-op — kichui bodlabe na.
            if ($existing) {
                $canon = function ($v) use (&$canon) {
                    if (is_array($v)) {
                        ksort($v);

                        return array_map($canon, $v);
                    }

                    return is_numeric($v) ? (string) (float) $v : $v;
                };
                $same = Money::minor($payload['basic'])
                        === Money::minor($existing->basic ?? 0)
                    && Money::minor($payload['allowances_total'])
                        === Money::minor($existing->allowances_total ?? 0)
                    && Money::minor($payload['overtime_rate_per_hour'])
                        === Money::minor($existing->overtime_rate_per_hour ?? 0)
                    && Money::minor($payload['deductions_total'])
                        === Money::minor($existing->deductions_total ?? 0)
                    && $canon($payload['allowances'])
                        === $canon($existing->allowances)
                    && $canon($payload['bonus_rules'])
                        === $canon($existing->bonus_rules)
                    && $canon($payload['deductions'])
                        === $canon($existing->deductions)
                    && $payload['mode'] === $existing->mode
                    && ($payload['effective_from'] ?: null)
                        === $existing->effective_from?->toDateString()
                    && $payload['is_active']
                        === (bool) $existing->is_active;
                if ($same) {
                    return $existing;
                }
            }
            // Existing structure of a now-inactive person may still be
            // switched off; a new/active one may not be created.
            if (! $existing || ($data['is_active'] ?? true)) {
                $this->guardMoneyTarget($user);
            }
            $before = SalaryStructure::where('user_id', $user->id)
                ->first()?->toArray();
            $structure = SalaryStructure::updateOrCreate(
                ['user_id' => $user->id], $payload);
            Audit::log('salary_structure.saved', $structure, $before, $structure->toArray(), $data['reason'] ?? null, $actor);
            // V159: structure bodlale approved run purono
            // takay release hoto (payslip adjust/OT/leave/
            // correction sob demote kore, main input-i bad
            // chilo). User er payslip thaka approved run
            // draft — OM regenerate+approve korbe.
            // Released run e haat na (adjustment path ache).
            // V162: future-effective structure ager month er
            // approved run demote korto — oi month e notun
            // structure projojjo-i na. Sudhu effective month
            // theke porer run demote; effective na thakle sob.
            $effectiveMonth = $payload['effective_from']
                ? substr((string) $payload['effective_from'], 0, 7)
                : null;
            if ($effectiveMonth !== null
                && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $effectiveMonth)) {
                $effectiveMonth = null;
            }
            // V166: notun join kora worker er payslip
            // approved run e chilo na bole whereHas filter
            // e run demote hoto na — release e se salary
            // miss korto, month lock hoye jeto. Active
            // structure hole payslip thakuk ba na thakuk,
            // effective month theke approved run demote.
            $approvedRuns = PayrollRun::query()
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(fn ($r) => ($effectiveMonth === null
                    || ($this->canonicalMonthKey($r->month) !== null
                        && $this->canonicalMonthKey($r->month)
                            >= $effectiveMonth))
                    && ($payload['is_active']
                        || $r->payslips()
                            ->where('user_id', $user->id)->exists()));
            foreach ($approvedRuns as $approvedRun) {
                $approvedRun->payslips()
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                    ->update(['status' => 'draft']);
                $approvedRun->forceFill(['status' => 'draft',
                    'approved_by' => null,
                    'approved_at' => null])->save();
                Audit::log('payroll.demoted', $approvedRun,
                    before: ['status' => 'approved'],
                    after: ['status' => 'draft'],
                    reason: 'Salary structure changed after payroll approval; regenerate needed.',
                    actor: $actor);
            }

            return $structure;
        });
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
        // V153: legacy variant month ('2026/01') release e
        // '2026/01-01' parse kore 500 dito — canonical key
        // diyei parse, na mille DomainException (422).
        $key = $this->canonicalMonthKey($month);
        if ($key === null) {
            throw new \DomainException(
                'Payroll month is not valid. Ask OM to fix the month.');
        }

        return Carbon::createFromFormat('Y-m-d', $key.'-01', 'Asia/Dhaka')
            ->endOfMonth()->endOfDay()->utc();
    }

    /**
     * V148: advance eligibility month-end porjonto, kintu
     * future-dated advance (cholti month er pore date) agei
     * kata/settle hoto. Month-end ar ekhon — jeta age.
     */
    private function advanceEligibleUntilUtc(string $month): Carbon
    {
        return $this->advanceMonthEndUtc($month)->min(now()->utc());
    }

    public function structures(): Collection
    {
        if (! $this->available()) return collect();
        try { return SalaryStructure::with('user')->get(); } catch (\Throwable $e) { return collect(); }
    }

    /**
     * V152: legacy month format variant ('2026-1', '2026/01',
     * '01/2026', '2026.01') TRIM-equality te porto na —
     * released variant thakleo canonical run bane double
     * pay hoto. Sob month tulona canonical key diye.
     */
    private function canonicalMonthKey(?string $month): ?string
    {
        // V213: '2026-12;'/'2026 - 12'/NBSP variant ASCII
        // trim/regex e null hoye released run lock faki dito
        // (double pay) — monthKey fold age.
        $value = \App\Support\TextGuard::monthKey($month);
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})$/', $value, $m)
            && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return $m[1].'-'.str_pad($m[2], 2, '0', STR_PAD_LEFT);
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{4})$/', $value, $m)
            && (int) $m[1] >= 1 && (int) $m[1] <= 12) {
            return $m[2].'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
        }

        return null;
    }

    /** Canonical month er sob run (variant shoho). */
    private function monthRuns(string $month)
    {
        return PayrollRun::query()->get()->filter(
            fn ($r) => $this->canonicalMonthKey($r->month) === $month)
            ->values();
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
        // V148: legacy padded month (' 2026-12') exact match e
        // porto na — released run thakleo second draft run bane
        // double pay hoto. TRIM diye sob run dekho; released
        // thaklei bondho, padded draft canonical kore nao.
        // V152: format variant run o ek-i month.
        $monthRuns = $this->monthRuns($month);
        if ($monthRuns->contains(
            fn ($r) => $this->normStatus($r->status) === 'released')) {
            throw new \DomainException('Payroll already released for '.$month.'.');
        }
        $run = $monthRuns->firstWhere('month', $month) ?? $monthRuns->first();
        // V154: cancelled/unknown status run regenerate e
        // chupchap draft hoye fire asto. Sudhu draft/approved
        // regenerate hobe, baki clear error (rename er agei).
        if ($run && ! in_array($this->normStatus($run->status),
                ['draft', 'approved'], true)) {
            throw new \DomainException(
                'This payroll run is '.$this->normStatus($run->status)
                .'. It cannot be generated again. Ask OM to check the run status.');
        }
        if (! $run) {
            try {
                $run = PayrollRun::create(['month' => $month,
                    'status' => 'draft', 'generated_by' => $actor->id]);
            } catch (\Illuminate\Database\QueryException $e) {
                // Ekshathe duita generate: unique month atkale
                // onno tab er run tai nao (firstOrCreate er moto).
                $run = $this->monthRuns($month)->first();
                if (! $run) throw $e;
            }
        } elseif ($run->month !== $month
            && ! $monthRuns->contains(fn ($r) => $r->month === $month)) {
            $run->update(['month' => $month]);
        }
        if ($this->normStatus($run->status) === 'released') throw new \DomainException('Payroll already released for '.$month.'.');
        $workingDays = max(1, (int) config('dashboard.salary.working_days', 26));

        $generatedCount = 0;
        DB::transaction(function () use (&$run, &$generatedCount, $start, $end, $capEnd, $adjStart, $adjEnd, $workingDays, $actor) {
            // V110: generate cholakale onno tab e release hole
            // generate seshe released run abar draft hoye jeto,
            // advance duibar katto. Lock kore fresh check.
            $run = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($this->normStatus($run->status) === 'released') {
                throw new \DomainException('Payroll already released for '.$run->month.'.');
            }
            // V154: lock er age status bodle cancelled holeo
            // draft e fire asbe na.
            if (! in_array($this->normStatus($run->status),
                    ['draft', 'approved'], true)) {
                throw new \DomainException(
                    'This payroll run is '.$this->normStatus($run->status)
                    .'. It cannot be generated again. Ask OM to check the run status.');
            }
            $total = 0;
            $generatedUserIds = [];
            // V120: manual adjustment er payroll_month thakle
            // stale unlink er poreo oi month ei fire asbe.
            try {
                $hasPayrollMonth = Schema::hasColumn(
                    'salary_adjustments', 'payroll_month');
            } catch (\Throwable $e) { $hasPayrollMonth = false; }
            // V172: snapshot column migration er age generate
            // crash korbe na — column thaklei snapshot bosbe.
            try {
                $hasSnapshot = Schema::hasColumn(
                    'payslips', 'unpaid_leave_days');
            } catch (\Throwable $e) { $hasSnapshot = false; }
            foreach (SalaryStructure::with('user')->where('is_active', true)->get() as $s) {
                // V111: future effective structure (28 tarikh) 5
                // tarikh ei full month payslip peto. Aj porjonto
                // effective na hole ei generate e nai.
                // V112: date string diye tulona — effective_from
                // UTC midnight, capEnd Dhaka midnight, tai aj
                // effective holeo gt hoye payslip bad jeto.
                if ($s->effective_from
                    && $s->effective_from->toDateString() > $capEnd->toDateString()) {
                    // V162: future-effective structure er karone
                    // regenerate ager payslip stale-delete korto
                    // — oi month er payslip purono structure ei
                    // thik chilo. User ekhono eligible hole
                    // payslip rekhe dao, total eo dhoro.
                    if ($s->user && ! $s->user->deleted_at
                        && ! ($s->user->staffRole() === null
                            && ! $s->user->is_admin)
                        && $s->user->is_active !== false) {
                        $kept = Payslip::where('payroll_run_id', $run->id)
                            ->where('user_id', $s->user_id)->first();
                        if ($kept) {
                            // V164: payslip rekhe dileo advance
                            // reserve purono theke jeto — advance
                            // cancel/adjust hole net kom-i atke
                            // release "regenerate" bolto, kintu
                            // regenerate eo ek-i stale reserve
                            // (dead-end); notun advance hole
                            // reserve-i hoto na, full taka jeto.
                            // Basic/allowance purono structure
                            // er-i thakbe, sudhu advance reserve
                            // ar net notun kore hisab.
                            $netBeforeAdvance = Money::minor($kept->net)
                                + Money::minor($kept->advance_adjusted);
                            $reserve = min($netBeforeAdvance,
                                $this->advanceAvailableMinor(
                                    (int) $s->user_id, $run));
                            if ($reserve !== Money::minor(
                                    $kept->advance_adjusted)) {
                                $kept->forceFill([
                                    'advance_adjusted' => Money::str($reserve),
                                    'net' => Money::str(
                                        $netBeforeAdvance - $reserve),
                                    // Taka bodlale approved payslip
                                    // abar draft — OM re-approve
                                    // korbe. Held held-i thakbe.
                                    'status' => $this->normStatus(
                                            $kept->status) === 'approved'
                                        ? 'draft' : $kept->status,
                                ])->save();
                            }
                            // V167: dead (cancelled/unknown) kept
                            // payslip total eo dhukto, stale-delete
                            // thekeo banchto. Sudhu live
                            // draft/approved total e; held shoho
                            // live holei generated dhora hobe,
                            // dead hole stale loop delete korbe.
                            $keptStatus = $this->normStatus($kept->status);
                            if (in_array($keptStatus,
                                    ['draft', 'approved'], true)) {
                                $total += Money::minor($kept->net);
                            }
                            if (in_array($keptStatus,
                                    ['draft', 'approved', 'held'], true)) {
                                $generatedUserIds[] = $s->user_id;
                            }
                        }
                    }
                    continue;
                }
                // V100: deactivated / non-staff account gets no payslip.
                // V134: soft-deleted user relation e null — age
                // guard bypass kore deleted loker payslip banto.
                // V193: user() withTrashed (V182 display) —
                // deleted check explicit, na hole payslip banto.
                if (! $s->user || $s->user->deleted_at
                    || ($s->user->staffRole() === null && ! $s->user->is_admin)
                    || $s->user->is_active === false) continue;
                $uid = $s->user_id;
                $absent = $late = $otMinutes = 0;
                $absentDates = [];
                $lateDates = [];
                try {
                    // V102: absent date list rakha hoy, weekly-off ar
                    // approved unpaid-leave din pore baad jabe (double
                    // deduction na hoy).
                    $absentDates = AttendanceSession::where('user_id', $uid)->whereDate('work_date', '>=', $start->toDateString())->whereDate('work_date', '<=', $capEnd->toDateString())->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'absent'")
                        ->pluck('work_date')
                        ->map(fn ($d) => Carbon::parse($d)->toDateString())
                        ->all();
                    $absent = count($absentDates);
                    // V163: late date list o rakho — absent er
                    // moto weekly-off / approved-leave din pore
                    // baad jabe, na hole chhutir dineo late
                    // deduction katto.
                    $lateDates = AttendanceSession::where('user_id', $uid)->whereDate('work_date', '>=', $start->toDateString())->whereDate('work_date', '<=', $capEnd->toDateString())->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'late'")
                        ->pluck('work_date')
                        ->map(fn ($d) => Carbon::parse($d)->toDateString())
                        ->all();
                    // V158: absent/leave mark kora din er approved
                    // OT o pay hoto — kaj-i kore nai, tobuo taka.
                    // Oi date er OT baad (legacy casing shoho).
                    $otBlockedDates = AttendanceSession::where('user_id', $uid)
                        ->whereDate('work_date', '>=', $start->toDateString())
                        ->whereDate('work_date', '<=', $capEnd->toDateString())
                        ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('absent', 'leave')")
                        ->pluck('work_date')
                        ->map(fn ($d) => Carbon::parse($d)->toDateString())
                        ->flip();
                    // V148: ek-i din er duplicate approved OT row
                    // jog hoye double taka hoto. Proti din e
                    // sobcheye boro tai, din gula jog.
                    $otMinutes = (int) OvertimeRequest::where('user_id', $uid)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                        ->whereDate('work_date', '>=', $start->toDateString())->whereDate('work_date', '<=', $capEnd->toDateString())
                        ->get(['work_date', 'minutes'])
                        ->reject(fn ($o) => isset($otBlockedDates[
                            Carbon::parse($o->work_date)->toDateString()]))
                        ->groupBy(fn ($o) => Carbon::parse($o->work_date)->toDateString())
                        ->sum(fn ($day) => max(0, (int) $day->max('minutes'))); // V195 negative OT net komabe na
                } catch (\Throwable $e) { /* attendance tables pending */ }
                $unpaidLeaveDays = 0;
                $unpaidLeaveDates = [];
                // V158: paid leave din o absent row thakle absent
                // deduction hoto. Sob approved leave date absent
                // theke baad; unpaid subset-i sudhu unpaid kata.
                $approvedLeaveDates = [];
                // V144: overlapping approved unpaid leave e ek-i
                // din duibar kata hoto — counted date alada rakho.
                $countedLeaveDates = [];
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
                    foreach (LeaveRequest::where('user_id', $uid)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                        ->whereDate('from_date', '<=', $capDate)
                        ->whereDate('to_date', '>=', $start->toDateString())->get() as $leave) {
                        $fromDate = max($leave->from_date->toDateString(),
                            $start->toDateString());
                        $toDate = min($leave->to_date->toDateString(), $capDate);
                        for ($date = $fromDate; $date <= $toDate;
                            $date = Carbon::parse($date)->addDay()->toDateString()) {
                            $approvedLeaveDates[$date] = true;
                            // V158: paid leave sudhu absent theke
                            // baad, taka kata na. Unpaid-i kata,
                            // tao ekbar-i (countedLeaveDates).
                            if (\App\Support\TextGuard::statusKey((string) $leave->type) !== 'unpaid') continue;
                            $unpaidLeaveDates[$date] = true;
                            if (in_array(Carbon::parse($date)->format('l'), $weeklyOff, true)) continue;
                            if (isset($worked[$date])) continue;
                            if (isset($countedLeaveDates[$date])) continue;
                            $countedLeaveDates[$date] = true;
                            $unpaidLeaveDays++;
                        }
                    }
                } catch (\Throwable $e) { }
                // V102: weekly-off (Friday) / unpaid-leave dine absent
                // row thakleo absent deduction hobe na.
                // V158: paid leave din eo na (approvedLeaveDates).
                $weeklyOffDays = (array) config('dashboard.attendance.weekly_off', ['Friday']);
                $absent = count(array_filter($absentDates, fn ($d) =>
                    ! in_array(Carbon::parse($d)->format('l'), $weeklyOffDays, true)
                    && ! isset($approvedLeaveDates[$d])));
                // V163: late eo ek-i filter (weekly-off /
                // approved leave din e late deduction na).
                $late = count(array_filter($lateDates, fn ($d) =>
                    ! in_array(Carbon::parse($d)->format('l'), $weeklyOffDays, true)
                    && ! isset($approvedLeaveDates[$d])));
                // V195: legacy negative structure field net
                // gross er upore / gross komiye dito — clamp.
                $basic = Money::maxZero($s->basic);
                $allowances = Money::maxZero($s->allowances_total);
                $otRate = Money::maxZero($s->overtime_rate_per_hour ?? 0);
                $gross = Money::add($basic, $allowances);
                $otAmount = Money::mul($otRate, $otMinutes / 60);
                // V145: legacy ' Attendance ' mode exact match e
                // absent/late deduction chupchap bondho thakto.
                $mode = \App\Support\TextGuard::statusKey((string)
                    ($s->mode ?: config('dashboard.salary.mode', 'fixed')));
                $deductions = max(0, Money::minor($s->deductions_total));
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
                    // V155: variant payroll_month ('2026/11')
                    // TRIM exact match e porto na — canonical
                    // key diye PHP te milao. Month null legacy
                    // row created_at window diyei asbe.
                    $runMonthKey = $this->canonicalMonthKey($run->month);
                    $orphans = SalaryAdjustment::where('user_id', $uid)
                        ->whereNull('payslip_id')
                        ->when($hasPayrollMonth,
                            fn ($q) => $q->where(fn ($inner) => $inner
                                ->whereNotNull('payroll_month')
                                ->orWhere(fn ($legacy) => $legacy
                                    ->whereNull('payroll_month')
                                    ->whereBetween('created_at', [$adjStart, $adjEnd]))),
                            fn ($q) => $q->whereBetween('created_at', [$adjStart, $adjEnd]))
                        ->get()
                        ->filter(function ($a) use ($hasPayrollMonth, $run, $runMonthKey) {
                            if (! $hasPayrollMonth
                                || ($a->payroll_month ?? null) === null) {
                                return true;
                            }

                            return ($runMonthKey !== null
                                    && $this->canonicalMonthKey($a->payroll_month) === $runMonthKey)
                                || trim((string) $a->payroll_month)
                                    === trim((string) $run->month);
                        })
                        ->values();
                    $orphanAdjustmentIds = $orphans->pluck('id')->all();
                    // V145: legacy ' Bonus '/' Deduction ' type
                    // regenerate e hariye net bodle jeto.
                    $adjType = fn ($a) => \App\Support\TextGuard::statusKey((string) $a->type);
                    // V194: legacy negative adjustment net
                    // gross er upore tulte parto — protita
                    // row 0 te clamp.
                    $adjMinor = fn ($a) => max(0, Money::minor($a->amount));
                    $bonus = $orphans->filter(fn ($a) => in_array(
                        $adjType($a), ['bonus', 'commission'], true))
                        ->sum($adjMinor);
                    $deductions += $orphans->filter(
                        fn ($a) => $adjType($a) === 'deduction')
                        ->sum($adjMinor);
                    // V99: Adjust diye deya bonus/deduction payslip
                    // er sathe linked thake. Regenerate e sudhu
                    // unlinked dhora hoto, tai manual adjustment
                    // chupchap hariye jeto. Linked gulao abar jog.
                    $existingPayslipId = Payslip::where('payroll_run_id', $run->id)
                        ->where('user_id', $uid)->value('id');
                    if ($existingPayslipId) {
                        $linked = SalaryAdjustment::where(
                            'payslip_id', $existingPayslipId)->get();
                        $bonus += $linked->filter(fn ($a) => in_array(
                            $adjType($a), ['bonus', 'commission'], true))
                            ->sum($adjMinor);
                        $deductions += $linked->filter(
                            fn ($a) => $adjType($a) === 'deduction')
                            ->sum($adjMinor);
                    }
                } catch (\Throwable $e) { }
                $netBeforeAdvance = max(0, Money::minor($gross) + Money::minor($otAmount) + $bonus - $deductions);
                $advanceAdjusted = min($netBeforeAdvance,
                    $this->advanceAvailableMinor((int) $uid, $run));
                $net = $netBeforeAdvance - $advanceAdjusted;
                $heldBefore = $this->normStatus(Payslip::where('payroll_run_id', $run->id)
                    ->where('user_id', $uid)->value('status')) === 'held';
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
                $payslip = Payslip::updateOrCreate(['payroll_run_id' => $run->id, 'user_id' => $uid], array_merge([
                    'basic' => $basic, 'allowances' => $allowances,
                    'overtime_minutes' => $otMinutes, 'overtime_amount' => $otAmount,
                    'bonus' => Money::str($bonus), 'deductions' => Money::str($deductions),
                    'advance_adjusted' => Money::str($advanceAdjusted),
                    'absent_days' => $absent, 'late_days' => $late,
                    'net' => Money::str($net),
                    'status' => $heldBefore ? 'held' : 'draft',
                ], $hasSnapshot ? [
                    // V172: approve er age stale check er jonno
                    // generate-time input snapshot. Mode effective
                    // tai (structure null hole config default).
                    'unpaid_leave_days' => $unpaidLeaveDays,
                    'overtime_rate_per_hour' => $otRate,
                    'structure_deductions' => Money::maxZero($s->deductions_total ?? 0),
                    'salary_mode' => $mode,
                ] : []));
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
            // V194: held payslip stale hole chupchap muche
            // salary chirodin atke jeto — age OM ke janiye
            // regenerate atkabe, held row thakbe.
            foreach ($stale as $stalePayslip) {
                if ($this->normStatus($stalePayslip->status) === 'held') {
                    throw new \DomainException(
                        'A held payslip is in this run. Release the hold or restore the salary structure first, then generate again.');
                }
            }
            foreach ($stale as $stalePayslip) {
                // V120: unlink er age month stamp (purono row).
                // V155: canonical month stamp, variant na.
                if ($hasPayrollMonth) {
                    SalaryAdjustment::where('payslip_id', $stalePayslip->id)
                        ->whereNull('payroll_month')
                        ->update(['payroll_month' => $this->canonicalMonthKey($run->month)
                            ?? trim((string) $run->month)]);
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

    /**
     * V164: ei run er jonno kata jabe emon advance (minor).
     * V100: advance given after this month must not cut this
     * month, and the same advance reserved in another
     * unreleased run must not cut twice. V144: given_at null
     * legacy advance kokhono katto na — created_at diyei
     * month check.
     */
    private function advanceAvailableMinor(int $userId, PayrollRun $run): int
    {
        $outstanding = SalaryAdvance::where('user_id', $userId)
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('outstanding','partially','')")
            ->whereRaw('COALESCE(given_at, created_at) <= ?',
                [$this->advanceEligibleUntilUtc($run->month)
                    ->toDateTimeString()])
            // V165: over-adjusted legacy advance er negative
            // outstanding onno advance er reserve kheye dito.
            ->get()->sum(fn ($a) => max(0, Money::minor($a->outstanding())));

        return max(0, $outstanding
            - $this->advanceReservedElsewhereMinor($userId, $run));
    }

    /**
     * V153: same-month twin draft er reservation canonical
     * payslip er advance kheye dito, ar canonical release er
     * poreo mrito twin porer month e reservation dhore rekhe
     * advance kokhono katte dito na. Twin / released-sibling
     * month er reservation bad.
     */
    private function advanceReservedElsewhereMinor(
        int $userId, PayrollRun $run): int
    {
        $releasedMonths = PayrollRun::query()->get()
            ->filter(fn ($r) => $this->normStatus($r->status)
                === 'released')
            ->map(fn ($r) => $this->canonicalMonthKey($r->month))
            ->filter()->all();

        return Payslip::where('user_id', $userId)
            ->where('payroll_run_id', '!=', $run->id)
            ->whereHas('run', fn ($q) => $q->whereRaw(
                \App\Support\TextGuard::sqlStatusKey('status')." IN ('draft','approved')"))
            ->with('run:id,month')
            ->get()
            ->filter(function ($p) use ($run, $releasedMonths) {
                $key = $this->canonicalMonthKey($p->run?->month);

                // V165: cancelled/unknown legacy payslip er
                // reserve chirodin advance atke rakhto —
                // sudhu live payslip (draft/approved/held)
                // reservation gonbe.
                return $key !== $this->canonicalMonthKey($run->month)
                    && ! in_array($key, $releasedMonths, true)
                    && in_array($this->normStatus($p->status),
                        ['draft', 'approved', 'held'], true);
            })
            ->sum(fn ($p) => max(0, Money::minor($p->advance_adjusted)));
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
                        // V150: legacy ' Bonus ' type hubohu
                        // replay keo different bolto.
                        || \App\Support\TextGuard::statusKey((string) $existing->type)
                            !== \App\Support\TextGuard::statusKey($type)
                        || Money::minor($existing->amount) !== Money::minor($amount)) {
                        throw new \DomainException(
                            'This form token was already used for a different adjustment. Refresh and try again.');
                    }

                    return $payslip;
                }
            }
            // V92: held payslip run release er poreo adjust kora jeto —
            // released month er total pore bodle jeto. Run released hole bondho.
            if ($this->normStatus($payslip->status) === 'released' || $this->normStatus($lockedRun?->status) === 'released') {
                throw new \DomainException('Released payslip cannot change.');
            }
            // V148: unknown/cancelled legacy status er payslip
            // adjust hoye taka bodle jeto. Sudhu draft/
            // approved/held adjust hobe.
            if (! in_array($this->normStatus($payslip->status),
                ['draft', 'approved', 'held'], true)) {
                throw new \DomainException(
                    'This payslip status cannot be adjusted. Regenerate payroll first.');
            }
            // V160: cancelled/dead ba twin-released month er
            // draft run e adjust success bolto, kintu taka
            // kokhono asto na. Live run ei adjust hobe.
            if ($lockedRun && ! in_array($this->normStatus($lockedRun->status),
                ['draft', 'approved'], true)) {
                throw new \DomainException(
                    'This payroll run is not live. Adjust the current run instead.');
            }
            if ($lockedRun) {
                $this->assertNoSiblingRun($lockedRun, ['approved', 'released']);
            }
            if (! in_array($type, ['bonus', 'deduction', 'commission'], true)) throw new \DomainException('Unknown adjustment type.');
            // V165: negative deduction net bariye dito (audit
            // row 0.00), zero adjust approved run demote korto.
            if (Money::minor($amount) <= 0) {
                throw new \DomainException('Adjustment amount must be more than zero.');
            }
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
            // V155: canonical month stamp, variant na.
            try {
                if ($lockedRun && Schema::hasColumn('salary_adjustments', 'payroll_month')) {
                    $extra['payroll_month'] = $this->canonicalMonthKey($lockedRun->month)
                        ?? trim((string) $lockedRun->month);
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
            if ($this->normStatus($payslip->status) === 'approved') $payslip->status = 'draft';
            $payslip->save();
            $run = $lockedRun;
            if ($run) {
                // V177: approved run e ekta adjust hole sudhu
                // oi payslip draft hoto, sibling approved-i
                // theke jeto + approved_by/at o — pore abar
                // approve charai purono approval dekhaito.
                // Approved run demote mane sob approved
                // payslip draft (held held-i), stamp faka.
                $wasApproved = $this->normStatus($run->status) === 'approved';
                if ($wasApproved) {
                    $run->payslips()
                        ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                        ->update(['status' => 'draft']);
                }
                // V167: dead (cancelled/unknown) payslip o total
                // e dhukto — sudhu live draft/approved.
                $run->update([
                    'total_net' => Money::str($run->payslips()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('draft', 'approved')")->get()->sum(fn ($p) => Money::minor($p->net))),
                    'status' => $wasApproved ? 'draft' : $run->status,
                ] + ($wasApproved
                    ? ['approved_by' => null, 'approved_at' => null]
                    : []));
            }
            Audit::log('payslip.adjusted', $payslip, $before, $payslip->toArray(), $reason, $actor);

            return $payslip;
        });
    }

    /** V149: padded + canonical twin run duitai approve/release hole double salary. */
    private function assertNoSiblingRun(PayrollRun $run, array $statuses, ?Collection $locked = null): void
    {
        // V152: variant month twin o sibling.
        // V159: locked set thekei check — plain select
        // purono snapshot e concurrent twin approve
        // dekhte peto na, duitai pass korto.
        $key = $this->canonicalMonthKey($run->month);
        $sibling = $key !== null && ($locked ?? PayrollRun::query()->get())
            ->reject(fn ($r) => (int) $r->id === (int) $run->id)
            ->contains(fn ($r) => $this->canonicalMonthKey($r->month) === $key
                && in_array($this->normStatus($r->status),
                    $statuses, true));
        if ($sibling) {
            throw new \DomainException(
                'Another payroll run for '.trim((string) $run->month)
                .' is already approved or released. Check the twin run first.');
        }
    }

    /**
     * V167: approve er age structure fresh kina — generateRun
     * er eligibility mirror. Eligible (active structure,
     * active staff, effective capDate er moddhe) hole live
     * payslip thakte hobe + basic/allowances milte hobe;
     * inactive structure / ineligible user er live payslip
     * thakleo stale (generate e payslip banto na, stale
     * delete hoto). Future-effective kept payslip (V162/
     * V164) exempt — oi month e notun structure projojjo
     * na, purono basic-i thik, payslip na thakleo thik.
     * Structure row-i nai emon payslip check hoy na (legacy
     * manual payslip approve atke jeto).
     */
    private function assertStructuresFresh(PayrollRun $run): void
    {
        // Generate er capEnd: month-end ar aj (Dhaka) er age ta.
        $capDate = now('Asia/Dhaka')->toDateString();
        $monthKey = $this->canonicalMonthKey($run->month);
        if ($monthKey !== null) {
            $capDate = min($capDate, Carbon::createFromFormat(
                'Y-m-d', $monthKey.'-01')->endOfMonth()->toDateString());
        }
        $liveByUser = [];
        foreach ($run->payslips()->get() as $payslip) {
            if (in_array($this->normStatus($payslip->status),
                    ['draft', 'approved', 'held'], true)) {
                $liveByUser[(int) $payslip->user_id][] = $payslip;
            }
        }
        $stale = function (): void {
            throw new \DomainException(
                'Salary structure changed after generate. Regenerate payroll first.');
        };
        foreach (SalaryStructure::with('user')->get() as $s) {
            $live = $liveByUser[(int) $s->user_id] ?? [];
            $userEligible = $s->user && ! $s->user->deleted_at
                && ! ($s->user->staffRole() === null && ! $s->user->is_admin)
                && $s->user->is_active !== false;
            if (! $s->is_active || ! $userEligible) {
                if ($live !== []) $stale();
                continue;
            }
            if ($s->effective_from
                && $s->effective_from->toDateString() > $capDate) {
                continue;
            }
            if ($live === []) $stale();
            // V172: generate er pore OT rate / structure
            // deduction / mode bodlaleo purono payslip
            // approve hoto — snapshot er sathe milao.
            // Snapshot null (purono payslip) hole skip,
            // false-block na. Mode effective tai tulona.
            $mode = \App\Support\TextGuard::statusKey((string)
                ($s->mode ?: config('dashboard.salary.mode', 'fixed')));
            foreach ($live as $payslip) {
                if (Money::minor($payslip->basic)
                        !== max(0, Money::minor($s->basic))
                    || Money::minor($payslip->allowances)
                        !== max(0, Money::minor($s->allowances_total))
                    || ($payslip->overtime_rate_per_hour !== null
                        && Money::minor($payslip->overtime_rate_per_hour)
                            !== max(0, Money::minor(
                                $s->overtime_rate_per_hour ?? 0)))
                    || ($payslip->structure_deductions !== null
                        && Money::minor($payslip->structure_deductions)
                            !== max(0, Money::minor($s->deductions_total ?? 0)))
                    || ($payslip->salary_mode !== null
                        && \App\Support\TextGuard::statusKey((string) $payslip->salary_mode)
                            !== $mode)) {
                    $stale();
                }
            }
        }
    }

    /**
     * V170: draft generate er pore OT approve / absent-late
     * correction hole approve purono payslip ei hoto — V167
     * structure check chilo, input check chilo na. Generate
     * er ek-i niyome OT minute + absent/late din abar hisab
     * kore payslip er sathe milao; na mille regenerate.
     * Future-effective kept payslip (V162) ar structure-char
     * legacy payslip exempt, structure check er motoi.
     * V172: unpaid leave din o snapshot er sathe milao —
     * draft er pore unpaid leave approve hole deduction
     * charai approve hoto. Snapshot null hole skip.
     */
    private function assertInputsFresh(PayrollRun $run): void
    {
        $monthKey = $this->canonicalMonthKey($run->month);
        if ($monthKey === null) {
            return;
        }
        $start = $monthKey.'-01';
        $capDate = min(
            Carbon::createFromFormat('Y-m-d', $start)
                ->endOfMonth()->toDateString(),
            now('Asia/Dhaka')->toDateString());
        $weeklyOff = (array) config(
            'dashboard.attendance.weekly_off', ['Friday']);
        $liveByUser = [];
        foreach ($run->payslips()->get() as $payslip) {
            if (in_array($this->normStatus($payslip->status),
                    ['draft', 'approved', 'held'], true)) {
                $liveByUser[(int) $payslip->user_id][] = $payslip;
            }
        }
        foreach (SalaryStructure::with('user')->get() as $s) {
            $live = $liveByUser[(int) $s->user_id] ?? [];
            $userEligible = $s->user && ! $s->user->deleted_at
                && ! ($s->user->staffRole() === null && ! $s->user->is_admin)
                && $s->user->is_active !== false;
            if ($live === [] || ! $s->is_active || ! $userEligible
                || ($s->effective_from
                    && $s->effective_from->toDateString() > $capDate)) {
                continue;
            }
            $uid = (int) $s->user_id;
            try {
                $dates = fn (string $status) => AttendanceSession::where('user_id', $uid)
                    ->whereDate('work_date', '>=', $start)
                    ->whereDate('work_date', '<=', $capDate)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status').' = ?', [$status])
                    ->pluck('work_date')
                    ->map(fn ($d) => Carbon::parse($d)->toDateString())
                    ->all();
                $approvedLeaveDates = [];
                // V172: generate er ek-i niyome unpaid din —
                // weekly-off / kaj kora din baad, overlapping
                // leave e ek din ekbar-i.
                $worked = AttendanceSession::where('user_id', $uid)
                    ->whereDate('work_date', '>=', $start)
                    ->whereDate('work_date', '<=', $capDate)
                    ->whereNotNull('check_in_at')
                    ->pluck('work_date')
                    ->map(fn ($d) => Carbon::parse($d)->toDateString())
                    ->flip();
                $countedLeaveDates = [];
                $expectedUnpaid = 0;
                foreach (LeaveRequest::where('user_id', $uid)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                    ->whereDate('from_date', '<=', $capDate)
                    ->whereDate('to_date', '>=', $start)->get() as $leave) {
                    $from = max($leave->from_date->toDateString(), $start);
                    $to = min($leave->to_date->toDateString(), $capDate);
                    for ($date = $from; $date <= $to;
                        $date = Carbon::parse($date)->addDay()->toDateString()) {
                        $approvedLeaveDates[$date] = true;
                        if (\App\Support\TextGuard::statusKey((string) $leave->type)
                                !== 'unpaid') continue;
                        if (in_array(Carbon::parse($date)->format('l'),
                                $weeklyOff, true)) continue;
                        if (isset($worked[$date])) continue;
                        if (isset($countedLeaveDates[$date])) continue;
                        $countedLeaveDates[$date] = true;
                        $expectedUnpaid++;
                    }
                }
                $countDays = fn (array $list) => count(array_filter($list,
                    fn ($d) => ! in_array(
                        Carbon::parse($d)->format('l'), $weeklyOff, true)
                        && ! isset($approvedLeaveDates[$d])));
                $expectedAbsent = $countDays($dates('absent'));
                $expectedLate = $countDays($dates('late'));
                $blocked = AttendanceSession::where('user_id', $uid)
                    ->whereDate('work_date', '>=', $start)
                    ->whereDate('work_date', '<=', $capDate)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('absent', 'leave')")
                    ->pluck('work_date')
                    ->map(fn ($d) => Carbon::parse($d)->toDateString())
                    ->flip();
                $expectedOt = (int) OvertimeRequest::where('user_id', $uid)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                    ->whereDate('work_date', '>=', $start)
                    ->whereDate('work_date', '<=', $capDate)
                    ->get(['work_date', 'minutes'])
                    ->reject(fn ($o) => isset($blocked[
                        Carbon::parse($o->work_date)->toDateString()]))
                    ->groupBy(fn ($o) => Carbon::parse($o->work_date)
                        ->toDateString())
                    ->sum(fn ($day) => max(0, (int) $day->max('minutes')));
            } catch (\Throwable $e) {
                continue; // attendance table pending — generate er motoi skip
            }
            foreach ($live as $payslip) {
                if ((int) $payslip->overtime_minutes !== $expectedOt
                    || (int) $payslip->absent_days !== $expectedAbsent
                    || (int) $payslip->late_days !== $expectedLate
                    || ($payslip->unpaid_leave_days !== null
                        && (int) $payslip->unpaid_leave_days
                            !== $expectedUnpaid)) {
                    throw new \DomainException(
                        'Overtime/attendance changed after generate. Regenerate payroll first.');
                }
            }
        }
    }

    /**
     * V177: advance reserve fresh kina — approve/release
     * duitar-i check. Candidate advance id order e lock
     * (caller run lock agei niyeche, cancel/adjust er order
     * o run -> advance, deadlock na). Locked set ferot —
     * release ek-i set diye apply kore. Expected reserve
     * generate er hisab ei: net cap shoho, onno run er
     * reservation bad diye; reserved 0 holeo check hobe
     * (V164: generate er pore deya advance).
     *
     * @return array<int, Collection> user_id => locked advances
     */
    private function assertAdvanceFresh(
        PayrollRun $run, Collection $payslips): array
    {
        $monthEnd = $this->advanceEligibleUntilUtc($run->month);
        $lockedAdvances = [];
        foreach ($payslips as $check) {
            $reserved = Money::minor($check->advance_adjusted);
            $advances = SalaryAdvance::where('user_id', $check->user_id)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('outstanding','partially','')")
                ->whereRaw('COALESCE(given_at, created_at) <= ?',
                    [$monthEnd->toDateTimeString()])
                ->orderBy('id')->lockForUpdate()->get();
            $lockedAdvances[$check->user_id] = $advances;
            $outstanding = $advances->sum(
                fn ($a) => max(0, Money::minor($a->outstanding())));
            $expected = min(
                Money::minor($check->net) + $reserved,
                max(0, $outstanding
                    - $this->advanceReservedElsewhereMinor(
                        (int) $check->user_id, $run)));
            if ($expected !== $reserved) {
                throw new \DomainException(
                    'Advance changed after generate. Regenerate payroll first.');
            }
        }

        return $lockedAdvances;
    }

    public function approveRun(User $actor, PayrollRun $run): PayrollRun
    {
        $this->guardManager($actor);

        return DB::transaction(function () use ($actor, $run) {
            // V159: sob run id order e lock age — twin
            // approve eksathe hole ekjon-i age jabe,
            // onnojon locked status dekhe atke jabe.
            $lockedRuns = PayrollRun::query()->orderBy('id')
                ->lockForUpdate()->get();
            // V102: stale model diye released run abar approve hoto.
            // Lock kore fresh status check korei approve.
            $fresh = $lockedRuns->firstWhere('id', $run->id)
                ?? PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            // V92: released run abar approve hole status approved e neme
            // jeto, tarpor abar release kore advance duibar kata jeto.
            if ($this->normStatus($fresh->status) === 'released') {
                throw new \DomainException('Payroll already released for '.$fresh->month.'.');
            }
            // V154: cancelled/unknown status run o approve
            // hoye jeto. Sudhu draft/approved approve hobe.
            if (! in_array($this->normStatus($fresh->status),
                    ['draft', 'approved'], true)) {
                throw new \DomainException(
                    'This payroll run is '.$this->normStatus($fresh->status)
                    .'. It cannot be approved. Ask OM to check the run status.');
            }
            // V116: payslip chara run approve/release hole month
            // lock hoye jeto, karo salary hoto na.
            if (! $fresh->payslips()->exists()) {
                throw new \DomainException(
                    'No payslips in this run. Generate payroll first, then approve.');
            }
            // V167: draft generate er pore structure add/
            // change hole approve purono payslip ei hoto.
            $this->assertStructuresFresh($fresh);
            // V170: OT/attendance input bodlaleo ek-i.
            $this->assertInputsFresh($fresh);
            // V177: advance reserve stale holeo approve hoto,
            // release ei dhora porto. Live payslip (draft/
            // approved/held) niye ekhanei check — run lock
            // agei newa ache.
            $this->assertAdvanceFresh($fresh, $fresh->payslips()
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('draft', 'approved', 'held')")
                ->orderBy('id')->get());
            // V115: already approved + draft payslip nai hole
            // false audit / approved_by overwrite na.
            if ($this->normStatus($fresh->status) === 'approved'
                && ! $fresh->payslips()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'draft'")->exists()) {
                return $fresh;
            }
            // V149: twin run approved/released thakle eta approve na.
            $this->assertNoSiblingRun($fresh, ['approved', 'released'], $lockedRuns);
            $before = $fresh->toArray();
            $fresh->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $fresh->payslips()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'draft'")->update(['status' => 'approved']);
            Audit::log('payroll.approved', $fresh, $before, $fresh->toArray(), null, $actor);

            return $fresh;
        });
    }

    public function releaseRun(User $actor, PayrollRun $run, ?string $password): PayrollRun
    {
        $this->guardManager($actor); $this->reauth($actor, $password);
        $before = $run->toArray();
        $released = DB::transaction(function () use ($run, $actor) {
            // V159: approve er motoi sob run id order e
            // lock age — twin release race bondho.
            $lockedRuns = PayrollRun::query()->orderBy('id')
                ->lockForUpdate()->get();
            // V102: stale model diye duibar release / draft release
            // hoto. Lock kore fresh status check korei release.
            $run = $lockedRuns->firstWhere('id', $run->id)
                ?? PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($this->normStatus($run->status) === 'released') throw new \DomainException('Already released.');
            // V97: draft run approve charai release hoto.
            if ($this->normStatus($run->status) !== 'approved') throw new \DomainException('Approve payroll first, then release.');
            // V149: twin run released thakle second release = double pay.
            $this->assertNoSiblingRun($run, ['released'], $lockedRuns);
            // V116: empty approved run (purono data) release eo atkai.
            if (! $run->payslips()->exists()) {
                throw new \DomainException(
                    'No payslips in this run. Generate payroll first, then release.');
            }
            // V102: held payslip rekhe release hole oi salary ar
            // kokhono pay kora jeto na. Age unhold korte hobe.
            if ($run->payslips()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'held'")->exists()) {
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
            // V177: check ta assertAdvanceFresh e — approve o
            // ek-i check kore.
            $payslips = $run->payslips()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." != 'held'")
                ->orderBy('id')->get();
            // V148: held bad diye baki sob pay hoto — unknown/
            // cancelled legacy status er payslip o release
            // hoye jeto. Sudhu approved payslip pay hobe;
            // kichu bodlanor agei bondho.
            foreach ($payslips as $checkStatus) {
                if ($this->normStatus($checkStatus->status) !== 'approved') {
                    throw new \DomainException(
                        'A payslip is not approved. Regenerate and approve payroll first, then release.');
                }
            }
            $lockedAdvances = $this->assertAdvanceFresh($run, $payslips);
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
                'total_net' => Money::str($run->payslips()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'released'")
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
            if ($this->normStatus($payslip->status) === 'released' || $this->normStatus($run?->status) === 'released') {
                throw new \DomainException('Released payslip cannot be held.');
            }
            // V160: dead/twin run e hold pointless-success dito.
            if ($run && ! in_array($this->normStatus($run->status),
                ['draft', 'approved'], true)) {
                throw new \DomainException(
                    'This payroll run is not live. Use the current run instead.');
            }
            if ($run) {
                $this->assertNoSiblingRun($run, ['approved', 'released']);
            }
            // V115: same state e hold/unhold false audit na.
            $target = $hold ? 'held'
                : ($this->normStatus($run?->status) === 'approved' ? 'approved' : 'draft');
            if ($payslip->status === $target) {
                return $payslip;
            }
            // V119: stale tab e unhold non-held payslip ke
            // draft/approved baniye dito (false audit shoho).
            // Hold sudhu draft/approved theke, unhold sudhu held.
            // V140: legacy 'Held' abar hold dile canonical
            // 'held' hobe + total notun kore hisab hobe.
            if ($hold && ! in_array($this->normStatus($payslip->status), ['draft', 'approved', 'held'], true)) {
                throw new \DomainException('Only a draft or approved payslip can be held.');
            }
            if (! $hold && $this->normStatus($payslip->status) !== 'held') {
                throw new \DomainException('This payslip is not held.');
            }
            $before = $payslip->toArray();
            $payslip->update(['status' => $hold ? 'held'
                : ($this->normStatus($run?->status) === 'approved' ? 'approved' : 'draft')]);
            // V101: hold/unhold e run total bodlato na.
            // V167: dead payslip total e na, live-i sudhu.
            if ($run) {
                $run->update(['total_net' => Money::str(
                    $run->payslips()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('draft', 'approved')")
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
                ? $this->advanceEligibleUntilUtc($payslip->run->month)
                : now();
            // V144: given_at null hole created_at (generate er motoi).
            $advances = SalaryAdvance::where('user_id', $payslip->user_id)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('outstanding','partially','')")
                ->whereRaw('COALESCE(given_at, created_at) <= ?',
                    [$monthEnd->toDateTimeString()])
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

    /**
     * V163: advance bodlale oi loker draft/approved run age
     * id order e lock (release er order: run age, advance
     * pore — deadlock na). Draft o lock, na hole ek-i somoy
     * approve hoye stale payslip approved hoye jeto.
     */
    private function lockRunsForAdvanceChange(int $userId): Collection
    {
        return PayrollRun::query()
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('draft','approved')")
            ->whereHas('payslips',
                fn ($q) => $q->where('user_id', $userId))
            ->orderBy('id')->lockForUpdate()->get();
    }

    /** V163: locked approved run gula draft e namiye dao. */
    private function demoteApprovedRuns(Collection $runs, User $actor, string $reason): void
    {
        foreach ($runs->filter(fn ($r) =>
                $this->normStatus($r->status) === 'approved') as $approvedRun) {
            $approvedRun->payslips()
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                ->update(['status' => 'draft']);
            $approvedRun->forceFill(['status' => 'draft',
                'approved_by' => null,
                'approved_at' => null])->save();
            Audit::log('payroll.demoted', $approvedRun,
                before: ['status' => 'approved'],
                after: ['status' => 'draft'],
                reason: $reason,
                actor: $actor);
        }
    }

    public function createAdvance(User $actor, User $user, mixed $amount, string $reason, ?string $idemKey = null): SalaryAdvance
    {
        $this->guardManager($actor);
        $this->guardMoneyTarget($user);
        // V165: zero/negative advance 0.00 outstanding row
        // baniye approved run emni demote korto.
        if (Money::minor($amount) <= 0) {
            throw new \DomainException('Advance amount must be more than zero.');
        }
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
            // V162: generate/approve er pore advance dile
            // approved payslip e reserve hoto na, release e
            // advance na ketei full taka jeto. Advance ekhon
            // deya, tai eligible month = cholti Dhaka month
            // theke porer (advanceEligibleUntilUtc: month-end
            // ar ekhon er age ta; ager month e ekhonkar
            // advance dhukbe na). Eligible draft/approved run
            // lock, approved demote — regenerate reserve korbe.
            DB::transaction(function () use ($advance, $user, $actor) {
                $currentMonth = now('Asia/Dhaka')->format('Y-m');
                $eligibleRuns = PayrollRun::query()
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('draft','approved')")
                    ->whereHas('payslips',
                        fn ($q) => $q->where('user_id', $user->id))
                    ->orderBy('id')->lockForUpdate()->get()
                    ->filter(fn ($r) =>
                        $this->canonicalMonthKey($r->month) !== null
                        && $this->canonicalMonthKey($r->month)
                            >= $currentMonth);
                $advance->save();
                $this->demoteApprovedRuns($eligibleRuns, $actor,
                    'Advance created after payroll approval; regenerate needed.');
            });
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
        // V149: cancelled/adjusted advance token replay e
        // "already saved" bolle OM mone kore taka queue te ache.
        if (in_array($this->normStatus($existing->status),
            ['cancelled', 'adjusted'], true)) {
            throw new \DomainException(
                'This form token was used for a cancelled or adjusted advance. Refresh and try again.');
        }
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
            // V163: run age lock, tarpor advance (release er
            // order). User id lock charai pora jay — bodlay na.
            $userId = SalaryAdvance::whereKey($advance->id)
                ->value('user_id');
            $runs = $userId !== null
                ? $this->lockRunsForAdvanceChange((int) $userId)
                : collect();
            $advance = SalaryAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            if (! in_array($this->normStatus($advance->status), ['outstanding', 'partially', ''], true)) { // V195 blank = outstanding
                throw new \DomainException('Only an outstanding advance can be cancelled.');
            }
            $before = $advance->only(['status', 'amount', 'adjusted_amount']);
            $advance->update(['status' => 'cancelled']);
            // V163: approved payslip e reserve kora advance
            // cancel hole net kom-i theke jeto. Approved run
            // demote — regenerate notun hisab bosabe.
            $this->demoteApprovedRuns($runs, $actor,
                'Advance cancelled after payroll approval; regenerate needed.');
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
            // V163: run age lock, tarpor advance (release er
            // order). User id lock charai pora jay — bodlay na.
            $userId = SalaryAdvance::whereKey($advance->id)
                ->value('user_id');
            $runs = $userId !== null
                ? $this->lockRunsForAdvanceChange((int) $userId)
                : collect();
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
            if (! in_array($this->normStatus($advance->status), ['outstanding', 'partially', ''], true)) { // V195 blank = outstanding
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
            // V163: cancel er motoi — approved run demote,
            // na hole reserve kora net kom-i release hoto.
            $this->demoteApprovedRuns($runs, $actor,
                'Advance adjusted after payroll approval; regenerate needed.');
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
        try {
            $slips = Payslip::with('run')->where('user_id', $user->id)
                ->latest()->get();
            // V155: twin run (canonical draft + variant
            // released) e ek-i month er payslip duibar asto.
            // Month proti ekta run-i: released > approved >
            // draft (ReportService::payroll er motoi).
            $rank = ['released' => 3, 'approved' => 2, 'draft' => 1];
            $chosen = [];
            foreach ($slips as $slip) {
                $month = $this->canonicalMonthKey($slip->run?->month);
                if ($month === null) continue;
                $score = $rank[$this->normStatus($slip->run?->status)] ?? 0;
                if (! isset($chosen[$month]) || $score > $chosen[$month][0]) {
                    $chosen[$month] = [$score, (int) $slip->payroll_run_id];
                }
            }

            return $slips->filter(function ($slip) use ($chosen) {
                $month = $this->canonicalMonthKey($slip->run?->month);

                return $month === null
                    || (int) $slip->payroll_run_id === $chosen[$month][1];
            })->values();
        } catch (\Throwable $e) { return collect(); }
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
            return Money::str(SalaryAdvance::whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('outstanding','partially','')")->get()
                ->sum(fn ($a) => max(0, Money::minor($a->outstanding()))));
        } catch (\Throwable $e) { return '0.00'; }
    }

    public function currentRun(): ?PayrollRun
    {
        if (! $this->available()) return null;
        // V148: padded legacy month current run hisebe asto na.
        // V152: variant month current run hisebeo asbe.
        try {
            // V154: twin thakle unordered first() draft ke
            // current dekhaito, released lukiye thakto.
            // Released > approved > draft, baki pore.
            $rank = ['released' => 3, 'approved' => 2, 'draft' => 1];

            return $this->monthRuns(now('Asia/Dhaka')->format('Y-m'))
                ->sortByDesc(fn ($r) => $rank[$this->normStatus($r->status)] ?? 0)
                ->first();
        }
        catch (\Throwable $e) { return null; }
    }
}
