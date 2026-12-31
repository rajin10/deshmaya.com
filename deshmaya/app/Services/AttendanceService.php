<?php

namespace App\Services;

use App\Models\AttendanceBreak;
use App\Models\AttendanceInterval;
use App\Models\AttendanceSession;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
                && Schema::hasTable('attendance_breaks')
                && Schema::hasTable('attendance_intervals');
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
                ->with(['breaks', 'intervals'])
                ->first();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Start a new work interval, or return the already-open interval. */
    public function checkIn(User $user, ?string $note = null): ?AttendanceSession
    {
        if (! $this->available()) {
            return null;
        }

        $open = $this->openSessionFor($user);
        if ($open?->isCheckedIn()
            && $open->work_date?->toDateString() !== $this->workDate()) {
            return $open;
        }

        $started = false;
        try {
            $session = DB::transaction(function () use ($user, $note, &$started): AttendanceSession {
                $session = AttendanceSession::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', $this->workDate())
                    ->with(['breaks', 'intervals'])
                    ->lockForUpdate()
                    ->first();

                if (! $session) {
                    $session = AttendanceSession::query()->create([
                        'user_id' => $user->id,
                        'work_date' => $this->workDate(),
                        'status' => AttendanceSession::PRESENT,
                    ])->load(['breaks', 'intervals']);
                }

                if (strtolower(trim((string) $session->status)) === AttendanceSession::LEAVE
                    && ! $session->check_in_at) {
                    return $session;
                }

                $this->ensureIntervalHistory($session);
                $openInterval = $session->intervals
                    ->first(fn (AttendanceInterval $interval): bool => $interval->check_out_at === null);
                if ($openInterval) {
                    $session->check_out_at = null;
                    $session->save();

                    return $session->load(['breaks', 'intervals']);
                }

                $now = now();
                if (! $session->check_in_at) {
                    $late = $this->lateMinutes($now);
                    $session->check_in_at = $now;
                    $session->status = $late > 0
                        ? AttendanceSession::LATE : AttendanceSession::PRESENT;
                    $session->late_minutes = $late;
                }

                $session->check_out_at = null;
                $session->note = $note ?: $session->note;
                $session->save();
                $session->intervals()->create([
                    'check_in_at' => $now,
                    'worked_minutes' => 0,
                ]);
                $session->load(['breaks', 'intervals']);
                $this->recalculate($session);
                $session->save();
                $started = true;

                return $session;
            });

            if ($started) {
                $this->touchPresence($user, PresenceService::ONLINE);
                Audit::log('attendance.checked_in', $session,
                    after: $this->snapshot($session), actor: $user);
            }

            return $session;
        } catch (\Throwable $e) {
            // Concurrent first check-ins can race on the daily unique key.
            $again = $this->todayFor($user);
            if ($again?->isCheckedIn()) {
                return $again;
            }
            report($e);

            return null;
        }
    }

    /**
     * V102: moddho-rater pore check-out/end-break ajker session
     * khujto, gotokal er open session khola thakto. Latest open
     * session (shesh 7 din) nao; khola na thakle ajker row.
     * Page o eta use kore, tai after-midnight UI te ager din er
     * Check-out / End break dekhay.
     */
    public function openSessionFor(User $user): ?AttendanceSession
    {
        $today = $this->todayFor($user);
        if (! $this->available()) {
            return $today;
        }

        try {
            $open = AttendanceSession::query()
                ->where('user_id', $user->id)
                ->whereNotNull('check_in_at')
                ->whereNull('check_out_at')
                ->whereDate('work_date', '>=',
                    $this->localNow()->subDays(7)->toDateString())
                ->with(['breaks', 'intervals'])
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
            $checkedOut = false;
            $session = DB::transaction(function () use ($session, &$checkedOut) {
                $fresh = AttendanceSession::whereKey($session->id)
                    ->with(['breaks', 'intervals'])->lockForUpdate()->first();
                if (! $fresh?->check_in_at || $fresh->check_out_at) {
                    return $fresh ?: $session;
                }
                $this->ensureIntervalHistory($fresh);
                $interval = $fresh->intervals
                    ->filter(fn (AttendanceInterval $item): bool => $item->check_out_at === null)
                    ->last();
                if (! $interval) {
                    return $fresh;
                }
                $checkedOutAt = now();
                $this->closeOpenBreak($fresh, $checkedOutAt);
                $interval->check_out_at = $checkedOutAt;
                $interval->worked_minutes = $this->intervalWorkedMinutes(
                    $fresh, $interval, $checkedOutAt);
                $interval->save();
                $fresh->check_out_at = $checkedOutAt;
                $fresh->load(['breaks', 'intervals']);
                $this->recalculate($fresh);
                $fresh->save();
                $checkedOut = true;

                return $fresh;
            });
            if ($checkedOut) {
                $this->touchPresence($user, PresenceService::AWAY);
                Audit::log('attendance.checked_out', $session, after: $this->snapshot($session), actor: $user);
            }

            return $session->load(['breaks', 'intervals']);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function startBreak(User $user): ?AttendanceSession
    {
        // V106: moddho-rater por break start ajker session khujto
        // (check-out/end-break V102 te open session ney, eta
        // baki chilo) — night shift e "Check in first" asto.
        $session = $this->openSessionFor($user);
        if (! $session?->isCheckedIn() || $session->openBreak()) {
            return $session;
        }

        try {
            // V111: concurrent start-break e duita open break
            // banto. Session lock kore vitore abar check.
            $created = DB::transaction(function () use ($session) {
                // V131: lock er fresh row na dekhe break banto —
                // check-out race e bondho/stale session eo break.
                $fresh = AttendanceSession::whereKey($session->id)->lockForUpdate()->first();
                if (! $fresh?->isCheckedIn()
                    || ($fresh->check_in_at && $fresh->check_in_at->lt(now()->subHours(24)))) {
                    return false;
                }
                $open = AttendanceBreak::where('attendance_session_id', $session->id)
                    ->whereNull('ended_at')->exists();
                if ($open) return false;
                AttendanceBreak::create([
                    'attendance_session_id' => $session->id,
                    'started_at' => now(),
                ]);
                return true;
            });
            if (! $created) return $session->load('breaks');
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
            // V112: check-out er sathe race e bondho session e
            // break end hoye worked time bodle jeto. Lock + fresh.
            $ended = false;
            $session = DB::transaction(function () use ($session, &$ended) {
                $fresh = AttendanceSession::whereKey($session->id)
                    ->lockForUpdate()->first();
                if (! $fresh?->isCheckedIn()) {
                    return $fresh ?: $session;
                }
                if ($this->closeOpenBreak($fresh, now())) {
                    $this->recalculate($fresh);
                    $fresh->save();
                    $ended = true;
                }

                return $fresh;
            });
            if ($ended) {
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

        // V131: break-close age save hoto, session save fail
        // hole open break hariye jeto — puro correction ek
        // transaction e, session row lock shoho.
        try {
            return DB::transaction(
                fn () => $this->correctLocked($session, $actor, $changes, $reason));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    protected function correctLocked(AttendanceSession $session, User $actor, array $changes, string $reason): ?AttendanceSession
    {
        $locked = AttendanceSession::whereKey($session->id)
            ->lockForUpdate()->first();
        if ($locked) {
            $session->setRawAttributes($locked->getAttributes(), true);
            $session->unsetRelation('breaks');
            $session->unsetRelation('intervals');
        }

        try {
            $session->load(['breaks', 'intervals']);
            $this->ensureIntervalHistory($session);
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
                // V115: status hubohu ager tai pathaleo (form
                // pre-select) check-in bodlale late/present
                // notun time onujayi hobe.
                if ((! array_key_exists('status', $changes)
                        || ($changes['status'] === ($before['status'] ?? null)
                            && array_key_exists('check_in_at', $changes)))
                    && in_array($session->status, [AttendanceSession::PRESENT, AttendanceSession::LATE], true)) {
                    $session->status = $session->late_minutes > 0
                        ? AttendanceSession::LATE : AttendanceSession::PRESENT;
                }
            } else {
                // V128: check-in clear korle status present/late
                // theke jeto, late_minutes o — time charai din
                // present count hoto. Explicit status dile setai
                // thakbe, na dile absent.
                $session->late_minutes = 0;
                if (! array_key_exists('status', $changes)
                    && in_array($session->status, [
                        AttendanceSession::PRESENT, AttendanceSession::LATE,
                        AttendanceSession::HALF_DAY], true)) {
                    $session->status = AttendanceSession::ABSENT;
                }
            }

            // V118: correction e check-out bosale khola break
            // check-out ei bondho hobe — na hole break pore
            // end hole check-out er porer minute o kata jeto,
            // worked kom dekhato. check_out_at ekhane app
            // timezone e convert kora (upore), closeOpenBreak
            // diff diye minutes hisab kore, tai safe.
            if (array_key_exists('check_out_at', $changes)
                && $session->check_out_at) {
                $this->closeOpenBreak($session,
                    $session->check_out_at->copy());
            }

            if (! $this->syncIntervalCorrections($session, $changes)) {
                return null;
            }

            $this->recalculate($session);
            $session->save();

            Audit::log('attendance.corrected', $session,
                before: $before, after: $this->snapshot($session),
                reason: $reason, actor: $actor);

            return $session->load(['breaks', 'intervals']);
        } catch (\Throwable $e) {
            // V131: wrapper transaction rollback korbe.
            throw $e;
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
                ->limit(200) // V115: team count/picker 50 cap
                ->get(['id', 'name', 'role', 'designation', 'photo_path', 'is_active']);
        } catch (\Throwable $e) {
            try {
                $users = User::query()->whereNotNull('role')->orderBy('name')->limit(200)->get(['id', 'name', 'role']);
            } catch (\Throwable $e) {
                return collect();
            }
        }

        $sessions = collect();
        if ($this->available()) {
            try {
                $sessions = AttendanceSession::query()
                    ->whereDate('work_date', $this->workDate())
                    ->with(['breaks', 'intervals'])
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

        $intervals = $session->relationLoaded('intervals')
            ? $session->intervals
            : $session->intervals()->orderBy('check_in_at')->orderBy('id')->get();
        if ($intervals->isNotEmpty()) {
            $worked = 0;
            foreach ($intervals as $interval) {
                if ($interval->check_out_at) {
                    $worked += (int) $interval->worked_minutes;
                } elseif ($session->work_date?->toDateString() === $this->workDate()) {
                    $worked += $this->intervalWorkedMinutes($session, $interval, now());
                }
            }

            return max(0, $worked);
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
        // V122: weekly-off din e late nai — absent/unpaid
        // leave er motoi; na hole Friday check-in e payroll
        // late deduction katto.
        if ($this->isWeeklyOff($checkInAt)) {
            return 0;
        }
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

        // V118: check-out break shurur age hole ended_at
        // started_at er age jabe na, minutes 0.
        $end = $at->lt($open->started_at) ? $open->started_at->copy() : $at;
        $open->ended_at = $end;
        $open->minutes = max(0, (int) $open->started_at->diffInMinutes($end));
        $open->save();
        $session->load('breaks');

        return true;
    }

    protected function ensureIntervalHistory(AttendanceSession $session): void
    {
        $session->loadMissing('intervals');
        if ($session->intervals->isNotEmpty() || ! $session->check_in_at) {
            return;
        }

        $session->intervals()->create([
            'check_in_at' => $session->check_in_at,
            'check_out_at' => $session->check_out_at,
            'worked_minutes' => (int) $session->worked_minutes,
        ]);
        $session->load('intervals');
    }

    protected function intervalWorkedMinutes(
        AttendanceSession $session,
        AttendanceInterval $interval,
        Carbon $end
    ): int {
        if (! $interval->check_in_at || $end->lte($interval->check_in_at)) {
            return 0;
        }

        $session->loadMissing('breaks');
        $breakMinutes = 0;
        foreach ($session->breaks as $break) {
            if (! $break->started_at) {
                continue;
            }
            $start = $break->started_at->copy()->max($interval->check_in_at);
            $breakEnd = ($break->ended_at ?? $end)->copy()->min($end);
            if ($breakEnd->gt($start)) {
                $breakMinutes += (int) $start->diffInMinutes($breakEnd);
            }
        }

        return max(0, (int) $interval->check_in_at->diffInMinutes($end) - $breakMinutes);
    }

    /**
     * Keep the daily correction fields aligned with the first and last intervals.
     *
     * @param  array<string, mixed>  $changes
     */
    protected function syncIntervalCorrections(AttendanceSession $session, array $changes): bool
    {
        if (array_key_exists('check_in_at', $changes) && ! $session->check_in_at) {
            $session->intervals()->delete();
            $session->unsetRelation('intervals');

            return true;
        }

        $this->ensureIntervalHistory($session);
        $intervals = $session->intervals()->orderBy('check_in_at')->orderBy('id')->get();

        if (array_key_exists('check_in_at', $changes)) {
            $first = $intervals->first();
            if ($first) {
                $first->check_in_at = $session->check_in_at;
                $first->save();
            } elseif ($session->check_in_at) {
                $session->intervals()->create([
                    'check_in_at' => $session->check_in_at,
                    'check_out_at' => $session->check_out_at,
                    'worked_minutes' => 0,
                ]);
            }
        }

        if (array_key_exists('check_out_at', $changes)) {
            $intervals = $session->intervals()->orderBy('check_in_at')->orderBy('id')->get();
            $last = $intervals->last();
            if ($last) {
                $last->check_out_at = $session->check_out_at;
                $last->save();
            } elseif ($session->check_in_at) {
                $session->intervals()->create([
                    'check_in_at' => $session->check_in_at,
                    'check_out_at' => $session->check_out_at,
                    'worked_minutes' => 0,
                ]);
            }
        }

        $intervals = $session->intervals()->orderBy('check_in_at')->orderBy('id')->get();
        if ($intervals->isEmpty()) {
            return true;
        }

        $previousEnd = null;
        foreach ($intervals as $index => $interval) {
            if (! $interval->check_in_at
                || ($previousEnd && $interval->check_in_at->lt($previousEnd))
                || ($interval->check_out_at && $interval->check_out_at->lte($interval->check_in_at))
                || (! $interval->check_out_at && $index < $intervals->count() - 1)) {
                return false;
            }

            if ($interval->check_out_at) {
                $interval->worked_minutes = $this->intervalWorkedMinutes(
                    $session, $interval, $interval->check_out_at);
                $interval->save();
                $previousEnd = $interval->check_out_at;
            }
        }

        $session->check_in_at = $intervals->first()->check_in_at;
        $session->check_out_at = $intervals->last()->check_out_at;
        $session->setRelation('intervals', $intervals);

        return true;
    }

    /**
     * Recompute one day's totals from its checked-out intervals and live interval.
     */
    protected function recalculate(AttendanceSession $session): void
    {
        $intervals = $session->relationLoaded('intervals')
            ? $session->intervals
            : $session->intervals()->orderBy('check_in_at')->orderBy('id')->get();

        if ($intervals->isNotEmpty()) {
            $session->setRelation('intervals', $intervals);
            $isToday = $session->work_date
                && $session->work_date->toDateString() === $this->workDate();
            $breaks = $session->relationLoaded('breaks')
                ? $session->breaks
                : $session->breaks()->get();
            $breakMinutes = 0;
            foreach ($breaks as $break) {
                if (! $break->started_at) {
                    $breakMinutes += (int) $break->minutes;
                    continue;
                }
                if (! $break->ended_at) {
                    continue;
                }
                foreach ($intervals as $interval) {
                    if (! $interval->check_in_at) {
                        continue;
                    }
                    $intervalEnd = $interval->check_out_at
                        ?? ($isToday ? now() : null);
                    if (! $intervalEnd) {
                        continue;
                    }
                    $start = $break->started_at->copy()->max($interval->check_in_at);
                    $end = $break->ended_at->copy()->min($intervalEnd);
                    if ($end->gt($start)) {
                        $breakMinutes += (int) $start->diffInMinutes($end);
                    }
                }
            }

            $worked = 0;
            foreach ($intervals as $interval) {
                if (! $interval->check_in_at) {
                    continue;
                }
                if ($interval->check_out_at) {
                    $worked += (int) $interval->worked_minutes;
                } elseif ($isToday) {
                    $worked += $this->intervalWorkedMinutes($session, $interval, now());
                }
            }

            $session->break_minutes = $breakMinutes;
            $session->worked_minutes = $worked;
            $session->overtime_minutes = $session->check_in_at && $session->check_out_at
                ? $this->overtimeMinutes(
                    (int) $session->user_id,
                    $session->work_date?->toDateString(),
                    $worked,
                    $session->check_out_at)
                : 0;

            return;
        }

        // Preserve compatibility for manually imported daily rows without intervals.
        // V120: correction e check-in/out bodlale break er
        // baire pora ongsho o kata hoto. Break sudhu
        // [check_in, check_out] overlap tai gonbe; break row
        // bodlabe na. Time na thakle ager moto stored minutes.
        if ($session->check_in_at && $session->check_out_at) {
            $breakMinutes = 0;
            foreach ($session->breaks()->get() as $break) {
                if (! $break->started_at || ! $break->ended_at) {
                    $breakMinutes += (int) $break->minutes;
                    continue;
                }
                $start = $break->started_at->max($session->check_in_at);
                $end = $break->ended_at->min($session->check_out_at);
                if ($end->gt($start)) {
                    $breakMinutes += (int) $start->diffInMinutes($end);
                }
            }
        } else {
            $breakMinutes = (int) $session->breaks()->sum('minutes');
        }
        $session->break_minutes = $breakMinutes;

        if (! $session->check_in_at || ! $session->check_out_at) {
            // V118: check-out na thakle sudhu ajker (Dhaka)
            // session ei live worked; purono din er khola
            // session correction e aj porjonto span save
            // hoye jeto (hajar minute worked).
            $isToday = $session->work_date
                && $session->work_date->toDateString() === $this->workDate();
            $session->worked_minutes = $isToday
                ? $this->liveWorkedMinutes($session) : 0;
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
        $session->overtime_minutes = $this->overtimeMinutes(
            (int) $session->user_id,
            $session->work_date?->toDateString(),
            $worked,
            $session->check_out_at);
    }

    /**
     * Overtime formula ek jaygay (V118: CSV import o eta use
     * kore): standard er beshi worked, shift-end er porer
     * minute, approved OT floor — jeta boro. Check-out na
     * thakle 0 (recalculate er motoi).
     */
    public function overtimeMinutes(int $userId, ?string $workDate, int $workedMinutes, ?Carbon $checkOutAt): int
    {
        if (! $checkOutAt) {
            return 0;
        }

        $standard = (int) config('dashboard.attendance.standard_minutes', 480);
        $localOut = $checkOutAt->copy()->setTimezone($this->timezone());
        // V120: porer din check-out hole shift-end o porer din
        // dhora hoto — raat er overtime hariye jeto. Work date
        // er shift-end ei hisab.
        $shiftEnd = Carbon::parse(
            ($workDate ?: $localOut->toDateString()).' '.config('dashboard.attendance.shift_end', '18:00'),
            $this->timezone()
        );
        // V137: deri kore dhuke shift-end par hole OT worked
        // er cheye beshi hoto (in 20:00 out 21:00 -> OT 180).
        $pastShiftEnd = $localOut->gt($shiftEnd)
            ? min($workedMinutes, (int) $shiftEnd->diffInMinutes($localOut)) : 0;

        // V117: approve kora OT check-out/correction er
        // recalculate e muche jeto. Approved OT floor thakbe.
        $approvedOt = 0;
        try {
            if (Schema::hasTable('overtime_requests') && $workDate) {
                $approvedOt = (int) \App\Models\OvertimeRequest::query()
                    ->where('user_id', $userId)
                    ->whereDate('work_date', $workDate)
                    ->where('status', 'approved')->sum('minutes');
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return max(0, $workedMinutes - $standard, $pastShiftEnd, $approvedOt);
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
        $session->loadMissing('intervals');

        return [
            'work_date' => $session->work_date?->toDateString(),
            'check_in_at' => $session->check_in_at?->toIso8601String(),
            'check_out_at' => $session->check_out_at?->toIso8601String(),
            'intervals' => $session->intervals->map(fn (AttendanceInterval $interval): array => [
                'check_in_at' => $interval->check_in_at?->toIso8601String(),
                'check_out_at' => $interval->check_out_at?->toIso8601String(),
                'worked_minutes' => (int) $interval->worked_minutes,
            ])->all(),
            'status' => $session->status,
            'late_minutes' => (int) $session->late_minutes,
            'worked_minutes' => (int) $session->worked_minutes,
            'break_minutes' => (int) $session->break_minutes,
            'overtime_minutes' => (int) $session->overtime_minutes,
        ];
    }
}
