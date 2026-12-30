<?php

namespace App\Services;

use App\Models\QaReview;
use App\Models\Task;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quality review (Step 7): submitted proof -> OM approve/rework with
 * checklist, score and defect reason. Task status rules still live in
 * TaskService; this service records the review around that transition.
 */
class QualityService
{
    public function available(): bool
    {
        try {
            return Schema::hasTable('qa_reviews') && Schema::hasTable('tasks');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function isManager(?User $user): bool
    {
        // V130: deactivated OM purono session diye review korte parto.
        return (bool) $user && $user->is_active !== false
            && ($user->isOperationManager() || $user->is_admin);
    }

    /** Submitted / QA-review tasks, oldest proof first. */
    public function queue(int $limit = 100): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            // V128: future created_at task QA queue te asto,
            // review o kora jeto — ekhono toiri-i hoy ni.
            return Task::query()
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                // V131: legacy 'Submitted' queue/review e atke jeto.
                ->whereRaw("LOWER(TRIM(status)) IN ('submitted','qa_review')")
                ->with(['assignee', 'assigner', 'assets', 'checklist', 'qaReviews.reviewer'])
                ->orderByRaw('submitted_at IS NULL, submitted_at ASC')
                ->limit($limit)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    public function queueCount(): int
    {
        if (! $this->available()) {
            return 0;
        }

        try {
            return Task::query()
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                // V131: legacy 'Submitted' queue/review e atke jeto.
                ->whereRaw("LOWER(TRIM(status)) IN ('submitted','qa_review')")->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Record an OM quality decision and move the task through
     * TaskService (approved completes it; rework returns it with the
     * defect reason). Checklist accepts label=>bool or a label list.
     */
    public function review(
        User $actor,
        Task $task,
        string $decision,
        ?int $score = null,
        array $checklist = [],
        ?string $defectReason = null,
        ?string $note = null,
    ): QaReview {
        if (! $this->available()) {
            throw new \DomainException('Quality review is starting; database update pending.');
        }

        if (! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can review quality.');
        }

        if (! in_array($decision, QaReview::DECISIONS, true)) {
            throw new \DomainException('Unknown quality decision: '.$decision);
        }

        if (! in_array(strtolower(trim((string) $task->status)),
            ['submitted', 'qa_review'], true)) {
            throw new \DomainException('Only submitted work can be quality reviewed.');
        }

        if ($score !== null && ($score < 1 || $score > 5)) {
            throw new \DomainException('Quality score must be between 1 and 5.');
        }

        // V120: invisible-only defect/note filled() pass korto —
        // rework karon charai chole jeto. Faka dhoro.
        if (\App\Support\TextGuard::invisibleOnly($defectReason)) {
            $defectReason = null;
        }
        if (\App\Support\TextGuard::invisibleOnly($note)) {
            $note = null;
        }
        if ($decision === 'rework' && ! filled($defectReason) && ! filled($note)) {
            throw new \DomainException('Rework needs a defect reason or review note.');
        }

        return DB::transaction(function () use ($actor, $task, $decision, $score, $checklist, $defectReason, $note) {
            // V109: double submit / duijon OM ekshathe review korle
            // duita QaReview hoye jeto. Lock kore fresh status
            // abar check — prothom review er pore task ar
            // submitted/qa_review thakbe na.
            $task = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (! in_array(strtolower(trim((string) $task->status)),
                ['submitted', 'qa_review'], true)) {
                throw new \DomainException('This work was already reviewed.');
            }
            // V128: direct POST e future task review hoto.
            if ($task->created_at && $task->created_at->gt(now())) {
                throw new \DomainException('This work is not ready for review yet. Refresh the page.');
            }

            $review = new QaReview([
                'task_id' => $task->id,
                'reviewer_id' => $actor->id,
                'decision' => $decision,
                'score' => $score,
                'checklist' => $this->normaliseChecklist($checklist, $task),
                'defect_reason' => $defectReason,
                'note' => $note,
            ]);
            // V109: assignee snapshot — pore reassign holeo review
            // jar kaj chilo tar stats ei thakbe. Column ready na
            // hole (migration pending) ager motoi cholbe.
            if ($this->hasAssigneeSnapshot()) {
                $review->forceFill(['assignee_id' => $task->assigned_to]);
            }
            $review->save();

            app(TaskService::class)->transition($actor, $task, $decision, [
                'reason' => $defectReason ?: $note,
            ]);

            Audit::log('quality.reviewed', $review, after: [
                'task_id' => $task->id,
                'assigned_to' => $task->assigned_to,
                'decision' => $decision,
                'score' => $score,
            ], reason: $defectReason ?: $note, actor: $actor);

            return $review->fresh(['task.assignee', 'reviewer']);
        });
    }

    /**
     * Person quality stats. First-time-right = share of reviewed tasks
     * whose FIRST review was approved.
     *
     * @return array{reviews:int,approved:int,rework:int,rework_count:int,reviewed_tasks:int,first_time_right_percent:?float,average_score:?float}
     */
    public function statsFor(User $user, ?string $from = null, ?string $to = null): array
    {
        $empty = [
            'reviews' => 0, 'approved' => 0, 'rework' => 0, 'rework_count' => 0,
            'reviewed_tasks' => 0, 'first_time_right_percent' => null,
            'average_score' => null,
        ];

        if (! $this->available()) {
            return $empty;
        }

        try {
            $reviews = QaReview::query()
                // V109: snapshot thakle setai; purono null row e
                // task er assignee (ager behaviour).
                ->when($this->hasAssigneeSnapshot(),
                    fn ($q) => $q->where(fn ($w) => $w
                        ->where('assignee_id', $user->id)
                        ->orWhere(fn ($legacy) => $legacy
                            ->whereNull('assignee_id')
                            ->whereHas('task', fn ($t) => $t->where('assigned_to', $user->id)))),
                    fn ($q) => $q->whereHas('task', fn ($t) => $t->where('assigned_to', $user->id)))
                // V129: future QA stats eo dhukto (list/chart e bad chilo).
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->orderBy('created_at')->orderBy('id')->get();

            if ($reviews->isEmpty()) {
                return $empty;
            }

            $byTask = $reviews->groupBy('task_id');
            // V137: legacy 'Approved' count/FTR e porto na.
            $normDecision = fn ($r) => strtolower(trim((string) $r->decision));
            $firstApproved = $byTask->filter(
                fn (Collection $taskReviews) => $taskReviews->first()
                    && $normDecision($taskReviews->first()) === 'approved'
            )->count();
            // V129: legacy 99/0 score average 99/5 dekhaito.
            $scores = $reviews->pluck('score')
                ->filter(fn ($score) => $score !== null && $score >= 1 && $score <= 5);

            return [
                'reviews' => $reviews->count(),
                'approved' => $reviews->filter(fn ($r) => $normDecision($r) === 'approved')->count(),
                'rework' => $reviews->filter(fn ($r) => $normDecision($r) === 'rework')->count(),
                'rework_count' => $reviews->filter(fn ($r) => $normDecision($r) === 'rework')->count(),
                'reviewed_tasks' => $byTask->count(),
                'first_time_right_percent' => $byTask->isEmpty()
                    ? null
                    : round($firstApproved * 100 / $byTask->count(), 1),
                'average_score' => $scores->isEmpty() ? null : round((float) $scores->avg(), 2),
            ];
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }

    /** V117: teamStats 100 cap — total label er jonno. */
    public function teamStatsTotal(): int
    {
        try {
            return User::query()->whereNotNull('role')
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** Stats for every active staff member (OM quality board). */
    public function teamStats(): Collection
    {
        try {
            $staff = User::query()->whereNotNull('role')
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->orderBy('name')->limit(100)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }

        return $staff->map(fn (User $member): array => [
            'user' => $member,
            'stats' => $this->statsFor($member),
        ])->values();
    }

    protected function hasAssigneeSnapshot(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                $ready = Schema::hasColumn('qa_reviews', 'assignee_id');
            } catch (\Throwable $e) {
                $ready = false;
            }
        }

        return $ready;
    }

    protected function normaliseChecklist(array $checklist, ?Task $task = null): array
    {
        $normalised = [];
        // V118: form ekhon item id pathay (label e dot/duplicate
        // thakle old() restore ar key duitai bhangto). Id theke
        // label server-side map; stored format ager label=>bool.
        $labelsById = $task
            ? $task->checklist()->pluck('label', 'id')
            : collect();

        foreach ($checklist as $label => $value) {
            $isIdKey = is_int($label)
                || (is_string($label) && ctype_digit($label));
            $isBoolValue = in_array($value,
                ['0', '1', 0, 1, true, false], true);
            if ($task && $isIdKey && $isBoolValue) {
                // V120: onno task er / purono checklist id
                // chupchap bad jeto — review ordhek record hoto.
                if (! $labelsById->has((int) $label)) {
                    throw new \DomainException(
                        'Checklist changed. Refresh the page, then review again.');
                }
                $itemLabel = $labelsById[(int) $label] ?? null;
                if ($itemLabel === null || ! filled($itemLabel)) {
                    continue;
                }
                $done = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                // Duplicate label: ekta fail hole fail-i thakbe.
                $normalised[$itemLabel] = ($normalised[$itemLabel] ?? true)
                    && $done;
            } elseif (is_int($label) && is_string($value)) {
                $normalised[$value] = true;
            } elseif (is_string($label) && filled($label)) {
                $normalised[$label] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $normalised;
    }
}
