<?php

namespace App\Services;

use App\Enums\StaffRole;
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
        // V189: legacy "Operation Manager" / space-wala role
        // raw check e manager hoto na — isOperationManager()
        // normalize kore, invalid role eo crash kore na.
        return (bool) $user && $user->is_active !== false
            && ($user->is_admin || $user->isOperationManager());
    }

    /** V140: valid staff role ba admin sudhu — legacy role bad. */
    protected function staffQuery()
    {
        // V190: legacy-role staff o team stats e.
        return User::query()
            ->where(fn ($q) => $q
                ->where(fn ($staff) => $staff
                    ->withNormalizedRoles(StaffRole::cases()))
                // Admin role chara thakleo asbe; invalid legacy
                // role wala admin designationLabel() e crash
                // korto bole bad.
                ->orWhere(fn ($admin) => $admin
                    ->where('is_admin', true)->whereNull('role')))
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'));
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
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted','qa_review')")
                ->with(['assignee', 'assigner', 'assets', 'checklist', 'qaReviews.reviewer'])
                // V163: submitted_at faka legacy proof seshe
                // pore thakto — created_at dhore purono age,
                // soman hole id. COALESCE SQLite/MySQL duitai.
                ->orderByRaw('COALESCE(submitted_at, created_at) ASC, id ASC')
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
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted','qa_review')")->count();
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
        ?string $expectedSubmittedAt = null,
    ): QaReview {
        if (! $this->available()) {
            throw new \DomainException('Quality review is starting; database update pending.');
        }

        if (! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can review quality.');
        }

        // V146: nijer kaj nije approve kore score/FTR
        // barano jeto — second pair of eyes lagbei.
        if ((int) $task->assigned_to === (int) $actor->id) {
            throw new \DomainException(
                'You cannot quality review your own work. Ask another OM/admin.');
        }

        if (! in_array($decision, QaReview::DECISIONS, true)) {
            throw new \DomainException('Unknown quality decision: '.$decision);
        }

        if ($score !== null && ($score < 1 || $score > 5)) {
            throw new \DomainException('Quality score must be between 1 and 5.');
        }

        // V120: invisible-only defect/note filled() pass korto —
        // rework karon charai chole jeto. Faka dhoro.
        // V150: symbol-only (./---) karon o faka-i dhoro.
        if (\App\Support\TextGuard::invisibleOnly($defectReason)
            || (filled($defectReason)
                && ! preg_match('/[\p{L}\p{N}]/u', (string) $defectReason))) {
            $defectReason = null;
        }
        if (\App\Support\TextGuard::invisibleOnly($note)
            || (filled($note)
                && ! preg_match('/[\p{L}\p{N}]/u', (string) $note))) {
            $note = null;
        }
        if ($decision === 'rework' && ! filled($defectReason) && ! filled($note)) {
            throw new \DomainException('Rework needs a defect reason or review note.');
        }

        // V150: double-click e second identical approve/rework
        // error dito, othocho decision already save. Sesh
        // review actor+decision+score+reason/note hubhu mille
        // setai success ferot, notun review row hobe na.
        if (! in_array(\App\Support\TextGuard::statusKey((string) $task->status),
            ['submitted', 'qa_review'], true)) {
            $same = $this->matchingReview($actor, $task, $decision,
                $score, $defectReason, $note, $checklist);
            if ($same) {
                return $same;
            }
            throw new \DomainException('Only submitted work can be quality reviewed.');
        }

        return DB::transaction(function () use ($actor, $task, $decision, $score, $checklist, $defectReason, $note, $expectedSubmittedAt) {
            // V109: double submit / duijon OM ekshathe review korle
            // duita QaReview hoye jeto. Lock kore fresh status
            // abar check — prothom review er pore task ar
            // submitted/qa_review thakbe na.
            $task = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ((int) $task->assigned_to === (int) $actor->id) {
                throw new \DomainException(
                    'You cannot quality review your own work. Ask another OM/admin.');
            }
            if (! in_array(\App\Support\TextGuard::statusKey((string) $task->status),
                ['submitted', 'qa_review'], true)) {
                // V150: ek sathe double submit — prothom ta
                // commit hole second ta hubhu ek-i hole
                // already-reviewed error na, success.
                $same = $this->matchingReview($actor, $task, $decision,
                    $score, $defectReason, $note, $checklist);
                if ($same) {
                    return $same;
                }
                throw new \DomainException('This work was already reviewed.');
            }
            // V161: rework er pore notun proof submit hole
            // purono page theke na-dekha proof approve hoto.
            // V164: legacy null stamp er page 'none' pathay —
            // majhe resubmit e stamp bosle purono page er
            // na-dekha proof approve hoto (faka stamp skip).
            // Stamp ekebare na pathale (null) purono API
            // caller ager motoi cholbe.
            if ($expectedSubmittedAt !== null
                && (in_array($expectedSubmittedAt, ['none', ''], true)
                        ? null : $expectedSubmittedAt)
                    !== $task->submitted_at?->toDateTimeString()) {
                throw new \DomainException(
                    'Proof changed since you opened it. Refresh and check the new proof first.');
            }
            // V166: assignee chole gele rework tar bondho
            // account ei fire jeto, kajer malik thakto na.
            // Approve cholbe; rework er age reassign lagbe.
            // V177: Viewer/invalid-role assignee o dead end
            // (TaskService::assertAssignable er motoi) —
            // read-only/panel-hin account e rework atke thakto.
            if ($decision === 'rework'
                && $task->assigned_to !== null) {
                $assignee = User::withTrashed()
                    ->find($task->assigned_to);
                if (! $assignee || $assignee->trashed()
                    || $assignee->is_active === false
                    || (! $assignee->is_admin
                        && ($assignee->staffRole() === null
                            || $assignee->staffRole()
                                === StaffRole::Viewer))) {
                    throw new \DomainException(
                        'Owner inactive. Reassign the task first, then send rework.');
                }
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
     * V150: sesh review ta hubhu ek-i actor/decision/score/
     * reason/note hole seta ferot dao (double-submit success),
     * na hole null. Faka ar null ek-i dhora hoy.
     */
    protected function matchingReview(
        User $actor, Task $task, string $decision, ?int $score,
        ?string $defectReason, ?string $note, array $checklist = [],
    ): ?QaReview {
        $latest = QaReview::query()->where('task_id', $task->id)
            ->orderByDesc('id')->first();
        // V160: replay sudhu double-submit window e — mas
        // pore cancelled task eo "Quality approved" asto.
        // Task status o decision er result er sathe milte hobe.
        if ($latest && ($latest->created_at === null
                || $latest->created_at->lt(now()->subMinutes(10))
                || \App\Support\TextGuard::statusKey((string) $task->status) !== $decision)) {
            return null;
        }
        if (! $latest
            || (int) $latest->reviewer_id !== (int) $actor->id
            || $latest->decision !== $decision
            || ($latest->score === null ? null : (int) $latest->score)
                !== $score
            || trim((string) $latest->defect_reason)
                !== trim((string) $defectReason)
            || trim((string) $latest->note) !== trim((string) $note)) {
            return null;
        }
        // V151: checklist alada holeo replay success bolto,
        // stored checklist pathano tar sathe milto na.
        $stored = is_array($latest->checklist)
            ? $latest->checklist : [];
        $sent = $this->normaliseChecklist($checklist, $task);
        ksort($stored);
        ksort($sent);
        if ($stored !== $sent) {
            return null;
        }

        return $latest->fresh(['task.assignee', 'reviewer']);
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
                // V146: null created_at age eshe FTR ulta
                // hoto — null sobar pore.
                ->orderByRaw('created_at IS NULL, created_at ASC, id ASC')
                ->get();

            if ($reviews->isEmpty()) {
                return $empty;
            }

            $byTask = $reviews->groupBy('task_id');
            // V137: legacy 'Approved' count/FTR e porto na.
            $normDecision = fn ($r) => \App\Support\TextGuard::statusKey((string) $r->decision);
            // V149: first review unknown legacy hole pore
            // approved/rework thakleo FTR theke task bad
            // porto — first KNOWN decision tai FTR.
            $firstKnown = $byTask->map(
                fn (Collection $taskReviews) => $taskReviews->first(
                    fn ($r) => in_array($normDecision($r),
                        ['approved', 'rework'], true)));
            $firstApproved = $firstKnown->filter(
                fn ($r) => $r && $normDecision($r) === 'approved'
            )->count();
            $knownFirst = $firstKnown->filter()->count();
            // V129: legacy 99/0 score average 99/5 dekhaito.
            $scores = $reviews->pluck('score')
                ->filter(fn ($score) => $score !== null && $score >= 1 && $score <= 5);

            return [
                'reviews' => $reviews->count(),
                'approved' => $reviews->filter(fn ($r) => $normDecision($r) === 'approved')->count(),
                'rework' => $reviews->filter(fn ($r) => $normDecision($r) === 'rework')->count(),
                'rework_count' => $reviews->filter(fn ($r) => $normDecision($r) === 'rework')->count(),
                'reviewed_tasks' => $byTask->count(),
                'first_time_right_percent' => $knownFirst === 0
                    ? null
                    : round($firstApproved * 100 / $knownFirst, 1),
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
            return $this->staffQuery()->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** Stats for every active staff member (OM quality board). */
    public function teamStats(): Collection
    {
        try {
            $staff = $this->staffQuery()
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
            // V156: id-key te non-bool value chupchap drop
            // hoto — review ordhek record, keu janto na.
            if ($task && $isIdKey && ! $isBoolValue) {
                throw new \DomainException(
                    'Checklist tick must be 0 or 1. Refresh the page, then review again.');
            }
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
