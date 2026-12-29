<?php

namespace App\Services;

use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance: check-in/out, breaks, hours (dashboard Step 4).
 *
 * Presence (heartbeat, Step 3) is NOT attendance. Shift/off/late rules
 * come from config/dashboard.php 'attendance' — defaults only, not yet
 * locked by Fahad; never hardcode them here.
 *
 * Guarded like PresenceService: before the migration runs, reads return
 * empty/null and writes return null instead of breaking panels.
 * Timestamps are stored in app time (UTC); work_date, shift and late
 * calculations are done in the configured timezone (Asia/Dhaka).
 */
class AttendanceService
{
    public function timezone(): string
    {
        return (string) config('dashboard.attendance.timezone', 'Asia/Dhaka');
    }

    public function available(): bool
    {
        try {
            return Schema::hasTable('attendance_sessions')
                && Schema::hasTable('attendance_breaks');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Current moment in the attendance timezone. */
    public function localNow(): Carbon
    {
        return now($this->timezone());
    }

    public function workDate(?Carbon $at = null): string
    {
        return ($at ? $at->copy()->setTimezone($this->timezone()) : $this->localNow())
            ->toDateString();
    }

    public function isWeeklyOff(?Carbon $at = null): bool
    {
        $day = ($at ? $at->copy()->setTimezone($this->timezone()) : $this->localNow())
            ->format('l');

        return in_array($day, (array) config('dashboard.attendance.weekly_off', []), true);
    }

    public function todayFor(User $user): ?AttendanceSession
    {
        if (! $this->available()) {
            return null;
        }

        try {
            return AttendanceSession::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $this->workDate())
                ->with('breaks')
                ->first();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Check in for today. Idempotent: a second check-in returns the
     * existing session unchanged. Instant presence touch included.
     */
    public function checkIn(User $user, ?string $note = null): ?AttendanceSession
    {
        if (! $this->available()) {
            return null;
        }

        try {
            $existing = $this->todayFor($user);
            if ($existing?->check_in_at) {
                return $existing;
            }

            $now = now();
            $late = $this->lateMinutes($now);

            // Same date-cast/sqlite trap as DailyUpdateService: an
            // updateOrCreate equality lookup on work_date 'Y-m-d' misses
            // a row stored as 'Y-m-d 00:00:00' (e.g. an approved-leave
            // row) and the insert violates unique(user_id, work_date).
            $attributes = [
                'check_in_at' => $now,
                'status' => $late > 0 ? AttendanceSession::LATE : AttendanceSession::PRESENT,
                'late_minutes' => $late,
                'note' => $note ?: ($existing?->note),
            ];

            if ($existing) {
                $existing->update($attributes);
                $session = $existing;
            } else {
                $session = AttendanceSession::query()->create([
                    'user_id' => $user->id,
                    'work_date' => $this->workDate(),
                    ...$attributes,
                ]);
            }

            $this->touchPresence($user, PresenceService::ONLINE);
            Audit::log('attendance.checked_in', $session, after: $this->snapshot($session), actor: $user);

            return $session->load('breaks');
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * V102: moddho-rater pore check-out/end-break ajker session
     * khujto, gotokal er open session khola thakto. Aj check-in
     * na thakle latest open session (gotokal theke) nao.
     */
    protected function openSessionFor(User $user): ?AttendanceSession
    {
        $today = $this->todayFor($user);
        if ($today?->check_in_at || ! $this->available()) {
            return $today;
        }

        try {
            $open = AttendanceSession::query()
                ->where('user_id', $user->id)
                ->whereNotNull('check_in_at')
                ->whereNull('check_out_at')
                ->whereDate('work_date', '>=',
                    $this->localNow()->subDay()->toDateString())
                ->with('breaks')
                ->orderByDesc('work_date')->orderByDesc('id')
                ->first();

            return $open ?: $today;
        } catch (\Throwable $e) {
            report($e);

            return $today;
        }
    }

    /** Check out: closes any open break, finalises worked/overtime. */
    public function checkOut(User $user): ?AttendanceSession
    {
        $session = $this->openSessionFor($user);
        if (! $session?->check_in_at) {
            return $session;
        }
        if ($session->check_out_at) {
            return $session; // idempotent
        }

        try {
            $this->closeOpenBreak($session, now());
            $session->check_out_at = now();
            $this->recalculate($session);
            $session->save();

            $this->touchPresence($user, PresenceService::AWAY);
            Audit::log('attendance.checked_out', $session, after: $this->snapshot($session), actor: $user);

            return $session->load('breaks');
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function startBreak(User $user): ?AttendanceSession
    {
        $session = $this->todayFor($user);
        if (! $session?->isCheckedIn() || $session->openBreak()) {
            return $session;
        }

        try {
            AttendanceBreak::create([
                'attendance_session_id' => $session->id,
                'started_at' => now(),
            ]);
            $this->touchPresence($user, PresenceService::AWAY);
            Audit::log('attendance.break_started', $session, actor: $user);

            return $session->load('breaks');
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function endBreak(User $user): ?AttendanceSession
    {
        $session = $this->openSessionFor($user);
        if (! $session?->isCheckedIn()) {
            return $session;
        }

        try {
            if ($this->closeOpenBreak($session, now())) {
                $this->recalculate($session);
                $session->save();
                $this->touchPresence($user, PresenceService::ONLINE);
                Audit::log('attendance.break_ended', $session, after: $this->snapshot($session), actor: $user);
            }

            return $session->load('breaks');
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * OM correction with mandatory reason + audit. Whitelisted fields:
     * check_in_at, check_out_at, status, note.
     *
     * @param  array<string, mixed>  $changes
     */
    public function correct(AttendanceSession $session, User $actor, array $changes, string $reason): ?AttendanceSession
    {
        if (trim($reason) === '') {
            return null;
        }

        try {
            $before = $this->snapshot($session);

            foreach (['check_in_at', 'check_out_at', 'status', 'note'] as $field) {
                if (array_key_exists($field, $changes)) {
                    $value = $changes[$field];
                    // Datetime casts store wall-clock in app timezone; a
                    // Dhaka Carbon must be converted, not copied as-is,
                    // or 09:05 Dhaka would be read back as 15:05 Dhaka.
                    if ($value instanceof \DateTimeInterface) {
                        $value = Carbon::instance(\DateTime::createFromInterface($value))
                            ->setTimezone(config('app.timezone', 'UTC'));
                    }
                    $session->{$field} = $value;
                }
            }

            // V93: sudhu ekta time bodlale onno existing time er sathe
            // ulta hote parto (out age, in pore) — worked 0 holeo
            // shift-end theke overtime jog hoto. Merged time check.
            if ($session->check_in_at && $session->check_out_at
                && $session->check_out_at->lte($session->check_in_at)) {
                return null;
            }

            $session->corrected_by = $actor->id;
            $session->correction_reason = $reason;

            if ($session->check_in_at) {
                $session->late_minutes = $this->lateMinutes($session->check_in_at);
                if (! array_key_exists('status', $changes)
                    && in_array($session->status, [AttendanceSession::PRESENT, AttendanceSession::LATE], true)) {
                    $session->status = $session->late_minutes > 0
                        ? AttendanceSession::LATE : AttendanceSession::PRESENT;
                }
            }

            $this->recalculate($session);
            $session->save();

            Audit::log('attendance.corrected', $session,
                before: $before, after: $this->snapshot($session),
                reason: $reason, actor: $actor);

            return $session->load('breaks');
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Totals for a person over a date range (inclusive, work_date).
     *
     * @return array{worked_minutes:int,break_minutes:int,overtime_minutes:int,late_days:int,present_days:int,leave_days:int}
     */
    public function hoursFor(User $user, string $from, string $to): array
    {
        $totals = [
            'worked_minutes' => 0, 'break_minutes' => 0, 'overtime_minutes' => 0,
            'late_days' => 0, 'present_days' => 0, 'leave_days' => 0,
        ];

        if (! $this->available()) {
            return $totals;
        }

        try {
            $sessions = AttendanceSession::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', '>=', $from)
                ->whereDate('work_date', '<=', $to)
                ->get();

            foreach ($sessions as $session) {
                $totals['worked_minutes'] += (int) $session->worked_minutes;
                $totals['break_minutes'] += (int) $session->break_minutes;
                $totals['overtime_minutes'] += (int) $session->overtime_minutes;
                if ($session->status === AttendanceSession::LATE) {
                    $totals['late_days']++;
                }
                if (in_array($session->status, [AttendanceSession::PRESENT, AttendanceSession::LATE, AttendanceSession::HALF_DAY], true)) {
                    $totals['present_days']++;
                }
                if ($session->status === AttendanceSession::LEAVE) {
                    $totals['leave_days']++;
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $totals;
    }

    /**
     * Staff team with today's attendance attached as attributes:
     * attendance_status, check_in_label, hours_today_label,
     * late_minutes, on_break, checked_in.
     *
     * @return Collection<int, User>
     */
    public function teamToday(): Collection
    {
        try {
            $users = User::query()
                ->whereNotNull('role')
                ->orderBy('name')
                ->limit(50)
                ->get(['id', 'name', 'role', 'designation', 'photo_path', 'is_active']);
        } catch (\Throwable $e) {
            try {
                $users = User::query()->whereNotNull('role')->orderBy('name')->limit(50)->get(['id', 'name', 'role']);
            } catch (\Throwable $e) {
                return collect();
            }
        }

        $sessions = collect();
        if ($this->available()) {
            try {
                $sessions = AttendanceSession::query()
                    ->whereDate('work_date', $this->workDate())
                    ->with('breaks')
                    ->get()
                    ->keyBy('user_id');
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $users->each(function (User $member) use ($sessions): void {
            $session = $sessions->get($member->id);
            $member->setAttribute('attendance_session', $session);
            $member->setAttribute('attendance_status', $session?->status);
            $member->setAttribute('checked_in', (bool) $session?->isCheckedIn());
            $member->setAttribute('on_break', (bool) $session?->openBreak());
            $member->setAttribute('late_minutes', (int) ($session?->late_minutes ?? 0));
            $member->setAttribute('check_in_label', $session?->check_in_at
                ? 'In '.$session->check_in_at->copy()->setTimezone($this->timezone())->format('g:i A')
                : 'Not checked in');
            $member->setAttribute('hours_today_label',
                AttendanceSession::hoursLabel($this->liveWorkedMinutes($session)));
        });
    }

    /**
     * Real attention count: active staff with no check-in today once
     * shift start + grace has passed (0 on weekly off / before shift).
     */
    public function missingCheckInCount(): int
    {
        if (! $this->available() || $this->isWeeklyOff()) {
            return 0;
        }

        $deadline = $this->shiftMoment('shift_start')
            ->addMinutes((int) config('dashboard.attendance.late_grace_minutes', 15));

        if ($this->localNow()->lt($deadline)) {
            return 0;
        }

        return $this->teamToday()
            ->filter(fn (User $member): bool => $member->is_active !== false
                && ! $member->attendance_session?->check_in_at
                && $member->attendance_status !== AttendanceSession::LEAVE)
            ->count();
    }

    /** Minutes worked so far today (live, before check-out). */
    public function liveWorkedMinutes(?AttendanceSession $session): int
    {
        if (! $session?->check_in_at) {
            return 0;
        }

        if ($session->check_out_at) {
            return (int) $session->worked_minutes;
        }

        $break = (int) $session->breaks->sum(function (AttendanceBreak $break): int {
            $end = $break->ended_at ?? now();

            return max(0, (int) $break->started_at->diffInMinutes($end));
        });

        return max(0, (int) $session->check_in_at->diffInMinutes(now()) - $break);
    }

    /** Late minutes past shift start; 0 inside the grace window. */
    public function lateMinutes(Carbon $checkInAt): int
    {
        $local = $checkInAt->copy()->setTimezone($this->timezone());
        $shiftStart = Carbon::parse(
            $local->toDateString().' '.config('dashboard.attendance.shift_start', '09:00'),
            $this->timezone()
        );
        $grace = (int) config('dashboard.attendance.late_grace_minutes', 15);

        if ($local->lte($shiftStart->copy()->addMinutes($grace))) {
            return 0;
        }

        return (int) $shiftStart->diffInMinutes($local);
    }

    protected function shiftMoment(string $key): Carbon
    {
        return Carbon::parse(
            $this->localNow()->toDateString().' '.config("dashboard.attendance.{$key}", '09:00'),
            $this->timezone()
        );
    }

    protected function closeOpenBreak(AttendanceSession $session, Carbon $at): bool
    {
        $open = $session->openBreak();
        if (! $open) {
            return false;
        }

        $open->ended_at = $at;
        $open->minutes = max(0, (int) $open->started_at->diffInMinutes($at));
        $open->save();
        $session->load('breaks');

        return true;
    }

    /**
     * worked = check-out − check-in − breaks.
     * overtime = beyond standard minutes OR past shift end (greater).
     */
    protected function recalculate(AttendanceSession $session): void
    {
        $breakMinutes = (int) $session->breaks()->sum('minutes');
        $session->break_minutes = $breakMinutes;

        if (! $session->check_in_at || ! $session->check_out_at) {
            $session->worked_minutes = $this->liveWorkedMinutes($session);
            $session->overtime_minutes = 0;

            return;
        }

        // V93: ulta time (out <= in) hole overtime o 0, shift-end
        // theke jog hobe na.
        if ($session->check_out_at->lte($session->check_in_at)) {
            $session->worked_minutes = 0;
            $session->overtime_minutes = 0;

            return;
        }

        $worked = max(0, (int) $session->check_in_at->diffInMinutes($session->check_out_at) - $breakMinutes);
        $session->worked_minutes = $worked;

        $standard = (int) config('dashboard.attendance.standard_minutes', 480);
        $localOut = $session->check_out_at->copy()->setTimezone($this->timezone());
        $shiftEnd = Carbon::parse(
            $localOut->toDateString().' '.config('dashboard.attendance.shift_end', '18:00'),
            $this->timezone()
        );
        $pastShiftEnd = $localOut->gt($shiftEnd) ? (int) $shiftEnd->diffInMinutes($localOut) : 0;

        $session->overtime_minutes = max(0, $worked - $standard, $pastShiftEnd);
    }

    protected function touchPresence(User $user, string $status): void
    {
        try {
            $presence = app(PresenceService::class);
            if ($status === PresenceService::AWAY) {
                $presence->setManualStatus($user, PresenceService::AWAY);
            } else {
                $presence->setManualStatus($user, PresenceService::ONLINE);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @return array<string, mixed> */
    protected function snapshot(AttendanceSession $session): array
    {
        return [
            'work_date' => $session->work_date?->toDateString(),
            'check_in_at' => $session->check_in_at?->toIso8601String(),
            'check_out_at' => $session->check_out_at?->toIso8601String(),
            'status' => $session->status,
            'late_minutes' => (int) $session->late_minutes,
            'worked_minutes' => (int) $session->worked_minutes,
            'break_minutes' => (int) $session->break_minutes,
            'overtime_minutes' => (int) $session->overtime_minutes,
        ];
    }
}
