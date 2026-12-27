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
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    /** Submitted / QA-review tasks, oldest proof first. */
    public function queue(): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return Task::query()->whereIn('status', ['submitted', 'qa_review'])
                ->with(['assignee', 'assigner', 'assets', 'checklist', 'qaReviews.reviewer'])
                ->orderByRaw('submitted_at IS NULL, submitted_at ASC')
                ->limit(100)->get();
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
            return Task::whereIn('status', ['submitted', 'qa_review'])->count();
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

        if (! in_array($task->status, ['submitted', 'qa_review'], true)) {
            throw new \DomainException('Only submitted work can be quality reviewed.');
        }

        if ($score !== null && ($score < 1 || $score > 5)) {
            throw new \DomainException('Quality score must be between 1 and 5.');
        }

        if ($decision === 'rework' && ! filled($defectReason) && ! filled($note)) {
            throw new \DomainException('Rework needs a defect reason or review note.');
        }

        return DB::transaction(function () use ($actor, $task, $decision, $score, $checklist, $defectReason, $note) {
            $review = QaReview::create([
                'task_id' => $task->id,
                'reviewer_id' => $actor->id,
                'decision' => $decision,
                'score' => $score,
                'checklist' => $this->normaliseChecklist($checklist),
                'defect_reason' => $defectReason,
                'note' => $note,
            ]);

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
                ->whereHas('task', fn ($q) => $q->where('assigned_to', $user->id))
                ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
                ->orderBy('created_at')->orderBy('id')->get();

            if ($reviews->isEmpty()) {
                return $empty;
            }

            $byTask = $reviews->groupBy('task_id');
            $firstApproved = $byTask->filter(
                fn (Collection $taskReviews) => $taskReviews->first()?->decision === 'approved'
            )->count();
            $scores = $reviews->pluck('score')->filter(fn ($score) => $score !== null);

            return [
                'reviews' => $reviews->count(),
                'approved' => $reviews->where('decision', 'approved')->count(),
                'rework' => $reviews->where('decision', 'rework')->count(),
                'rework_count' => $reviews->where('decision', 'rework')->count(),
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

    protected function normaliseChecklist(array $checklist): array
    {
        $normalised = [];

        foreach ($checklist as $label => $value) {
            if (is_int($label) && is_string($value)) {
                $normalised[$value] = true;
            } elseif (is_string($label) && filled($label)) {
                $normalised[$label] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $normalised;
    }
}
