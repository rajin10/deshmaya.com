<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\Task;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Daily work updates (Step 7): plan / done / blockers / tomorrow,
 * auto-filled from real completed tasks + attendance hours, OM review.
 * Guarded pre-migration like the earlier dashboard services.
 */
class DailyUpdateService
{
    public function available(): bool
    {
        try {
            return Schema::hasTable('daily_updates');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function isManager(?User $user): bool
    {
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    public function timezone(): string
    {
        return (string) config('dashboard.attendance.timezone', 'Asia/Dhaka');
    }

    public function workDate(?Carbon $at = null): string
    {
        return app(AttendanceService::class)->workDate($at);
    }

    public function cutoffPassed(): bool
    {
        $attendance = app(AttendanceService::class);
        if ($attendance->isWeeklyOff()) {
            return false;
        }

        $cutoff = Carbon::parse(
            $attendance->localNow()->toDateString().' '
            .config('dashboard.attendance.daily_update_cutoff', '21:00'),
            $this->timezone()
        );

        return $attendance->localNow()->gte($cutoff);
    }

    /** Active staff who owe a daily update. */
    public function staffUsers(): Collection
    {
        try {
            return User::query()->whereNotNull('role')
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->orderBy('name')->limit(100)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /**
     * Honest auto-fill from real data: today's approved tasks, open
     * blocked reasons, tomorrow's due tasks and attendance hours.
     *
     * @return array{plan:string,done:string,blockers:string,tomorrow:string,hours_label:string,completed_count:int,open_count:int}
     */
    public function autoFill(User $user, ?string $workDate = null): array
    {
        $workDate ??= $this->workDate();
        $dayStart = Carbon::parse($workDate.' 00:00:00', $this->timezone());
        $dayEnd = $dayStart->copy()->endOfDay();
        $completed = collect();
        $open = collect();
        $blocked = collect();
        $tomorrow = collect();

        try {
            if (Schema::hasTable('tasks')) {
                $completed = Task::query()->where('assigned_to', $user->id)
                    ->where('status', 'approved')
                    ->whereBetween('completed_at', [$dayStart->copy()->utc(), $dayEnd->copy()->utc()])
                    ->orderBy('completed_at')->limit(50)->get();
                $open = Task::query()->where('assigned_to', $user->id)
                    ->whereIn('status', Task::OPEN_STATUSES)
                    ->orderByRaw('due_at IS NULL, due_at ASC')->limit(50)->get();
                $blocked = $open->where('status', 'blocked')->values();
                $tomorrowStart = $dayStart->copy()->addDay();
                $tomorrow = $open->filter(fn (Task $task) => $task->due_at
                    && $task->due_at->copy()->setTimezone($this->timezone())
                        ->isSameDay($tomorrowStart))->values();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $hoursLabel = '0h 00m';
        try {
            $attendance = app(AttendanceService::class);
            $session = $workDate === $this->workDate()
                ? $attendance->todayFor($user)
                : AttendanceSession::query()->where('user_id', $user->id)
                    ->whereDate('work_date', $workDate)->with('breaks')->first();
            $minutes = $workDate === $this->workDate()
                ? $attendance->liveWorkedMinutes($session)
                : (int) ($session?->worked_minutes ?? 0);
            $hoursLabel = AttendanceSession::hoursLabel($minutes);
        } catch (\Throwable $e) {
            report($e);
        }

        $lines = fn (Collection $tasks, bool $withReason = false): string => $tasks
            ->map(fn (Task $task) => '- '.$task->title
                .($withReason && $task->blocked_reason ? ' — '.$task->blocked_reason : ''))
            ->implode("\n");

        return [
            'plan' => $lines($open->take(10)),
            'done' => trim($lines($completed)
                ."\nWorked today: ".$hoursLabel),
            'blockers' => $lines($blocked, true),
            'tomorrow' => $lines($tomorrow),
            'hours_label' => $hoursLabel,
            'completed_count' => $completed->count(),
            'open_count' => $open->count(),
        ];
    }

    /** Save a draft or submit today's update (one row per person/day). */
    public function submit(User $user, array $data, string $status = 'submitted', ?string $workDate = null): DailyUpdate
    {
        if (! $this->available()) {
            throw new \DomainException('Daily updates are starting; database update pending.');
        }

        if (! in_array($status, ['draft', 'submitted'], true)) {
            throw new \DomainException('Daily update can only be saved as draft or submitted.');
        }

        $workDate ??= $this->workDate();
        if ($workDate > $this->workDate()) {
            throw new \DomainException('Daily update cannot be submitted for a future date.');
        }

        $existing = DailyUpdate::query()->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)->first();

        if ($existing?->status === 'approved') {
            throw new \DomainException('This daily update is already approved by the Operation Manager.');
        }

        $auto = $this->autoFill($user, $workDate);
        // Not updateOrCreate(['work_date' => $workDate]): the date cast
        // stores 'Y-m-d 00:00:00' in sqlite, so an equality lookup on
        // 'Y-m-d' misses the existing row and the insert then violates
        // unique(user_id, work_date) on resubmission. $existing was
        // already found with whereDate() above.
        $attributes = [
            'plan' => filled($data['plan'] ?? null) ? $data['plan'] : $auto['plan'],
            'done' => filled($data['done'] ?? null) ? $data['done'] : $auto['done'],
            'blockers' => $data['blockers'] ?? $auto['blockers'],
            'tomorrow' => filled($data['tomorrow'] ?? null) ? $data['tomorrow'] : $auto['tomorrow'],
            'status' => $status,
            // Resubmission after correction waits for a fresh review.
            'reviewed_by' => $status === 'submitted' ? null : $existing?->reviewed_by,
            'review_note' => $status === 'submitted' ? null : $existing?->review_note,
            'submitted_at' => $status === 'submitted' ? now() : $existing?->submitted_at,
        ];

        if ($status === 'submitted'
            && blank($attributes['plan']) && blank($attributes['done']) && blank($attributes['tomorrow'])) {
            throw new \DomainException('Write what you did today first.');
        }

        if ($existing) {
            $existing->update($attributes);
            $update = $existing;
        } else {
            $update = DailyUpdate::query()->create([
                'user_id' => $user->id,
                'work_date' => $workDate,
                ...$attributes,
            ]);
        }

        Audit::log($status === 'submitted' ? 'daily_update.submitted' : 'daily_update.drafted',
            $update, after: ['work_date' => $workDate, 'status' => $status], actor: $user);

        return $update->fresh(['user', 'reviewer']);
    }

    public function todayFor(User $user, ?string $workDate = null): ?DailyUpdate
    {
        if (! $this->available()) {
            return null;
        }

        try {
            return DailyUpdate::query()->where('user_id', $user->id)
                ->whereDate('work_date', $workDate ?? $this->workDate())
                ->with(['user', 'reviewer'])->first();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function historyFor(User $user, int $limit = 31): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return DailyUpdate::query()->where('user_id', $user->id)
                ->orderByDesc('work_date')->limit($limit)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /** Team rows for a date: update or missing, submitted first. */
    public function teamForDate(?string $workDate = null): Collection
    {
        $workDate ??= $this->workDate();
        $updates = collect();

        if ($this->available()) {
            try {
                $updates = DailyUpdate::query()->whereDate('work_date', $workDate)
                    ->with(['user', 'reviewer'])->get()->keyBy('user_id');
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->staffUsers()->map(function (User $member) use ($updates): array {
            $update = $updates->get($member->id);

            return [
                'user' => $member,
                'update' => $update,
                'status' => $update?->status ?? 'missing',
                'submitted' => (bool) $update?->isSubmitted(),
            ];
        })->sortBy(fn (array $row) => $row['submitted'] ? 0 : 1)->values();
    }

    /** Staff with no submitted update for the date (draft counts missing). */
    public function missingForDate(?string $workDate = null): Collection
    {
        return $this->teamForDate($workDate)
            ->reject(fn (array $row) => $row['submitted'])
            ->map(fn (array $row) => $row['user'])->values();
    }

    /** Missing list only once the configured cut-off has passed. */
    public function missingToday(): Collection
    {
        return $this->cutoffPassed() ? $this->missingForDate() : collect();
    }

    /** OM review: approved, or needs correction with a required note. */
    public function review(User $actor, DailyUpdate $update, string $decision, ?string $note = null): DailyUpdate
    {
        if (! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can review daily updates.');
        }

        if (! in_array($decision, ['approved', 'needs_correction'], true)) {
            throw new \DomainException('Unknown daily update decision: '.$decision);
        }

        if ($decision === 'needs_correction' && ! filled($note)) {
            throw new \DomainException('Needs correction requires a review note.');
        }

        // V92: draft (submit e hoy nai) approve kora jeto — staff
        // pore ar edit/submit korte parto na, half lekha lock hoto.
        if ($update->status === 'draft') {
            throw new \DomainException('Wait for the staff member to submit first.');
        }
        // V98: approved update stale page theke needs_correction
        // hoye jeto, ar needs_correction resubmit charai approve
        // hoto. Review sudhu submitted obostha thekei hobe.
        if ($update->status !== 'submitted') {
            throw new \DomainException('This update is already reviewed. Staff must resubmit first.');
        }

        $before = ['status' => $update->status];
        $update->update([
            'status' => $decision,
            'reviewed_by' => $actor->id,
            'review_note' => $note,
        ]);

        Audit::log('daily_update.reviewed', $update, before: $before,
            after: ['status' => $decision], reason: $note, actor: $actor);

        return $update->fresh(['user', 'reviewer']);
    }

    /** @return array{submitted:int,missing:int,needs_correction:int,approved:int} */
    public function countsToday(): array
    {
        $rows = $this->teamForDate();

        return [
            'submitted' => $rows->where('submitted', true)->count(),
            'missing' => $this->missingToday()->count(),
            'needs_correction' => $rows->where('status', 'needs_correction')->count(),
            'approved' => $rows->where('status', 'approved')->count(),
        ];
    }
}
