<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\LeaveRequest;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\QaReview;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkIntakeItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Reports (Step 9): daily / monthly / yearly summaries and the person
 * scorecard. Every query is guarded so a missing table (pre-migration)
 * reports honest zeros instead of breaking the dashboard or public site.
 * Payroll totals are Operation Manager / admin only.
 */
class ReportService
{
    public const PERIODS = ['daily', 'monthly', 'yearly'];

    public function timezone(): string
    {
        return (string) config('dashboard.attendance.timezone', 'Asia/Dhaka');
    }

    /** @return array{0: Carbon, 1: Carbon, 2: string} [from, to, label] in Dhaka time. */
    public function periodRange(string $period, ?string $date = null): array
    {
        $tz = $this->timezone();
        $base = $date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            ? Carbon::parse($date, $tz)
            : Carbon::now($tz);

        return match ($period) {
            'yearly' => [$base->copy()->startOfYear(), $base->copy()->endOfYear(), $base->format('Y')],
            'monthly' => [$base->copy()->startOfMonth(), $base->copy()->endOfMonth(), $base->format('F Y')],
            default => [$base->copy()->startOfDay(), $base->copy()->endOfDay(), $base->format('d M Y')],
        };
    }

    public function isManager(User $user): bool
    {
        return $user->isOperationManager() || (bool) $user->is_admin;
    }

    /**
     * V167: cholti period er $to future (month/year end) —
     * future-dated row agei report e dhukto. Timestamp
     * section e now() porjonto cap, date section e
     * toDateString() ajker Dhaka date hobe bole ajker row
     * thakbe, future work_date bad. Past period bodlay na.
     * Payroll month-based — ekhane cap na.
     */
    protected function cappedTo(Carbon $to): Carbon
    {
        $now = Carbon::now($this->timezone());

        return $to->greaterThan($now) ? $now : $to;
    }

    /**
     * Period summary. Non-managers only ever see their own attendance,
     * tasks, quality and updates; money sections are manager/accounts
     * and payroll is manager-only.
     *
     * @return array<string, mixed>
     */
    public function summary(User $actor, string $period = 'monthly', ?string $date = null): array
    {
        [$from, $to, $label] = $this->periodRange($period, $date);
        $manager = $this->isManager($actor);
        $userId = $manager ? null : $actor->id;

        return [
            'period' => in_array($period, self::PERIODS, true) ? $period : 'daily',
            'label' => $label,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'is_manager' => $manager,
            'attendance' => $this->attendance($from, $to, $userId),
            'tasks' => $this->tasks($from, $to, $userId),
            'quality' => $this->quality($from, $to, $userId),
            'daily_updates' => $this->dailyUpdates($from, $to, $userId),
            'intake' => $manager ? $this->intake($from, $to) : null,
            'payments' => ($manager || $actor->staffRole() === StaffRole::Accounts)
                ? $this->payments($from, $to) : null,
            'payroll' => $manager ? $this->payroll($from, $to) : null,
            'scorecard' => $this->scorecard($actor, $from, $to),
            // V189: scorecard cap-100 chupchap chilo. Manager
            // exact total pabe; non-manager sudhu nijer row,
            // team size leak hobe na (total = 1).
            'scorecard_total' => $this->scorecardTotal($actor),
        ];
    }

    /** @return array<string, int> */
    public function attendance(Carbon $from, Carbon $to, ?int $userId = null): array
    {
        $to = $this->cappedTo($to);
        $empty = ['worked_minutes' => 0, 'overtime_minutes' => 0, 'break_minutes' => 0,
            'present_days' => 0, 'late_days' => 0, 'absent_days' => 0, 'leave_days' => 0];

        return $this->guard('attendance_sessions', $empty, function () use ($from, $to, $userId) {
            $q = AttendanceSession::query()
                ->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $to->toDateString());
            if ($userId) {
                $q->where('user_id', $userId);
            }

            // V166: report er absent/late payroll er hisab
            // er sathe milto na — weekly-off (Friday) ar
            // approved-leave din payroll V163 theke bad
            // dey, report e count hoto. Ek-i filter ekhane.
            $weeklyOff = (array) config(
                'dashboard.attendance.weekly_off', ['Friday']);
            $leaveDates = [];
            try {
                $leaveQuery = LeaveRequest::query()
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                    ->whereDate('from_date', '<=', $to->toDateString())
                    ->whereDate('to_date', '>=', $from->toDateString());
                if ($userId) {
                    $leaveQuery->where('user_id', $userId);
                }
                foreach ($leaveQuery->get(
                    ['user_id', 'from_date', 'to_date']) as $leave) {
                    $day = max($leave->from_date->toDateString(),
                        $from->toDateString());
                    $last = min($leave->to_date->toDateString(),
                        $to->toDateString());
                    for (; $day <= $last;
                        $day = Carbon::parse($day)->addDay()
                            ->toDateString()) {
                        $leaveDates[$leave->user_id][$day] = true;
                    }
                }
            } catch (\Throwable $e) { /* leave table pending */ }
            $countDays = function (string $status) use (
                $q, $weeklyOff, $leaveDates) {
                return (clone $q)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status').' = ?', [$status])
                    ->get(['user_id', 'work_date'])
                    ->filter(function ($row) use (
                        $weeklyOff, $leaveDates) {
                        $date = Carbon::parse($row->work_date)
                            ->toDateString();

                        return ! in_array(
                                Carbon::parse($date)->format('l'),
                                $weeklyOff, true)
                            && ! isset(
                                $leaveDates[$row->user_id][$date]);
                    })->count();
            };

            return [
                'worked_minutes' => (int) (clone $q)->sum('worked_minutes'),
                'overtime_minutes' => (int) (clone $q)->sum('overtime_minutes'),
                'break_minutes' => (int) (clone $q)->sum('break_minutes'),
                // V147: legacy casing/space status report e bad jeto.
                'present_days' => (int) (clone $q)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('present', 'late', 'half_day')")->count(),
                'late_days' => $countDays('late'),
                'absent_days' => $countDays('absent'),
                'leave_days' => (int) (clone $q)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'leave'")->count(),
            ];
        });
    }

    /** @return array<string, mixed> */
    public function tasks(Carbon $from, Carbon $to, ?int $userId = null): array
    {
        $to = $this->cappedTo($to);
        $empty = ['done' => 0, 'open' => 0, 'overdue' => 0, 'blocked' => 0,
            'on_time_percent' => null, 'created' => 0];

        return $this->guard('tasks', $empty, function () use ($from, $to, $userId) {
            $base = Task::query();
            if ($userId) {
                $base->where('assigned_to', $userId);
            }
            $done = (clone $base)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                ->whereBetween('completed_at', [$from->copy()->utc(), $to->copy()->utc()]);
            $doneCount = (int) (clone $done)->count();
            $withDue = (int) (clone $done)->whereNotNull('due_at')->count();
            $onTime = (int) (clone $done)->whereNotNull('due_at')
                ->whereColumn('completed_at', '<=', 'due_at')->count();

            // V154: future-created task open/overdue/blocked
            // count e dhukto, board e nai kintu report e ache.
            $notFuture = fn ($q) => $q->where(
                fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()));

            return [
                'done' => $doneCount,
                'open' => (int) $notFuture(clone $base)->whereRaw(
                    \App\Support\TextGuard::sqlStatusKey('status').' IN ('.implode(',', array_fill(0, count(Task::OPEN_STATUSES), '?')).')',
                    Task::OPEN_STATUSES)->count(),
                'overdue' => (int) $notFuture(clone $base)->whereRaw(
                    \App\Support\TextGuard::sqlStatusKey('status').' IN ('.implode(',', array_fill(0, count(Task::OPEN_STATUSES), '?')).')',
                    Task::OPEN_STATUSES)
                    ->whereNotNull('due_at')->where('due_at', '<', now())->count(),
                'blocked' => (int) $notFuture(clone $base)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'blocked'")->count(),
                'on_time_percent' => $withDue > 0 ? (int) round($onTime / $withDue * 100) : null,
                'created' => (int) (clone $base)
                    ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])->count(),
            ];
        });
    }

    /** First-time-right = first QA review per task approved. */
    public function quality(Carbon $from, Carbon $to, ?int $userId = null): array
    {
        $to = $this->cappedTo($to);
        $empty = ['reviews' => 0, 'approved' => 0, 'rework' => 0,
            'first_time_right_percent' => null, 'average_score' => null];

        return $this->guard('qa_reviews', $empty, function () use ($from, $to, $userId) {
            $q = QaReview::query()
                ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()]);
            if ($userId) {
                // V111: QA assignee snapshot (reassign pore credit
                // onno joner name e jeto); legacy null hole task.
                $hasSnapshot = \Illuminate\Support\Facades\Schema::hasColumn('qa_reviews', 'assignee_id');
                if ($hasSnapshot) {
                    $q->where(fn ($w) => $w->where('assignee_id', $userId)
                        ->orWhere(fn ($w2) => $w2->whereNull('assignee_id')
                            ->whereHas('task', fn ($t) => $t->where('assigned_to', $userId))));
                } else {
                    $q->whereHas('task', fn ($t) => $t->where('assigned_to', $userId));
                }
            }
            $reviews = (clone $q)->orderBy('id')->get(['id', 'task_id', 'decision', 'score']);
            // V111: FTR = task er sobsomoy er prothom review.
            // Ager mashe rework, ei mashe approve hole age
            // first-time-right dekhaito.
            // V137: legacy 'Approved'/'Rework' report e count
            // hoto na — norm decision diyei hisab.
            $normDecision = fn ($r) => \App\Support\TextGuard::statusKey((string) $r->decision);
            // V152: QualityService V149 er moto first KNOWN
            // decision — unknown first review thakle report
            // FTR denominator e task dhukto, numerator e na,
            // du page e FTR alada dekhato.
            $allFirst = QaReview::query()
                ->whereIn('task_id', $reviews->pluck('task_id')->unique())
                ->orderBy('id')
                ->get(['id', 'task_id', 'decision']);
            $firstByTask = $allFirst->groupBy('task_id')
                ->map(fn ($rows) => $rows->first(
                    fn ($r) => in_array($normDecision($r),
                        ['approved', 'rework'], true)))
                // Period er baire first-known hole ei period e
                // count hobe na (ager first-in-period rule).
                ->filter(fn ($r) => $r
                    && $reviews->contains('id', $r->id));
            $ftr = $firstByTask->filter(
                fn ($r) => $normDecision($r) === 'approved')->count();
            // V133: legacy 99/0 score report average noshto korto (QualityService V129 er moto).
            $scores = $reviews->pluck('score')
                ->filter(fn ($s) => $s !== null && $s >= 1 && $s <= 5);

            return [
                'reviews' => $reviews->count(),
                'approved' => $reviews->filter(fn ($r) => $normDecision($r) === 'approved')->count(),
                'rework' => $reviews->filter(fn ($r) => $normDecision($r) === 'rework')->count(),
                'first_time_right_percent' => $firstByTask->count() > 0
                    ? (int) round($ftr / $firstByTask->count() * 100) : null,
                'average_score' => $scores->count() > 0 ? round((float) $scores->avg(), 1) : null,
            ];
        });
    }

    /** @return array<string, int> */
    public function dailyUpdates(Carbon $from, Carbon $to, ?int $userId = null): array
    {
        $to = $this->cappedTo($to);
        $empty = ['submitted' => 0, 'approved' => 0, 'needs_correction' => 0];

        return $this->guard('daily_updates', $empty, function () use ($from, $to, $userId) {
            $q = DailyUpdate::query()
                ->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $to->toDateString());
            if ($userId) {
                $q->where('user_id', $userId);
            }

            return [
                'submitted' => (int) (clone $q)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted', 'approved', 'needs_correction')")->count(),
                'approved' => (int) (clone $q)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")->count(),
                'needs_correction' => (int) (clone $q)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'needs_correction'")->count(),
            ];
        });
    }

    /** @return array<string, int> */
    public function intake(Carbon $from, Carbon $to): array
    {
        $to = $this->cappedTo($to);
        $result = ['intake_new' => 0, 'intake_open' => 0, 'quotes' => 0, 'quotes_new' => 0];

        $result = array_merge($result, $this->guard('work_intake_items', [], function () use ($from, $to) {
            return [
                'intake_new' => (int) WorkIntakeItem::query()
                    ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])->count(),
                'intake_open' => (int) WorkIntakeItem::query()
                    // V218: blank status = new/open (baki sob
                    // jaygay), Reports e bad porto.
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('new', 'organised', '')")->count(),
            ];
        }));

        return array_merge($result, $this->guard('quote_requests', [], function () use ($from, $to) {
            return [
                'quotes' => (int) QuoteRequest::query()
                    ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])->count(),
                'quotes_new' => (int) QuoteRequest::query()
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status').' = ?', [QuoteRequest::STATUS_NEW])->count(),
            ];
        }));
    }

    /** @return array<string, mixed> */
    public function payments(Carbon $from, Carbon $to): array
    {
        $to = $this->cappedTo($to);
        $empty = ['in_released' => '0.00', 'out_released' => '0.00',
            'due_total' => '0.00', 'due_count' => 0,
            'due_in_total' => '0.00', 'due_in_count' => 0, 'refunded' => '0.00'];

        return $this->guard('payments', $empty, function () use ($from, $to) {
            // V138: Reports total sob currency jog korto
            // (PaymentService V137 fix ekhane chilo na) —
            // sudhu config currency, minor-unit sum.
            $currency = strtoupper(trim((string) config('dashboard.payment.currency', 'BDT')));
            // V145: legacy casing/space status/direction/currency
            // report total theke hariye jeto (PaymentService e chilo).
            $onlyCurrency = fn ($q) => $q->whereRaw('UPPER(TRIM(currency)) = ?', [$currency]);
            // V214: blank status = pending, negative legacy
            // row total komabe na (PaymentService V197).
            $sum = fn ($q) => \App\Support\Money::str(
                $q->get()->sum(fn ($p) => max(0, \App\Support\Money::minor($p->amount))));
            $released = Payment::query()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'released'")
                ->tap($onlyCurrency)
                ->whereBetween('paid_at', [$from->copy()->utc(), $to->copy()->utc()]);
            $due = Payment::query()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('', 'pending', 'approved', 'held')")
                ->tap($onlyCurrency);

            return [
                'in_released' => $sum((clone $released)->whereRaw(\App\Support\TextGuard::sqlStatusKey('direction')." = 'in'")),
                'out_released' => $sum((clone $released)->whereRaw(\App\Support\TextGuard::sqlStatusKey('direction')." = 'out'")),
                // V119: in+out jog kore due dekhaito (PaymentService
                // er motoi) — due_total sudhu to-pay, in alada.
                'due_total' => $sum((clone $due)->whereRaw(\App\Support\TextGuard::sqlStatusKey('direction')." != 'in'")),
                'due_count' => (int) (clone $due)->whereRaw(\App\Support\TextGuard::sqlStatusKey('direction')." != 'in'")->count(),
                'due_in_total' => $sum((clone $due)->whereRaw(\App\Support\TextGuard::sqlStatusKey('direction')." = 'in'")),
                'due_in_count' => (int) (clone $due)->whereRaw(\App\Support\TextGuard::sqlStatusKey('direction')." = 'in'")->count(),
                'refunded' => $sum(Payment::query()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'refunded'")
                    ->tap($onlyCurrency)
                    ->whereBetween('updated_at', [$from->copy()->utc(), $to->copy()->utc()])),
            ];
        });
    }

    /** Payroll totals — caller must already be manager. */
    public function payroll(Carbon $from, Carbon $to): array
    {
        $empty = ['runs' => 0, 'released_total' => '0.00', 'draft_total' => '0.00'];

        return $this->guard('payroll_runs', $empty, function () use ($from, $to) {
            $months = [];
            $cursor = $from->copy()->startOfMonth();
            while ($cursor->lte($to)) {
                $months[] = $cursor->format('Y-m');
                $cursor->addMonth();
            }
            // V147: padded month (' 2026-12') run report e asto na.
            // V154: variant month ('2026/11') o canonical key
            // diyei milbe, na hole released taka report e nai.
            $allRuns = PayrollRun::query()->get()->filter(
                fn ($r) => in_array(
                    $this->canonicalMonthKey($r->month), $months, true));
            // V151: twin run (padded draft + canonical released)
            // report e duibar count hoto, ek-i salary duita
            // total ei asto. Month proti ekta-i: released >
            // approved > draft.
            $rank = ['released' => 3, 'approved' => 2, 'draft' => 1];
            $chosen = [];
            foreach ($allRuns as $run) {
                $month = $this->canonicalMonthKey($run->month);
                $status = \App\Support\TextGuard::statusKey((string) $run->status);
                if (! isset($chosen[$month])
                    || ($rank[$status] ?? 0)
                        > ($rank[\App\Support\TextGuard::statusKey(
                            (string) $chosen[$month]->status)] ?? 0)) {
                    $chosen[$month] = $run;
                }
            }
            // V169: float jog e boro total e paisa drift hoto —
            // onno jaygar moto minor-unit int ei jog.
            $released = 0;
            $draft = 0;
            foreach ($chosen as $run) {
                $status = \App\Support\TextGuard::statusKey((string) $run->status);
                if ($status === 'released') {
                    $released += \App\Support\Money::minor($run->total_net);
                } elseif (in_array($status, ['draft', 'approved'], true)) {
                    $draft += \App\Support\Money::minor($run->total_net);
                }
            }

            return [
                'runs' => count($chosen),
                'released_total' => \App\Support\Money::str($released),
                'draft_total' => \App\Support\Money::str($draft),
            ];
        });
    }

    /**
     * Person scorecard rows. Manager: whole team (comparison view).
     * Others: only their own row.
     *
     * @return array<int, array<string, mixed>>
     */
    public function scorecard(User $actor, Carbon $from, Carbon $to): array
    {
        try {
            $users = $this->isManager($actor)
                // V154: role-null admin scorecard theke bad
                // porto (Employees page e thake). Admin o nao.
                ? User::query()->where(fn ($q) => $q
                        ->whereNotNull('role')->orWhere('is_admin', true))
                    ->orderBy('name')->limit(100)
                    ->get(['id', 'name', 'role', 'designation', 'is_active'])
                : collect([$actor]);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        $rows = $users->map(function (User $member) use ($from, $to): array {
            $attendance = $this->attendance($from, $to, $member->id);
            $tasks = $this->tasks($from, $to, $member->id);
            $quality = $this->quality($from, $to, $member->id);
            $updates = $this->dailyUpdates($from, $to, $member->id);

            return [
                'user_id' => $member->id,
                'name' => $member->name,
                'designation' => $member->designationLabel(),
                'role' => $member->staffRole()?->label() ?? '—',
                'worked' => AttendanceSession::hoursLabel($attendance['worked_minutes']),
                'worked_minutes' => $attendance['worked_minutes'],
                'present_days' => $attendance['present_days'],
                'late_days' => $attendance['late_days'],
                'absent_days' => $attendance['absent_days'],
                'tasks_done' => $tasks['done'],
                'tasks_overdue' => $tasks['overdue'],
                'on_time_percent' => $tasks['on_time_percent'],
                'quality_ftr_percent' => $quality['first_time_right_percent'],
                'quality_score' => $quality['average_score'],
                'updates_submitted' => $updates['submitted'],
            ];
        })->all();

        // Team comparison order: most tasks done, then most hours.
        usort($rows, fn ($a, $b) => [$b['tasks_done'], $b['worked_minutes']]
            <=> [$a['tasks_done'], $a['worked_minutes']]);

        return $rows;
    }

    /** V189: scorecard cap-100 er exact total (manager only). */
    public function scorecardTotal(User $actor): int
    {
        if (! $this->isManager($actor)) {
            return 1;
        }
        try {
            return User::query()->where(fn ($q) => $q
                ->whereNotNull('role')->orWhere('is_admin', true))->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** V154: PayrollService canonicalMonthKey er motoi. */
    protected function canonicalMonthKey(?string $month): ?string
    {
        // V213: PayrollService moto monthKey fold age.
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

    protected function guard(string $table, array $empty, callable $fn): array
    {
        try {
            if (! Schema::hasTable($table)) {
                return $empty;
            }

            return $fn();
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }
}
