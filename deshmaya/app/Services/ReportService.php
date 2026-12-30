<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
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
            'payments' => ($manager || $actor->role === StaffRole::Accounts)
                ? $this->payments($from, $to) : null,
            'payroll' => $manager ? $this->payroll($from, $to) : null,
            'scorecard' => $this->scorecard($actor, $from, $to),
        ];
    }

    /** @return array<string, int> */
    public function attendance(Carbon $from, Carbon $to, ?int $userId = null): array
    {
        $empty = ['worked_minutes' => 0, 'overtime_minutes' => 0, 'break_minutes' => 0,
            'present_days' => 0, 'late_days' => 0, 'absent_days' => 0, 'leave_days' => 0];

        return $this->guard('attendance_sessions', $empty, function () use ($from, $to, $userId) {
            $q = AttendanceSession::query()
                ->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $to->toDateString());
            if ($userId) {
                $q->where('user_id', $userId);
            }

            return [
                'worked_minutes' => (int) (clone $q)->sum('worked_minutes'),
                'overtime_minutes' => (int) (clone $q)->sum('overtime_minutes'),
                'break_minutes' => (int) (clone $q)->sum('break_minutes'),
                'present_days' => (int) (clone $q)->whereIn('status', ['present', 'late', 'half_day'])->count(),
                'late_days' => (int) (clone $q)->where('status', 'late')->count(),
                'absent_days' => (int) (clone $q)->where('status', 'absent')->count(),
                'leave_days' => (int) (clone $q)->where('status', 'leave')->count(),
            ];
        });
    }

    /** @return array<string, mixed> */
    public function tasks(Carbon $from, Carbon $to, ?int $userId = null): array
    {
        $empty = ['done' => 0, 'open' => 0, 'overdue' => 0, 'blocked' => 0,
            'on_time_percent' => null, 'created' => 0];

        return $this->guard('tasks', $empty, function () use ($from, $to, $userId) {
            $base = Task::query();
            if ($userId) {
                $base->where('assigned_to', $userId);
            }
            $done = (clone $base)->where('status', 'approved')
                ->whereBetween('completed_at', [$from->copy()->utc(), $to->copy()->utc()]);
            $doneCount = (int) (clone $done)->count();
            $withDue = (int) (clone $done)->whereNotNull('due_at')->count();
            $onTime = (int) (clone $done)->whereNotNull('due_at')
                ->whereColumn('completed_at', '<=', 'due_at')->count();

            return [
                'done' => $doneCount,
                'open' => (int) (clone $base)->whereIn('status', Task::OPEN_STATUSES)->count(),
                'overdue' => (int) (clone $base)->whereIn('status', Task::OPEN_STATUSES)
                    ->whereNotNull('due_at')->where('due_at', '<', now())->count(),
                'blocked' => (int) (clone $base)->where('status', 'blocked')->count(),
                'on_time_percent' => $withDue > 0 ? (int) round($onTime / $withDue * 100) : null,
                'created' => (int) (clone $base)
                    ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])->count(),
            ];
        });
    }

    /** First-time-right = first QA review per task approved. */
    public function quality(Carbon $from, Carbon $to, ?int $userId = null): array
    {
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
            $firstIds = QaReview::query()
                ->whereIn('task_id', $reviews->pluck('task_id')->unique())
                ->selectRaw('MIN(id) as id')->groupBy('task_id')->pluck('id');
            $firstByTask = $reviews->whereIn('id', $firstIds)
                ->groupBy('task_id')->map(fn ($rows) => $rows->first());
            // V137: legacy 'Approved'/'Rework' report e count
            // hoto na — norm decision diyei hisab.
            $normDecision = fn ($r) => strtolower(trim((string) $r->decision));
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
        $empty = ['submitted' => 0, 'approved' => 0, 'needs_correction' => 0];

        return $this->guard('daily_updates', $empty, function () use ($from, $to, $userId) {
            $q = DailyUpdate::query()
                ->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $to->toDateString());
            if ($userId) {
                $q->where('user_id', $userId);
            }

            return [
                'submitted' => (int) (clone $q)
                    ->whereIn('status', ['submitted', 'approved', 'needs_correction'])->count(),
                'approved' => (int) (clone $q)->where('status', 'approved')->count(),
                'needs_correction' => (int) (clone $q)->where('status', 'needs_correction')->count(),
            ];
        });
    }

    /** @return array<string, int> */
    public function intake(Carbon $from, Carbon $to): array
    {
        $result = ['intake_new' => 0, 'intake_open' => 0, 'quotes' => 0, 'quotes_new' => 0];

        $result = array_merge($result, $this->guard('work_intake_items', [], function () use ($from, $to) {
            return [
                'intake_new' => (int) WorkIntakeItem::query()
                    ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])->count(),
                'intake_open' => (int) WorkIntakeItem::query()
                    ->whereIn('status', ['new', 'organised'])->count(),
            ];
        }));

        return array_merge($result, $this->guard('quote_requests', [], function () use ($from, $to) {
            return [
                'quotes' => (int) QuoteRequest::query()
                    ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])->count(),
                'quotes_new' => (int) QuoteRequest::query()
                    ->where('status', QuoteRequest::STATUS_NEW)->count(),
            ];
        }));
    }

    /** @return array<string, mixed> */
    public function payments(Carbon $from, Carbon $to): array
    {
        $empty = ['in_released' => '0.00', 'out_released' => '0.00',
            'due_total' => '0.00', 'due_count' => 0,
            'due_in_total' => '0.00', 'due_in_count' => 0, 'refunded' => '0.00'];

        return $this->guard('payments', $empty, function () use ($from, $to) {
            // V138: Reports total sob currency jog korto
            // (PaymentService V137 fix ekhane chilo na) —
            // sudhu config currency, minor-unit sum.
            $currency = strtoupper((string) config('dashboard.payment.currency', 'BDT'));
            $onlyCurrency = fn ($q) => $q->whereRaw('UPPER(currency) = ?', [$currency]);
            $sum = fn ($q) => \App\Support\Money::str(
                $q->get()->sum(fn ($p) => \App\Support\Money::minor($p->amount)));
            $released = Payment::query()->where('status', 'released')
                ->tap($onlyCurrency)
                ->whereBetween('paid_at', [$from->copy()->utc(), $to->copy()->utc()]);
            $due = Payment::query()->whereIn('status', ['pending', 'approved', 'held'])
                ->tap($onlyCurrency);

            return [
                'in_released' => $sum((clone $released)->where('direction', 'in')),
                'out_released' => $sum((clone $released)->where('direction', 'out')),
                // V119: in+out jog kore due dekhaito (PaymentService
                // er motoi) — due_total sudhu to-pay, in alada.
                'due_total' => $sum((clone $due)->where('direction', '!=', 'in')),
                'due_count' => (int) (clone $due)->where('direction', '!=', 'in')->count(),
                'due_in_total' => $sum((clone $due)->where('direction', 'in')),
                'due_in_count' => (int) (clone $due)->where('direction', 'in')->count(),
                'refunded' => $sum(Payment::query()->where('status', 'refunded')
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
            $runs = PayrollRun::query()->whereIn('month', $months);

            return [
                'runs' => (int) (clone $runs)->count(),
                'released_total' => number_format(
                    (float) (clone $runs)->where('status', 'released')->sum('total_net'), 2, '.', ''),
                'draft_total' => number_format(
                    (float) (clone $runs)->whereIn('status', ['draft', 'approved'])->sum('total_net'), 2, '.', ''),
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
                ? User::query()->whereNotNull('role')->orderBy('name')->limit(100)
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
                'role' => $member->role?->label() ?? '—',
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
