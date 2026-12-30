<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\Task;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
                // V122: blocked/tomorrow alada query — 50-cap
                // open list theke filter korle sesher diker
                // blocked kaj chupchap hariye jeto.
                $blocked = Task::query()->where('assigned_to', $user->id)
                    ->where('status', 'blocked')
                    ->orderByRaw('due_at IS NULL, due_at ASC')->limit(50)->get();
                $tomorrowStart = $dayStart->copy()->addDay();
                $tomorrow = Task::query()->where('assigned_to', $user->id)
                    ->whereIn('status', Task::OPEN_STATUSES)
                    ->whereBetween('due_at', [
                        $tomorrowStart->copy()->utc(),
                        $tomorrowStart->copy()->endOfDay()->utc(),
                    ])
                    ->orderBy('due_at')->limit(50)->get();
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

        // V117: cap er baire kaj auto-fill e chupchap bad
        // porto — +N more line thakbe.
        $completedTotal = $completed->count();
        $openTotal = $open->count();
        try {
            if (Schema::hasTable('tasks')) {
                $completedTotal = Task::query()->where('assigned_to', $user->id)
                    ->where('status', 'approved')
                    ->whereBetween('completed_at', [$dayStart->copy()->utc(), $dayEnd->copy()->utc()])
                    ->count();
                $openTotal = Task::query()->where('assigned_to', $user->id)
                    ->whereIn('status', Task::OPEN_STATUSES)->count();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // V127: 50 lomba title auto-fill 5000 cap par kore
        // dito — submit atke jeto. 4500 e cap, +N more line.
        $lines = function (Collection $tasks, bool $withReason = false): string {
            $out = [];
            $length = 0;
            foreach ($tasks as $i => $task) {
                $line = '- '.$task->title
                    .($withReason && $task->blocked_reason ? ' — '.$task->blocked_reason : '');
                if ($length + mb_strlen($line) + 1 > 4500 && $out !== []) {
                    $out[] = '- +'.($tasks->count() - $i).' more';

                    break;
                }
                $out[] = $line;
                $length += mb_strlen($line) + 1;
            }

            return implode("\n", $out);
        };

        return [
            'plan' => trim($lines($open->take(10))
                .($openTotal > 10 ? "\n- +".($openTotal - 10).' more open tasks' : '')),
            'done' => trim($lines($completed)
                .($completedTotal > $completed->count()
                    ? "\n- +".($completedTotal - $completed->count()).' more done tasks' : '')
                ."\nWorked today: ".$hoursLabel),
            'blockers' => $lines($blocked, true),
            'tomorrow' => $lines($tomorrow),
            'hours_label' => $hoursLabel,
            // V121: count capped collection (50) theke asto —
            // 80 kaj thakleo 50 dekhaito. Exact total dao.
            'completed_count' => $completedTotal,
            'open_count' => $openTotal,
        ];
    }

    /** Save a draft or submit today's update (one row per person/day). */
    public function submit(User $user, array $data, string $status = 'submitted', ?string $workDate = null): DailyUpdate
    {
        // V137: role sorano user daily update dite parbe na
        // (admin role charao parbe).
        if ($user->role === null && ! $user->is_admin) {
            throw new \DomainException('Your role was removed. Ask Operation Manager.');
        }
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
        // V105: form sudhu ajker — direct POST e purono date e
        // update banano / history rewrite kora jeto.
        if ($workDate < $this->workDate()) {
            throw new \DomainException('Daily update is for today only. Past days cannot be changed.');
        }

        $existing = DailyUpdate::query()->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)->first();

        // V138: legacy 'Approved'/'Submitted' casing guard
        // bypass kore history rewrite hoto — normalize.
        $existingStatus = strtolower(trim((string) $existing?->status));
        if ($existingStatus === 'approved') {
            throw new \DomainException('This daily update is already approved by the Operation Manager.');
        }
        // V105: submitted update bodlano / draft e namano jeto —
        // OM purono page theke na-dekha text approve kore felto.
        // Correction lagle OM needs_correction dibe, tokhon edit.
        if ($existingStatus === 'submitted') {
            throw new \DomainException('Already submitted. Wait for Operation Manager review; ask for correction if a change is needed.');
        }

        $auto = $this->autoFill($user, $workDate);
        // Not updateOrCreate(['work_date' => $workDate]): the date cast
        // stores 'Y-m-d 00:00:00' in sqlite, so an equality lookup on
        // 'Y-m-d' misses the existing row and the insert then violates
        // unique(user_id, work_date) on resubmission. $existing was
        // already found with whereDate() above.
        // Present-empty mane clear (null), absent mane ager draft
        // thakbe, draft na thakle auto-fill. Age field clear kora
        // jeto na, ar absent field draft muche auto-fill bosato.
        $field = function (string $key) use ($data, $existing, $auto): ?string {
            if (array_key_exists($key, $data)) {
                return filled($data[$key]) ? (string) $data[$key] : null;
            }

            return $existing ? $existing->{$key}
                : (filled($auto[$key]) ? $auto[$key] : null);
        };
        $attributes = [
            'plan' => $field('plan'),
            'done' => $field('done'),
            'blockers' => $field('blockers'),
            'tomorrow' => $field('tomorrow'),
            'status' => $status,
            // Resubmission after correction waits for a fresh review.
            'reviewed_by' => $status === 'submitted' ? null : $existing?->reviewed_by,
            'review_note' => $status === 'submitted' ? null : $existing?->review_note,
            'submitted_at' => $status === 'submitted' ? now() : $existing?->submitted_at,
        ];

        // Empty guard: auto "Worked today:" line content na.
        // Real lekha ba ajker completed task thaklei submit hobe.
        $doneReal = trim((string) preg_replace(
            '/^Worked today:.*$/m', '', (string) $attributes['done']));
        if ($status === 'submitted'
            && blank($attributes['plan']) && $doneReal === ''
            && blank($attributes['tomorrow'])
            && blank($attributes['blockers'] ?? null)
            && (int) $auto['completed_count'] === 0) {
            throw new \DomainException('Write what you did today first.');
        }

        // V111: stale submit approved update ulta dito, ar
        // concurrent first submit unique 500 dito. User lock +
        // fresh status check transaction vitore.
        $update = DB::transaction(function () use ($user, $workDate, $attributes, $existing) {
            User::whereKey($user->id)->lockForUpdate()->first();
            $fresh = DailyUpdate::query()->where('user_id', $user->id)
                ->whereDate('work_date', $workDate)->lockForUpdate()->first();
            if ($fresh && $fresh->status === 'approved') {
                throw new \DomainException('This daily update is already approved by the Operation Manager.');
            }
            if ($fresh && $fresh->status === 'submitted'
                && (! $existing || $existing->status !== 'submitted')) {
                // Nijer ager check pass koreche mane tokhon
                // submitted chilo na; ekhon hole onno tab submit
                // koreche — overwrite na.
                throw new \DomainException('Already submitted. Wait for Operation Manager review; ask for correction if a change is needed.');
            }
            if ($fresh) {
                $fresh->update($attributes);
                return $fresh;
            }
            return DailyUpdate::query()->create([
                'user_id' => $user->id,
                'work_date' => $workDate,
                ...$attributes,
            ]);
        });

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
            // V120: submit na kora draft er lekha team list e
            // OM dekhbe na — sudhu status. Clone e text muche
            // dao, asol row bodlabe na.
            if ($update && strtolower(trim((string) $update->status)) === 'draft') { // V138 legacy 'Draft' leak
                $update = clone $update;
                $update->forceFill(['plan' => null, 'done' => null,
                    'blockers' => null, 'tomorrow' => null,
                    'review_note' => null]);
            }

            return [
                'user' => $member,
                'update' => $update,
                'status' => $update?->status ?? 'missing',
                'submitted' => (bool) $update?->isSubmitted(),
            ];
        })->sortBy(fn (array $row) => $row['submitted'] ? 0 : 1)->values();
    }

    /** V136: approved leave / leave attendance thakle daily update missing na. */
    protected function onLeaveIds(string $workDate): array
    {
        try {
            $leave = \App\Models\LeaveRequest::query()
                ->whereRaw("LOWER(TRIM(status)) = 'approved'")
                ->whereDate('from_date', '<=', $workDate)
                ->whereDate('to_date', '>=', $workDate)
                ->pluck('user_id');
            $attendance = \App\Models\AttendanceSession::query()
                ->whereRaw("LOWER(TRIM(status)) = 'leave'")
                ->whereDate('work_date', $workDate)
                ->pluck('user_id');

            return $leave->merge($attendance)->unique()->all();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** Staff with no submitted update for the date (draft counts missing). */
    public function missingForDate(?string $workDate = null): Collection
    {
        $workDate ??= $this->workDate();
        $onLeave = $this->onLeaveIds($workDate);

        return $this->teamForDate($workDate)
            ->reject(fn (array $row) => $row['submitted']
                || in_array($row['user']->id, $onLeave, true))
            ->map(fn (array $row) => $row['user'])->values();
    }

    /** Missing list only once the configured cut-off has passed. */
    public function missingToday(): Collection
    {
        return $this->cutoffPassed() ? $this->missingForDate() : collect();
    }

    /**
     * V116: exact missing count — staffUsers() limit(100) er
     * karone 100+ staff hole count cap e atke jeto. $only dile
     * sudhu oi user (0/1), na dile sob active staff.
     */
    public function missingCount(?User $only = null): int
    {
        if (! $this->available() || ! $this->cutoffPassed()) {
            return 0;
        }

        try {
            return User::query()->whereNotNull('role')
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->when($only, fn ($q) => $q->where('id', $only->id))
                ->whereDoesntHave('dailyUpdates', fn ($q) => $q
                    ->whereDate('work_date', $this->workDate())
                    ->whereIn('status', ['submitted', 'approved', 'needs_correction']))
                ->whereNotIn('id', $this->onLeaveIds($this->workDate()))
                ->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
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
        // V138: legacy 'Submitted' review dead-end chilo.
        if (strtolower(trim((string) $update->status)) === 'draft') {
            throw new \DomainException('Wait for the staff member to submit first.');
        }
        // V98: approved update stale page theke needs_correction
        // hoye jeto, ar needs_correction resubmit charai approve
        // hoto. Review sudhu submitted obostha thekei hobe.
        if (strtolower(trim((string) $update->status)) !== 'submitted') {
            throw new \DomainException('This update is already reviewed. Staff must resubmit first.');
        }

        // V111: lock + fresh status (stale review race).
        $update = DB::transaction(function () use ($actor, $update, $decision, $note) {
            $fresh = DailyUpdate::whereKey($update->id)->lockForUpdate()->firstOrFail();
            if (strtolower(trim((string) $fresh->status)) !== 'submitted') {
                throw new \DomainException('This update is already reviewed. Staff must resubmit first.');
            }
            $fresh->update([
                'status' => $decision,
                'reviewed_by' => $actor->id,
                'review_note' => $note,
            ]);
            return $fresh;
        });
        $before = ['status' => 'submitted'];

        Audit::log('daily_update.reviewed', $update, before: $before,
            after: ['status' => $decision], reason: $note, actor: $actor);

        return $update->fresh(['user', 'reviewer']);
    }

    /** V118: team list cap chara asol staff total ("Showing X of Y"). */
    public function staffCount(): int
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

    /** @return array{submitted:int,missing:int,needs_correction:int,approved:int} */
    public function countsToday(): array
    {
        // V118: teamForDate limit(100) theke count hoto —
        // 100+ staff hole submitted/approved/needs_correction
        // cap e atke jeto. SQL aggregate, active staff scope
        // team list er motoi; missing exact missingCount().
        $counts = ['submitted' => 0, 'missing' => $this->missingCount(),
            'needs_correction' => 0, 'approved' => 0];
        if (! $this->available()) {
            return $counts;
        }

        try {
            $row = DailyUpdate::query()
                ->whereDate('work_date', $this->workDate())
                ->whereHas('user', fn ($q) => $q->whereNotNull('role')
                    ->where(fn ($inner) => $inner->where('is_active', true)
                        ->orWhereNull('is_active')))
                ->selectRaw(
                    "SUM(CASE WHEN status IN ('submitted', 'approved', 'needs_correction') THEN 1 ELSE 0 END) AS submitted, "
                    ."SUM(CASE WHEN status = 'needs_correction' THEN 1 ELSE 0 END) AS needs_correction, "
                    ."SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS approved")
                ->first();
            $counts['submitted'] = (int) ($row->submitted ?? 0);
            $counts['needs_correction'] = (int) ($row->needs_correction ?? 0);
            $counts['approved'] = (int) ($row->approved ?? 0);
        } catch (\Throwable $e) {
            report($e);
        }

        return $counts;
    }
}
