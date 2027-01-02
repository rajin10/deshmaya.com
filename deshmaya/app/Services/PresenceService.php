<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserPresence;
use Illuminate\Support\Collection;

/**
 * Presence heartbeat logic (dashboard Step 3, locked 28 Dec 2026).
 *
 * Browser heartbeat every 5 minutes. Online: last heartbeat within
 * 11 minutes (one missed beat tolerated) with recent activity.
 * Idle: heartbeat arriving but no activity for 15+ minutes.
 * Away: manual status / break. Offline: no heartbeat for 15+ minutes.
 * Presence is separate from attendance (check-in/hours, Step 4).
 *
 * Every method is guarded: before the migration runs (or if the table
 * is unavailable) the public site and panels must keep working and
 * presence simply reports "starting".
 */
class PresenceService
{
    public const ONLINE = 'online';
    public const IDLE = 'idle';
    public const AWAY = 'away';
    public const OFFLINE = 'offline';
    public const STARTING = 'starting';

    /**
     * Record a heartbeat. Activity only moves last_activity_at when
     * the browser reports real interaction since the previous beat;
     * no keystroke content or screenshots are ever collected.
     * A manual Away status survives heartbeats until cleared.
     */
    public function touch(User $user, bool $activityRecent, ?string $path = null, ?string $ip = null, ?string $userAgent = null): ?UserPresence
    {
        try {
            $presence = UserPresence::query()->firstOrNew(['user_id' => $user->id]);
            $now = now();

            $presence->last_heartbeat_at = $now;
            if ($activityRecent || ! $presence->last_activity_at) {
                $presence->last_activity_at = $now;
            }
            // V151: legacy ' Away ' exact match e online hoye
            // heartbeat e manual Away muche jeto.
            if (\App\Support\TextGuard::statusKey((string) $presence->status)
                !== self::AWAY) {
                $presence->status = self::ONLINE;
            }
            // V113: sudhu local path rakho; query/fragment e token
            // thakte pare, external URL o store hobe na.
            $cleanPath = $this->cleanLocalPath($path);
            $presence->current_path = $cleanPath ?? $presence->current_path;
            // V128: null ip/user-agent ele ager tai thakbe
            // (current_path er motoi), muche jabe na.
            $presence->ip = $ip ?? $presence->ip;
            $presence->user_agent = $userAgent
                ? mb_substr($userAgent, 0, 255) : $presence->user_agent;
            $this->saveWithRaceRetry($presence);

            $user->setRelation('presence', $presence);

            return $presence;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Set or clear the manual Away status (break). */
    public function setManualStatus(User $user, string $status): ?UserPresence
    {
        try {
            $presence = UserPresence::query()->firstOrNew(['user_id' => $user->id]);
            $now = now();

            $presence->status = $status === self::AWAY ? self::AWAY : self::ONLINE;
            $presence->last_heartbeat_at = $now;
            if ($presence->status === self::ONLINE) {
                $presence->last_activity_at = $now;
            }
            $this->saveWithRaceRetry($presence);

            $user->setRelation('presence', $presence);

            return $presence;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Effective status: online | idle | away | offline | starting. */
    public function statusFor(User $user): string
    {
        try {
            $presence = $user->relationLoaded('presence') ? $user->presence : $user->presence()->first();
        } catch (\Throwable $e) {
            return self::STARTING;
        }

        if (! $presence || ! $presence->last_heartbeat_at) {
            return self::OFFLINE;
        }

        $offlineAfter = (int) config('dashboard.presence.offline_after_minutes', 15);
        $onlineWithin = (int) config('dashboard.presence.online_within_minutes', 11);
        $idleAfter = (int) config('dashboard.presence.idle_after_minutes', 15);

        // V192: future heartbeat (Dhaka time UTC hishebe
        // import, clock skew) sob window pass kore ghontar
        // por ghonta Online dekhato. 1 minute skew tolerance
        // er beshi future mane stale/offline.
        if ($presence->last_heartbeat_at->gt(now()->addMinute())
            || $presence->last_heartbeat_at->lt(now()->subMinutes($offlineAfter))) {
            return self::OFFLINE;
        }

        if (\App\Support\TextGuard::statusKey((string) $presence->status)
            === self::AWAY) {
            return self::AWAY;
        }

        $activityStale = ! $presence->last_activity_at
            || $presence->last_activity_at->gt(now()->addMinute())
            || $presence->last_activity_at->lt(now()->subMinutes($idleAfter));

        // Heartbeat older than the online window but not yet offline,
        // or no recent activity: the person is idle, not gone.
        if ($activityStale || $presence->last_heartbeat_at->lt(now()->subMinutes($onlineWithin))) {
            return self::IDLE;
        }

        return self::ONLINE;
    }

    public function labelFor(string $status): string
    {
        return match ($status) {
            self::ONLINE => 'Online',
            self::IDLE => 'Idle',
            self::AWAY => 'Away',
            self::STARTING => 'Presence starting',
            default => 'Offline',
        };
    }

    public function lastSeenLabel(User $user): string
    {
        try {
            $presence = $user->relationLoaded('presence') ? $user->presence : $user->presence()->first();
        } catch (\Throwable $e) {
            return 'Presence starting';
        }

        if (! $presence || ! $presence->last_heartbeat_at) {
            return 'Never seen';
        }

        // V192: future heartbeat e "Active now" na.
        if ($presence->last_heartbeat_at->gt(now()->addMinute())) {
            return 'Last seen '.$presence->last_heartbeat_at->diffForHumans();
        }
        if ($presence->last_heartbeat_at->gt(now()->subMinute())) {
            return 'Active now';
        }

        return 'Last seen '.$presence->last_heartbeat_at->diffForHumans();
    }

    /**
     * V118: exact online count — team() 200 display cap er
     * baire online thakle Overview count kom dekhato.
     * statusFor er online rule tai SQL e.
     */
    public function onlineCount(): int
    {
        try {
            $onlineWithin = (int) config('dashboard.presence.online_within_minutes', 11);
            $idleAfter = (int) config('dashboard.presence.idle_after_minutes', 15);

            // V122: deactivated staff online count e na.
            // V217: exists-subquery te sqlStatusKey chain
            // SQLite parser overflow diye count 0 hoye jeto
            // — candidate (recent heartbeat) kom, PHP
            // statusKey diyei away bad, exact count thaklo.
            $rows = User::query()
                ->where(fn ($q) => $q->whereNotNull('users.role')->orWhere('users.is_admin', true))
                ->where(fn ($q) => $q->where('users.is_active', true)->orWhereNull('users.is_active'))
                ->join('user_presences', 'user_presences.user_id', '=', 'users.id')
                ->where('user_presences.last_heartbeat_at', '>=', now()->subMinutes($onlineWithin))
                // V192: future heartbeat/activity online na.
                ->where('user_presences.last_heartbeat_at', '<=', now()->addMinute())
                ->where('user_presences.last_activity_at', '>=', now()->subMinutes($idleAfter))
                ->where('user_presences.last_activity_at', '<=', now()->addMinute())
                ->get(['users.id', 'user_presences.status']);

            return $rows
                ->filter(fn ($row) => \App\Support\TextGuard::statusKey($row->status) !== 'away')
                ->unique('id')->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * V189: team() cap-200 er exact total — Overview denominator
     * ar "Showing first 200 of N" notice er jonno. team() er
     * ek-i filter (role/admin + active).
     */
    public function teamTotal(): int
    {
        try {
            return User::query()
                ->where(fn ($q) => $q->whereNotNull('role')
                    ->orWhere('is_admin', true))
                ->where(fn ($q) => $q->where('is_active', true)
                    ->orWhereNull('is_active'))
                ->count();
        } catch (\Throwable $e) {
            try {
                return User::query()->whereNotNull('role')->count();
            } catch (\Throwable $e) {
                return 0;
            }
        }
    }

    /**
     * Staff team with presence, sorted online, idle, away, offline.
     * Each user gets presence_status / presence_label / last_seen_label
     * attributes for the live-team cards.
     *
     * @return Collection<int, User>
     */
    public function team(): Collection
    {
        try {
            // V118: rank (online/idle/away/offline) SQL ei,
            // limit er age — age name order e 200 cap hole
            // online manush-i list er baire theke jeto.
            $onlineWithin = (int) config('dashboard.presence.online_within_minutes', 11);
            $idleAfter = (int) config('dashboard.presence.idle_after_minutes', 15);
            $offlineAfter = (int) config('dashboard.presence.offline_after_minutes', 15);
            $users = User::query()
                ->where(fn ($q) => $q->whereNotNull('users.role')->orWhere('users.is_admin', true))
                // V122: deactivated staff team list eo na.
                ->where(fn ($q) => $q->where('users.is_active', true)->orWhereNull('users.is_active'))
                ->leftJoin('user_presences', 'user_presences.user_id', '=', 'users.id')
                // V217: status key ekbar-i derived table e —
                // CASE e 3 copy sqlStatusKey chain SQLite
                // parser overflow diye fallback name-order e
                // portho, online manush cap er baire jeto.
                ->leftJoinSub(
                    UserPresence::query()->select('user_id')
                        ->selectRaw(\App\Support\TextGuard::sqlStatusKey('status')
                            .' AS status_key'),
                    'presence_keys', 'presence_keys.user_id', '=', 'users.id')
                ->with('presence')
                // V192: future heartbeat rank eo online/idle na
                // (cap-200 selection e asol online ke sorato).
                ->orderByRaw(
                    "CASE WHEN user_presences.last_heartbeat_at >= ? "
                    ."AND user_presences.last_heartbeat_at <= ? "
                    ."AND user_presences.last_activity_at >= ? "
                    ."AND user_presences.last_activity_at <= ? "
                    ."AND (user_presences.status IS NULL OR presence_keys.status_key != 'away') THEN 0 "
                    ."WHEN user_presences.last_heartbeat_at >= ? "
                    ."AND user_presences.last_heartbeat_at <= ? "
                    ."AND (user_presences.status IS NULL OR presence_keys.status_key != 'away') THEN 1 "
                    ."WHEN user_presences.last_heartbeat_at >= ? "
                    ."AND user_presences.last_heartbeat_at <= ? "
                    ."AND presence_keys.status_key = 'away' THEN 2 ELSE 3 END",
                    [now()->subMinutes($onlineWithin), now()->addMinute(),
                        now()->subMinutes($idleAfter), now()->addMinute(),
                        now()->subMinutes($offlineAfter), now()->addMinute(),
                        now()->subMinutes($offlineAfter), now()->addMinute()])
                ->orderByDesc('user_presences.last_heartbeat_at')
                ->orderBy('users.name')
                ->limit(200) // V115: team count/picker 50 cap
                ->get(['users.id', 'users.name', 'users.role', 'users.designation', 'users.photo_path', 'users.is_active', 'users.is_admin']);
        } catch (\Throwable $e) {
            // Pre-migration database: basic fields, presence "starting".
            try {
                $users = User::query()->whereNotNull('role')->orderBy('name')->limit(200)->get(['id', 'name', 'role']);
            } catch (\Throwable $e) {
                return collect();
            }
        }

        $rank = [self::ONLINE => 0, self::IDLE => 1, self::AWAY => 2, self::OFFLINE => 3, self::STARTING => 4];

        return $users
            ->each(function (User $member): void {
                $status = $this->statusFor($member);
                $member->setAttribute('presence_status', $status);
                $member->setAttribute('presence_label', $this->labelFor($status));
                $member->setAttribute('last_seen_label', $this->lastSeenLabel($member));
            })
            ->sortBy(fn (User $member): array => [$rank[$member->presence_status] ?? 4, mb_strtolower((string) $member->name)])
            ->values();
    }

    /** Local path only, no query/fragment (V113). */
    protected function cleanLocalPath(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        $path = trim($path);
        if (! str_starts_with($path, '/') || str_starts_with($path, '//')
            || preg_match('/[\x00-\x1F\x7F]/', $path) || str_contains($path, '\\')) {
            return null;
        }
        $path = explode('#', explode('?', $path, 2)[0], 2)[0];

        return mb_substr($path, 0, 255) ?: null;
    }

    /**
     * Two tabs first heartbeat eksathe ele unique(user_id) race e
     * ekta fail hoto; ekbar fresh row niye retry (V113).
     */
    protected function saveWithRaceRetry(UserPresence $presence): void
    {
        try {
            $presence->save();
        } catch (\Illuminate\Database\QueryException $e) {
            if ($presence->exists) {
                throw $e;
            }
            $fresh = UserPresence::query()->where('user_id', $presence->user_id)->first();
            if (! $fresh) {
                throw $e;
            }
            $fresh->forceFill(array_filter($presence->only([
                'status', 'last_heartbeat_at', 'last_activity_at',
                'current_path', 'ip', 'user_agent',
            ]), fn ($v) => $v !== null))->save();
            $presence->forceFill($fresh->only([
                'id', 'status', 'last_heartbeat_at', 'last_activity_at',
                'current_path', 'ip', 'user_agent',
            ]));
            $presence->exists = true;
        }
    }
}
