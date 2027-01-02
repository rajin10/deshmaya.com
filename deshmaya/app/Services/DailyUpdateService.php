<?php

namespace App\Services;

use App\Enums\StaffRole;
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


    /**
     * V149: admin (role null/Viewer/invalid holeo) submit korte
     * pare, kintu team/count scope e chilo na — update invisible
     * + unreviewable hoto. Ek-i scope sob jaygay: valid
     * non-Viewer role OR admin, active thakle.
     */
    private function staffScope($query)
    {
        $roles = array_filter(StaffRole::cases(),
            fn (StaffRole $r) => $r !== StaffRole::Viewer);

        // V190: legacy-role staff o missing/count e.
        return $query
            ->where(fn ($q) => $q
                ->where(fn ($staff) => $staff->withNormalizedRoles($roles))
                ->orWhere('is_admin', true))
            ->where(fn ($q) => $q->where('is_active', true)
                ->orWhereNull('is_active'));
    }

    /** Active staff who owe a daily update. */
    public function staffUsers(): Collection
    {
        try {
            // V142: invalid role/Viewer daily update dite pare na,
            // tobu missing list e asto.
            return User::query()->tap(fn ($q) => $this->staffScope($q))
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
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                    ->whereBetween('completed_at', [$dayStart->copy()->utc(), $dayEnd->copy()->utc()])
                    ->orderBy('completed_at')->limit(50)->get();
                $open = Task::query()->where('assigned_to', $user->id)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status').' IN ('.implode(',', array_fill(0, count(Task::OPEN_STATUSES), '?')).')', Task::OPEN_STATUSES)
                    ->orderByRaw('due_at IS NULL, due_at ASC')->limit(50)->get();
                // V122: blocked/tomorrow alada query — 50-cap
                // open list theke filter korle sesher diker
                // blocked kaj chupchap hariye jeto.
                $blocked = Task::query()->where('assigned_to', $user->id)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'blocked'")
                    ->orderByRaw('due_at IS NULL, due_at ASC')->limit(50)->get();
                $tomorrowStart = $dayStart->copy()->addDay();
                $tomorrow = Task::query()->where('assigned_to', $user->id)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status').' IN ('.implode(',', array_fill(0, count(Task::OPEN_STATUSES), '?')).')', Task::OPEN_STATUSES)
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
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                    ->whereBetween('completed_at', [$dayStart->copy()->utc(), $dayEnd->copy()->utc()])
                    ->count();
                $openTotal = Task::query()->where('assigned_to', $user->id)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status').' IN ('.implode(',', array_fill(0, count(Task::OPEN_STATUSES), '?')).')', Task::OPEN_STATUSES)->count();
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
        // V144: deactivated sobai (admin shoho) ar Viewer
        // (admin chara) write parbe na — panel guard er motoi.
        if ($user->is_active === false) {
            throw new \DomainException('Your account is inactive. Ask OM.');
        }
        if ($user->staffRole() === StaffRole::Viewer && ! $user->is_admin) {
            throw new \DomainException('Viewer account is read-only.');
        }
        // V137: role sorano user daily update dite parbe na
        // (admin role charao parbe).
        if ($user->staffRole() === null && ! $user->is_admin) {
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
        $existing = DailyUpdate::query()->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)->first();

        // V105: form sudhu ajker — direct POST e purono date e
        // update banano / history rewrite kora jeto.
        // V179: ekmatro exception — OM purono row e correction
        // dile staff oi row resubmit korte parbe, na hole
        // correction dead-end (review o hobe na, edit o na).
        // V193: correction draft save kore date par holeo
        // resubmit cholbe (reviewed draft = correction cholche).
        $existingKey = \App\Support\TextGuard::statusKey(
            (string) $existing?->status);
        if ($workDate < $this->workDate()
            && $existingKey !== 'needs_correction'
            && ! ($existingKey === 'draft'
                && $existing?->reviewed_by !== null)) {
            throw new \DomainException('Daily update is for today only. Past days cannot be changed.');
        }

        // V138: legacy 'Approved'/'Submitted' casing guard
        // bypass kore history rewrite hoto — normalize.
        $existingStatus = \App\Support\TextGuard::statusKey((string) $existing?->status);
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

        $staff = $this->staffUsers();
        // V195: submit er pore author deactivated/Viewer
        // hole ajker row team list theke hariye jeto —
        // submitted/needs_correction row merge kore dao.
        $extra = $updates->reject(fn ($u) => $staff->contains('id', $u->user_id))
            ->filter(fn ($u) => in_array(
                \App\Support\TextGuard::statusKey((string) $u->status),
                ['submitted', 'needs_correction'], true))
            ->map(fn ($u) => $u->user)->filter();
        $staff = $staff->concat($extra)->unique('id')->values();

        return $staff->map(function (User $member) use ($updates): array {
            $update = $updates->get($member->id);
            // V120: submit na kora draft er lekha team list e
            // OM dekhbe na — sudhu status. Clone e text muche
            // dao, asol row bodlabe na.
            if ($update && \App\Support\TextGuard::statusKey((string) $update->status) === 'draft') { // V138 legacy 'Draft' leak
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
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                ->whereDate('from_date', '<=', $workDate)
                ->whereDate('to_date', '>=', $workDate)
                ->pluck('user_id');
            $attendance = \App\Models\AttendanceSession::query()
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'leave'")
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
            return $this->missingQuery($only)->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * V219: missing list o cap chara — staffUsers() limit(100)
     * naam order e cap er bairer manush count e asto kintu
     * Action Centre card asto na, mark-read o hoto na.
     */
    public function missingUsers(?User $only = null): Collection
    {
        if (! $this->available() || ! $this->cutoffPassed()) {
            return collect();
        }

        try {
            return $this->missingQuery($only)
                ->orderBy('name')
                ->get(['id', 'name', 'designation', 'role',
                    'is_active', 'is_admin']);
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    private function missingQuery(?User $only)
    {
        return User::query()->tap(fn ($q) => $this->staffScope($q))
            ->when($only, fn ($q) => $q->where('id', $only->id))
            ->whereDoesntHave('dailyUpdates', fn ($q) => $q
                ->whereDate('work_date', $this->workDate())
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted','approved','needs_correction')"))
            ->whereNotIn('id', $this->onLeaveIds($this->workDate()));
    }

    /** V173: review form er content stamp — correction er
     *  pore resubmit hole purono page er approve na-dekha
     *  lekha approve kore dito (QA expected_submitted_at
     *  er motoi, content hash shoho same-second o dhore). */
    public static function contentStamp(DailyUpdate $update): string
    {
        return hash('sha256', implode('|', [
            $update->submitted_at?->toDateTimeString() ?? '',
            (string) $update->plan, (string) $update->done,
            (string) $update->blockers, (string) $update->tomorrow,
        ]));
    }

    /** OM review: approved, or needs correction with a required note. */
    public function review(User $actor, DailyUpdate $update, string $decision, ?string $note = null, ?string $expectedStamp = null): DailyUpdate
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
        if (\App\Support\TextGuard::statusKey((string) $update->status) === 'draft') {
            throw new \DomainException('Wait for the staff member to submit first.');
        }
        // V98: approved update stale page theke needs_correction
        // hoye jeto, ar needs_correction resubmit charai approve
        // hoto. Review sudhu submitted obostha thekei hobe.
        // V194: author chole gele (inactive/Viewer/role nai)
        // resubmit sombhob na — OM needs_correction row
        // close korte parbe, na hole chirodin atke thakto.
        $authorCanResubmit = function (DailyUpdate $row): bool {
            $author = User::withTrashed()->find($row->user_id);
            return $author && ! $author->trashed()
                && $author->is_active !== false
                && ($author->is_admin
                    || ($author->staffRole() !== null
                        && $author->staffRole() !== StaffRole::Viewer));
        };
        $reviewable = function (DailyUpdate $row) use ($authorCanResubmit): bool {
            $status = \App\Support\TextGuard::statusKey((string) $row->status);
            return $status === 'submitted'
                || ($status === 'needs_correction'
                    && ! $authorCanResubmit($row));
        };
        if (! $reviewable($update)) {
            throw new \DomainException('This update is already reviewed. Staff must resubmit first.');
        }

        // V111: lock + fresh status (stale review race).
        $update = DB::transaction(function () use ($actor, $update, $decision, $note, $expectedStamp, $reviewable) {
            $fresh = DailyUpdate::whereKey($update->id)->lockForUpdate()->firstOrFail();
            if (! $reviewable($fresh)) {
                throw new \DomainException('This update is already reviewed. Staff must resubmit first.');
            }
            // V173: stamp pathale milte hobe — na pathale
            // purono API caller ager motoi.
            if ($expectedStamp !== null
                && ! hash_equals(self::contentStamp($fresh), $expectedStamp)) {
                throw new \DomainException(
                    'Update changed since you opened it. Refresh and check the new text first.');
            }
            // V158: nijer update nije review na — kintu onno
            // active admin/OM thaklei sudhu. Actor ekmatro
            // approver hole allow (deadlock na).
            if ((int) $fresh->user_id === (int) $actor->id) {
                $otherApprover = User::query()
                    ->where('id', '!=', $actor->id)
                    ->where(fn ($q) => $q->where('is_active', true)
                        ->orWhereNull('is_active'))
                    ->where(fn ($q) => $q->where('is_admin', true)
                        // V190: legacy-role OM o approver.
                        ->orWhere(fn ($om) => $om->withNormalizedRoles(
                            [StaffRole::OperationManager])))
                    ->exists();
                if ($otherApprover) {
                    throw new \DomainException(
                        'You cannot review your own daily update. Another Operation Manager or admin must review it.');
                }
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
            return User::query()->tap(fn ($q) => $this->staffScope($q))
                ->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** V179: ager diner submitted, review baki — midnight
     *  par hole team-today list theke hariye jeto, OM review
     *  korte parto na. Purono age, cap 50 + total. */
    public function pendingOlder(int $limit = 50): Collection
    {
        if (! $this->available()) {
            return collect();
        }
        try {
            // V194: submit er pore author deactivated/Viewer
            // hole row hariye jeto — submitted row scope
            // charai dekhabe, OM review korte parbe.
            return DailyUpdate::query()
                ->whereDate('work_date', '<', $this->workDate())
                // V195: purono needs_correction o pending —
                // author resubmit na parle OM close korbe.
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted','needs_correction')")
                ->with(['user', 'reviewer'])
                ->orderBy('work_date')->orderBy('id')
                ->limit($limit)->get();
        } catch (\Throwable $e) {
            report($e);
            return collect();
        }
    }

    public function pendingOlderTotal(): int
    {
        if (! $this->available()) {
            return 0;
        }
        try {
            return DailyUpdate::query()
                ->whereDate('work_date', '<', $this->workDate())
                // V195: purono needs_correction o pending —
                // author resubmit na parle OM close korbe.
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted','needs_correction')")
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
                ->selectRaw(
                    "SUM(CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted', 'approved', 'needs_correction') THEN 1 ELSE 0 END) AS submitted, "
                    ."SUM(CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'needs_correction' THEN 1 ELSE 0 END) AS needs_correction, "
                    ."SUM(CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'approved' THEN 1 ELSE 0 END) AS approved")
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
