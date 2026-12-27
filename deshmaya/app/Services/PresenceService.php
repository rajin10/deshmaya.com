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
            if ($presence->status !== self::AWAY) {
                $presence->status = self::ONLINE;
            }
            $presence->current_path = $path ? mb_substr($path, 0, 2048) : $presence->current_path;
            $presence->ip = $ip;
            $presence->user_agent = $userAgent ? mb_substr($userAgent, 0, 255) : null;
            $presence->save();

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
            $presence->save();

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

        if ($presence->last_heartbeat_at->lt(now()->subMinutes($offlineAfter))) {
            return self::OFFLINE;
        }

        if ($presence->status === self::AWAY) {
            return self::AWAY;
        }

        $activityStale = ! $presence->last_activity_at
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

        if ($presence->last_heartbeat_at->gt(now()->subMinute())) {
            return 'Active now';
        }

        return 'Last seen '.$presence->last_heartbeat_at->diffForHumans();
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
            $users = User::query()
                ->whereNotNull('role')
                ->with('presence')
                ->orderBy('name')
                ->limit(50)
                ->get(['id', 'name', 'role', 'designation', 'photo_path', 'is_active']);
        } catch (\Throwable $e) {
            // Pre-migration database: basic fields, presence "starting".
            try {
                $users = User::query()->whereNotNull('role')->orderBy('name')->limit(50)->get(['id', 'name', 'role']);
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
}
