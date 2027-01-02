<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\LeaveRequest;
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
    /** V157: correction fail er clear karon controller er jonno. */
    public ?string $lastCorrectionError = null;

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
            // V174: check-in atomic chilo na — payroll assert
            // transaction er baire, existing row lock chara
            // update hoto, create eo transaction chilo na.
            // Ekshathe duita check-in (ba leave approve) race
            // e stale row diye check_in_at/break muche jeto.
            // User row age lock (leave decide er lockSubject
            // order-i: user -> session), tarpor fresh row
            // porei siddhanto; payroll assert o vitore.
            $checkedIn = false;
            $session = DB::transaction(function () use ($user, $note, &$checkedIn) {
                User::whereKey($user->id)->lockForUpdate()->first();
                $existing = AttendanceSession::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', $this->workDate())
                    ->lockForUpdate()->first();

                // Ager din er session khola thakle notun din shuru hobe
                // na — age oi session check-out korte hobe, na hole
                // khola session hariye jay. Khola session tai ferot.
                $open = $this->openSessionFor($user);
                if ($open?->isCheckedIn()
                    && $open->work_date?->toDateString() !== $this->workDate()) {
                    return $open;
                }

                if ($existing?->check_in_at && ! $existing->check_out_at) {
                    return $existing;
                }
                // V129: leave row check-in diye overwrite hobe na.
                if ($existing
                    && \App\Support\TextGuard::statusKey((string) $existing->status) === 'leave') {
                    return $existing;
                }

                // V159: absent/no-row theke check-in hole
                // attendance bodle jay — approved payroll
                // demote na hole absent deduction shohoi
                // release hoto, released month e paid basis
                // bodle jeto. Correction er ek-i lock
                // (approved -> draft, released -> block).
                app(ApprovalService::class)
                    ->assertPayrollOpenForDate($this->workDate());

                $now = now();
                // Repeat check-in same day (intervals): first
                // check-in time stays, session reopens, new
                // interval starts.
                if ($existing?->check_in_at && $existing->check_out_at) {
                    $existing->update(['check_out_at' => null]);
                    $existing->intervals()->create(['check_in_at' => $now]);
                    $checkedIn = true;

                    return $existing;
                }
                $late = $this->lateMinutes($now);

                // Same date-cast/sqlite trap as DailyUpdateService: an
                // updateOrCreate equality lookup on work_date 'Y-m-d' misses
                // a row stored as 'Y-m-d 00:00:00' (e.g. an approved-leave
                // row) and the insert violates unique(user_id, work_date).
                // V163: OM half_day mark kore rakhle check-in e
                // present/late hoye muche jeto. Half-day thakbe,
                // check-in time/late minute tobuo bosbe.
                $keepHalfDay = $existing
                    && \App\Support\TextGuard::statusKey((string) $existing->status)
                        === AttendanceSession::HALF_DAY;
                $attributes = [
                    'check_in_at' => $now,
                    'status' => $keepHalfDay
                        ? AttendanceSession::HALF_DAY
                        : ($late > 0 ? AttendanceSession::LATE : AttendanceSession::PRESENT),
                    'late_minutes' => $late,
                    'note' => $note ?: ($existing?->note),
                ];

                if ($existing) {
                    // V158: check-in chara row te stale check_out_at/
                    // minute/orphan break thakle notun check-in er
                    // poreo purono hisab theke jeto (worked 0 / on
                    // break). Stale sob clear kore tarpor check-in
                    // bosao (V157 orphan-break pattern).
                    $existing->breaks()->delete();
                    $existing->unsetRelation('breaks');
                    // V214: stale interval o — na hole purono
                    // din er worked notun check-in e jog hoto.
                    $existing->intervals()->delete();
                    $existing->unsetRelation('intervals');
                    $existing->update(array_merge($attributes, [
                        'check_out_at' => null,
                        'worked_minutes' => 0,
                        'break_minutes' => 0,
                        'overtime_minutes' => 0,
                    ]));
                    $existing->intervals()->create(['check_in_at' => $now]);
                    $checkedIn = true;

                    return $existing;
                }

                $created = AttendanceSession::query()->create([
                    'user_id' => $user->id,
                    'work_date' => $this->workDate(),
                    ...$attributes,
                ]);
                $created->intervals()->create(['check_in_at' => $now]);
                $checkedIn = true;

                return $created;
            });

            // V174: idempotent ferot e presence/audit abar na —
            // sudhu sotti check-in holei (checkOut pattern).
            if ($checkedIn) {
                $this->touchPresence($user, PresenceService::ONLINE);
                Audit::log('attendance.checked_in', $session, after: $this->snapshot($session), actor: $user);
            }

            return $session->load('breaks');
        } catch (\DomainException $e) {
            // V160: payroll released karon user ke bolo —
            // age blanket catch e "Check in first" asto.
            throw $e;
        } catch (\Throwable $e) {
            // V111: double-click race e unique hit kore
            // "Check in first" asto, check-in hoye geleo.
            // Session thakle setai ferot (idempotent).
            $again = $this->todayFor($user);
            if ($again?->check_in_at) return $again->load('breaks');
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
                ->with('breaks')
                ->orderByDesc('work_date')->orderByDesc('id')
                ->first();

            return $open ?: $today;
        } catch (\Throwable $e) {
            report($e);

            return $today;
        }
    }

    /** V160: approved run demote kore dao; released hole
     *  chup — khola session bondho kora atkabe na. */
    protected function demoteApprovedPayroll($date): void
    {
        try {
            app(ApprovalService::class)->assertPayrollOpenForDate($date);
        } catch (\DomainException $e) {
            // Released month: attendance sotti tai thakbe,
            // OM adjustment diye milabe.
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
            // V112: ekshathe duita check-out e porer ta ager
            // check_out_at overwrite kore worked time bodle dito.
            // Lock kore fresh row — age check-out hole setai thake.
            $checkedOut = false;
            $session = DB::transaction(function () use ($session, &$checkedOut) {
                $fresh = AttendanceSession::whereKey($session->id)
                    ->lockForUpdate()->first();
                if (! $fresh?->check_in_at || $fresh->check_out_at) {
                    return $fresh ?: $session;
                }
                // V160: approved payroll thakle demote (worked
                // minute bodle jabe); released holeo session
                // bondho hote hobe, tai block na.
                $this->demoteApprovedPayroll($fresh->work_date);
                $this->closeOpenBreak($fresh, now());
                $fresh->check_out_at = now();
                $openInterval = $fresh->intervals()
                    ->whereNull('check_out_at')->latest('id')->first();
                if ($openInterval) {
                    $openInterval->update([
                        'check_out_at' => $fresh->check_out_at,
                        'worked_minutes' => max(0, (int) $openInterval->check_in_at
                            ->diffInMinutes($fresh->check_out_at)),
                    ]);
                } else {
                    $fresh->intervals()->create([
                        'check_in_at' => $fresh->check_in_at,
                        'check_out_at' => $fresh->check_out_at,
                        'worked_minutes' => max(0, (int) $fresh->check_in_at
                            ->diffInMinutes($fresh->check_out_at)),
                    ]);
                }
                $this->recalculate($fresh);
                $fresh->save();
                $checkedOut = true;

                return $fresh;
            });
            if ($checkedOut) {
                $this->touchPresence($user, PresenceService::AWAY);
                Audit::log('attendance.checked_out', $session, after: $this->snapshot($session), actor: $user);
            }

            return $session->load('breaks');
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
                // V160: break start o attendance bodlay —
                // check-in er ek-i payroll lock (approved
                // demote, released block).
                app(ApprovalService::class)
                    ->assertPayrollOpenForDate($fresh->work_date);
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
        } catch (\DomainException $e) {
            throw $e; // V160: asol karon user ke bolo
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
                // V164: khola break-i na thakle end-break no-op,
                // kintu age approved payroll emni demote hoye
                // jeto. Sudhu sotti break bondho holei demote.
                $hasOpenBreak = AttendanceBreak::where(
                        'attendance_session_id', $fresh->id)
                    ->whereNull('ended_at')->exists();
                if (! $hasOpenBreak) {
                    return $fresh;
                }
                $this->demoteApprovedPayroll($fresh->work_date); // V160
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
    public function correct(AttendanceSession $session, User $actor, array $changes, string $reason, ?string $expectedStamp = null): ?AttendanceSession
    {
        if (trim($reason) === '') {
            return null;
        }

        // V131: break-close age save hoto, session save fail
        // hole open break hariye jeto — puro correction ek
        // transaction e, session row lock shoho.
        $this->lastCorrectionError = null;
        try {
            return DB::transaction(
                fn () => $this->correctLocked($session, $actor, $changes, $reason, $expectedStamp));
        } catch (\DomainException $e) {
            // V157: payroll lock er moto clear karon lukano na.
            $this->lastCorrectionError = $e->getMessage();

            return null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    protected function correctLocked(AttendanceSession $session, User $actor, array $changes, string $reason, ?string $expectedStamp = null): ?AttendanceSession
    {
        $locked = AttendanceSession::whereKey($session->id)
            ->lockForUpdate()->first();
        if ($locked) {
            $session->setRawAttributes($locked->getAttributes(), true);
            $session->unsetRelation('breaks');
        }
        // V161: form kholar pore employee check-out korle
        // stale faka check-out field real time muche dito.
        if ($locked && \App\Support\StaleStamp::isStale(
                $expectedStamp, $session,
                \App\Support\StaleStamp::ATTENDANCE)) {
            throw new \DomainException(
                'Attendance just changed. Refresh the page, then correct again.');
        }
        // V162: non-admin OM nijer pay attendance nije
        // correct korto. Onno active admin/OM thakle se
        // korbe; actor ekmatro approver hole allow
        // (DailyUpdateService V158 pattern, deadlock na).
        if ((int) $session->user_id === (int) $actor->id
            && ! $actor->is_admin) {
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
                    'You cannot correct your own attendance. Another Operation Manager or admin must correct it.');
            }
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

            // V166: correction e date bhul kore check-out
            // porer din bosale 33 ghonta worked/overtime
            // fule jeto — span cap chilo na (check-out/
            // import path e ache). 24 ghontar beshi span
            // correction reject; time na bodlale legacy
            // row er status/note fix atke jabe na.
            if ($session->check_in_at && $session->check_out_at
                && (array_key_exists('check_in_at', $changes)
                    || array_key_exists('check_out_at', $changes))
                && $session->check_in_at
                    ->diffInMinutes($session->check_out_at) > 1440) {
                throw new \DomainException(
                    'Check-in to check-out is more than 24 hours. Check the dates.');
            }

            // V143: absent/leave + check-in/out time ek sathe
            // thakle payroll deduction o worked hour duitai
            // katto (CSV import V138 guard er motoi). Merged
            // status/time diye check; row bodlabe na.
            if (in_array(\App\Support\TextGuard::statusKey((string) $session->status),
                    [AttendanceSession::ABSENT, AttendanceSession::LEAVE], true)
                && ($session->check_in_at || $session->check_out_at)) {
                return null;
            }

            $session->corrected_by = $actor->id;
            $session->correction_reason = $reason;

            // V150: legacy ' Present '/' Late ' exact match e
            // recompute hoto na. Normalized status diyei
            // membership, derived status canonical save hobe.
            $normStatus = \App\Support\TextGuard::statusKey((string) $session->status);
            if ($session->check_in_at) {
                $session->late_minutes = $this->lateMinutes($session->check_in_at);
                // V115: status hubohu ager tai pathaleo (form
                // pre-select) check-in bodlale late/present
                // notun time onujayi hobe.
                if ((! array_key_exists('status', $changes)
                        || (\App\Support\TextGuard::statusKey((string) $changes['status'])
                                === \App\Support\TextGuard::statusKey((string) ($before['status'] ?? ''))
                            && array_key_exists('check_in_at', $changes)))
                    && in_array($normStatus, [AttendanceSession::PRESENT, AttendanceSession::LATE], true)) {
                    $session->status = $session->late_minutes > 0
                        ? AttendanceSession::LATE : AttendanceSession::PRESENT;
                }
            } else {
                // V128: check-in clear korle status present/late
                // theke jeto, late_minutes o — time charai din
                // present count hoto. Explicit status dile setai
                // thakbe, na dile absent.
                // Kintu ek-i correction e explicit check-out dile
                // (V128 clear+move) seta V152 absent-derive e
                // chupchap muche success message jeto — explicit
                // time thakle din absent na, present-i thakbe.
                $session->late_minutes = 0;
                $explicitOut = array_key_exists('check_out_at', $changes)
                    && $changes['check_out_at'] !== null;
                if ($explicitOut
                    && ! array_key_exists('status', $changes)
                    && $normStatus === AttendanceSession::LATE) {
                    $session->status = AttendanceSession::PRESENT;
                } elseif (! $explicitOut
                    && ! array_key_exists('status', $changes)
                    && in_array($normStatus, [
                        AttendanceSession::PRESENT, AttendanceSession::LATE,
                        AttendanceSession::HALF_DAY], true)) {
                    $session->status = AttendanceSession::ABSENT;
                }
            }

            // V152: check_in clear kore status derive absent
            // hole check_out_at theke jeto — absent row te
            // check-out time, pore check-in o atke jeto.
            // Derived/explicit absent-leave e check-out thakbe
            // na (explicit absent + time agei guard e atke).
            if (! $session->check_in_at
                && in_array(\App\Support\TextGuard::statusKey((string) $session->status),
                    [AttendanceSession::ABSENT,
                        AttendanceSession::LEAVE], true)) {
                $session->check_out_at = null;
            }

            // V157: absent/leave ba check-in clear hole orphan
            // break theke jeto — re-check-in e "on break" ar
            // worked minute 0 hoye jeto. Break void.
            $voidBreaks = ! $session->check_in_at
                || in_array(\App\Support\TextGuard::statusKey((string) $session->status),
                    [AttendanceSession::ABSENT, AttendanceSession::LEAVE], true);
            $hadBreaks = $voidBreaks && $session->breaks()->exists();
            if ($voidBreaks) {
                $session->breaks()->delete();
                $session->unsetRelation('breaks');
                // V214: break er moto interval o void — na
                // hole re-check-in e purono worked fire asto.
                $session->intervals()->delete();
                $session->unsetRelation('intervals');
            } elseif (array_key_exists('check_in_at', $changes)
                || array_key_exists('check_out_at', $changes)) {
                // V214: correction e time bodlale interval
                // purono window tei theke worked/overtime
                // ager tai rekhe dito (payroll vul). Interval
                // corrected window te clamp, baire gula bad.
                // V215: window baraleo interval edge barbe —
                // purono edge e lege thaka interval notun
                // edge porjonto, majher gap interval na.
                $oldIn = ! empty($before['check_in_at'])
                    ? Carbon::parse($before['check_in_at']) : null;
                $oldOut = ! empty($before['check_out_at'])
                    ? Carbon::parse($before['check_out_at']) : null;
                foreach ($session->intervals()->get() as $interval) {
                    $start = $interval->check_in_at;
                    $end = $interval->check_out_at
                        ?? $session->check_out_at;
                    if (! $start || ! $end
                        || ! $session->check_in_at
                        || ! $session->check_out_at) {
                        continue;
                    }
                    if ($oldIn && $start->equalTo($oldIn)
                        && $session->check_in_at->lt($start)) {
                        $start = $session->check_in_at->copy();
                    }
                    if ($oldOut && $end->equalTo($oldOut)
                        && $session->check_out_at->gt($end)) {
                        $end = $session->check_out_at->copy();
                    }
                    $start = $start->lt($session->check_in_at)
                        ? $session->check_in_at->copy() : $start;
                    $end = $end->gt($session->check_out_at)
                        ? $session->check_out_at->copy() : $end;
                    if ($end->lte($start)) {
                        $interval->delete();
                        continue;
                    }
                    $interval->update([
                        'check_in_at' => $start,
                        'check_out_at' => $end,
                        'worked_minutes' => (int) $start
                            ->diffInMinutes($end),
                    ]);
                }
                $session->unsetRelation('intervals');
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
            $this->recalculate($session);

            // V157: released payroll month e correction hole
            // report ar paid payslip alada hoye jeto; approved
            // run demote na hole vul taka release hoto. Note-only
            // correction e lock na.
            // V165: derived minute (late/worked/break/overtime)
            // stale legacy row te no-op correction eo bodle
            // jeto, kintu gate sudhu time/status dekhto —
            // released month chupchap rewrite hoto. Derived
            // bodol o attendance bodol.
            $attendanceChanged = $hadBreaks
                || ($before['check_in_at'] ?? null)
                    !== $session->check_in_at?->toIso8601String()
                || ($before['check_out_at'] ?? null)
                    !== $session->check_out_at?->toIso8601String()
                || \App\Support\TextGuard::statusKey((string) ($before['status'] ?? ''))
                    !== \App\Support\TextGuard::statusKey((string) $session->status)
                || (int) ($before['late_minutes'] ?? 0)
                    !== (int) $session->late_minutes
                || (int) ($before['worked_minutes'] ?? 0)
                    !== (int) $session->worked_minutes
                || (int) ($before['break_minutes'] ?? 0)
                    !== (int) $session->break_minutes
                || (int) ($before['overtime_minutes'] ?? 0)
                    !== (int) $session->overtime_minutes;
            if ($attendanceChanged && $session->work_date) {
                app(ApprovalService::class)->assertPayrollOpenForDate(
                    $session->work_date->toDateString());
            }

            $session->save();

            Audit::log('attendance.corrected', $session,
                before: $before, after: $this->snapshot($session),
                reason: $reason, actor: $actor);

            return $session->load('breaks');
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
                // V147: legacy casing/space status count e porto na.
                $status = \App\Support\TextGuard::statusKey((string) $session->status);
                if ($status === AttendanceSession::LATE) {
                    $totals['late_days']++;
                }
                if (in_array($status, [AttendanceSession::PRESENT, AttendanceSession::LATE, AttendanceSession::HALF_DAY], true)) {
                    $totals['present_days']++;
                }
                if ($status === AttendanceSession::LEAVE) {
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
            // V147: role-null admin expectsCheckIn holeo team/
            // missing count e asto na.
            $users = User::query()
                ->where(fn ($q) => $q->where('is_admin', true)->orWhereNotNull('role'))
                ->orderBy('name')
                ->limit(200) // V115: team count/picker 50 cap
                ->get(['id', 'name', 'role', 'designation', 'photo_path', 'is_active', 'is_admin']);
        } catch (\Throwable $e) {
            try {
                $users = User::query()->where(fn ($q) => $q->where('is_admin', true)->orWhereNotNull('role'))->orderBy('name')->limit(200)->get(['id', 'name', 'role']);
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
     * V189: ajker session map cap chara, user_id key.
     * Overview presence-order cap-200 list er sathe
     * teamToday() name-order cap-200 join korto — duita cap
     * alada manush katay checked-in member eo "Not checked
     * in" dekhato. Ekhon session map uncapped.
     *
     * @return Collection<int, AttendanceSession>
     */
    public function todaySessionsByUser(): Collection
    {
        if (! $this->available()) {
            return collect();
        }
        try {
            return AttendanceSession::query()
                ->whereDate('work_date', $this->workDate())
                ->with('breaks')->get()->keyBy('user_id');
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /**
     * V189: exact checked-in count aj — team cap-200 er baire
     * checked-in thakleo count e asbe. team() er ek-i
     * population (role/admin + active).
     */
    public function checkedInCountToday(): int
    {
        if (! $this->available()) {
            return 0;
        }
        try {
            return AttendanceSession::query()
                ->whereDate('attendance_sessions.work_date',
                    $this->workDate())
                ->whereNotNull('attendance_sessions.check_in_at')
                ->whereHas('user', fn ($q) => $q
                    ->where(fn ($w) => $w->whereNotNull('role')
                        ->orWhere('is_admin', true))
                    ->where(fn ($w) => $w->where('is_active', true)
                        ->orWhereNull('is_active')))
                ->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * V172: aj approved leave e thaka user id — leave session
     * row na thakleo se missing check-in na (DailyUpdate er
     * onLeaveIds er leave ongsho tai).
     *
     * @return array<int, int>
     */
    public function approvedLeaveUserIds(): array
    {
        try {
            if (! Schema::hasTable('leave_requests')) {
                return [];
            }

            return LeaveRequest::query()
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                ->whereDate('from_date', '<=', $this->workDate())
                ->whereDate('to_date', '>=', $this->workDate())
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->unique()->values()->all();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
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

        return $this->missingCheckInUsers()->count();
    }

    /**
     * V219: missing list o cap chara — teamToday() limit(200)
     * naam order e cap er bairer manush count e asto kintu
     * Action Centre card asto na.
     */
    public function missingCheckInUsers(): Collection
    {
        if (! $this->available() || $this->isWeeklyOff()) {
            return collect();
        }

        $deadline = $this->shiftMoment('shift_start')
            ->addMinutes((int) config('dashboard.attendance.late_grace_minutes', 15));

        if ($this->localNow()->lt($deadline)) {
            return collect();
        }

        // V152: cap chara user + ajker session diye gono.
        try {
            $users = User::query()
                ->where(fn ($q) => $q->where('is_admin', true)
                    ->orWhereNotNull('role'))
                ->orderBy('name')
                ->get(['id', 'name', 'designation', 'role',
                    'is_active', 'is_admin']);
            $sessions = AttendanceSession::query()
                ->whereDate('work_date', $this->workDate())
                ->get(['user_id', 'status', 'check_in_at'])
                ->keyBy('user_id');

            $onLeave = $this->approvedLeaveUserIds();

            return $users->filter(function (User $member) use ($sessions, $onLeave) {
                if (! $this->expectsCheckIn($member)
                    || in_array((int) $member->id, $onLeave, true)) {
                    return false;
                }
                $session = $sessions->get($member->id);

                return ! $session?->check_in_at
                    && \App\Support\TextGuard::statusKey((string) $session?->status)
                        !== AttendanceSession::LEAVE;
            })->values();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /**
     * V145: Viewer/invalid-role check-in kortei pare na, kintu
     * missing count + Action Centre e protidin asto. Admin
     * (Viewer holeo) check-in pare, se thakbe.
     */
    public function expectsCheckIn(User $member): bool
    {
        if ($member->is_active === false) {
            return false;
        }
        if ($member->is_admin) {
            return true;
        }
        $role = $member->staffRole();

        return $role !== null
            && $role !== \App\Enums\StaffRole::Viewer;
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

        // V205: repeat check-in e majher gap o live worked
        // e dhukto (09-10, abar 17:00 in, 17:30 te 8h30
        // dekhato, asol 1h30). Interval window-i kaj;
        // interval na thakle ager [check_in, now] window.
        // Final recalculate o interval sum-i ney.
        $windowEnd = now()->timestamp;
        $workIntervals = $session->relationLoaded('intervals')
            ? $session->intervals
            : ($session->exists ? $session->intervals()->get() : collect());
        $windows = $workIntervals
            ->filter(fn ($i) => $i->check_in_at)
            ->map(fn ($i) => [
                $i->check_in_at->timestamp,
                min($windowEnd, ($i->check_out_at ?? now())->timestamp),
            ])
            ->filter(fn ($i) => $i[1] > $i[0])
            ->sortBy(fn ($i) => $i[0])->values()->all();
        if ($windows === []) {
            $windows = [[$session->check_in_at->timestamp, $windowEnd]];
        }
        // Overlapping window double count hobe na.
        $mergedWindows = [];
        foreach ($windows as [$start, $end]) {
            $last = count($mergedWindows) - 1;
            if ($last >= 0 && $start <= $mergedWindows[$last][1]) {
                $mergedWindows[$last][1] = max($mergedWindows[$last][1], $end);
            } else {
                $mergedWindows[] = [$start, $end];
            }
        }
        $windowMinutes = 0;
        foreach ($mergedWindows as [$start, $end]) {
            $windowMinutes += intdiv($end - $start, 60);
        }

        // V168: overlapping/duplicate open break double
        // subtract hoto — merge kore ekbar-i kata hobe.
        // V194/V205: break sudhu kajer window er bhitorei
        // katbe, gap/correction er baire na.
        $breakSegments = [];
        foreach ($session->breaks as $break) {
            if (! $break->started_at) {
                continue;
            }
            $breakStart = $break->started_at->timestamp;
            $breakEnd = min($windowEnd,
                ($break->ended_at ?? now())->timestamp);
            foreach ($mergedWindows as [$start, $end]) {
                $segment = [max($start, $breakStart), min($end, $breakEnd)];
                if ($segment[1] > $segment[0]) {
                    $breakSegments[] = $segment;
                }
            }
        }
        usort($breakSegments, fn ($a, $b) => $a[0] <=> $b[0]);
        $breakSeconds = 0;
        $mergeStart = null;
        $mergeEnd = null;
        foreach ($breakSegments as [$start, $end]) {
            if ($mergeStart === null) {
                [$mergeStart, $mergeEnd] = [$start, $end];
            } elseif ($start <= $mergeEnd) {
                $mergeEnd = max($mergeEnd, $end);
            } else {
                $breakSeconds += $mergeEnd - $mergeStart;
                [$mergeStart, $mergeEnd] = [$start, $end];
            }
        }
        if ($mergeStart !== null) {
            $breakSeconds += $mergeEnd - $mergeStart;
        }
        $break = intdiv($breakSeconds, 60);

        return max(0, $windowMinutes - $break);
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
        // V165: legacy/race e duita open break thakle sudhu
        // sesh ta bondho hoto, ager ta checked-out session e
        // orphan theke on_break atke thakto. Sob open break
        // ek-i somoy e bondho hobe.
        $openBreaks = AttendanceBreak::where(
                'attendance_session_id', $session->id)
            ->whereNull('ended_at')->orderBy('id')->get();
        if ($openBreaks->isEmpty()) {
            return false;
        }
        foreach ($openBreaks as $open) {
            // V118: check-out break shurur age hole ended_at
            // started_at er age jabe na, minutes 0.
            $end = $at->lt($open->started_at)
                ? $open->started_at->copy() : $at;
            $open->ended_at = $end;
            $open->minutes = max(0,
                (int) $open->started_at->diffInMinutes($end));
            $open->save();
        }
        $session->load('breaks');

        return true;
    }

    /**
     * worked = check-out − check-in − breaks.
     * overtime = beyond standard minutes OR past shift end (greater).
     */
    protected function recalculate(AttendanceSession $session): void
    {
        // V120: correction e check-in/out bodlale break er
        // baire pora ongsho o kata hoto. Break sudhu
        // [check_in, check_out] overlap tai gonbe; break row
        // bodlabe na. Time na thakle ager moto stored minutes.
        if ($session->check_in_at && $session->check_out_at) {
            // V165: overlapping break alada alada jog hole
            // ek-i minute duibar kata jeto (duita open break
            // eksathe bondho hole worked 0). Interval merge
            // kore union tai gonbe.
            $intervals = [];
            $breakMinutes = 0;
            foreach ($session->breaks()->get() as $break) {
                if (! $break->started_at || ! $break->ended_at) {
                    $breakMinutes += (int) $break->minutes;
                    continue;
                }
                $start = $break->started_at->max($session->check_in_at);
                $end = $break->ended_at->min($session->check_out_at);
                if ($end->gt($start)) {
                    $intervals[] = [$start, $end];
                }
            }
            usort($intervals,
                fn ($a, $b) => $a[0]->timestamp <=> $b[0]->timestamp);
            // V192: proti interval e minute truncate hole
            // duita 90-second break live e 3, check-out er
            // pore 2 hoto. Second jog kore ekbar-i intdiv,
            // liveWorkedMinutes er motoi.
            $breakSeconds = 0;
            $mergedStart = null;
            $mergedEnd = null;
            foreach ($intervals as [$start, $end]) {
                if ($mergedStart === null) {
                    [$mergedStart, $mergedEnd] = [$start, $end];
                } elseif ($start->lte($mergedEnd)) {
                    $mergedEnd = $mergedEnd->max($end);
                } else {
                    $breakSeconds += $mergedEnd->timestamp
                        - $mergedStart->timestamp;
                    [$mergedStart, $mergedEnd] = [$start, $end];
                }
            }
            if ($mergedStart !== null) {
                $breakSeconds += $mergedEnd->timestamp
                    - $mergedStart->timestamp;
            }
            $breakMinutes += intdiv($breakSeconds, 60);
        } elseif ($session->check_in_at) {
            // V194: open session eo window clamp — check-in
            // er ager break break_minutes e thakbe na.
            $breakSeconds = 0;
            $mergedStart = null;
            $mergedEnd = null;
            $openIntervals = [];
            foreach ($session->breaks()->get() as $break) {
                if (! $break->started_at) {
                    continue;
                }
                $start = $break->started_at->max($session->check_in_at);
                $end = ($break->ended_at ?? now())->min(now());
                if ($end->gt($start)) {
                    $openIntervals[] = [$start, $end];
                }
            }
            usort($openIntervals,
                fn ($a, $b) => $a[0]->timestamp <=> $b[0]->timestamp);
            foreach ($openIntervals as [$start, $end]) {
                if ($mergedStart === null) {
                    [$mergedStart, $mergedEnd] = [$start, $end];
                } elseif ($start->lte($mergedEnd)) {
                    $mergedEnd = $mergedEnd->max($end);
                } else {
                    $breakSeconds += $mergedEnd->timestamp
                        - $mergedStart->timestamp;
                    [$mergedStart, $mergedEnd] = [$start, $end];
                }
            }
            if ($mergedStart !== null) {
                $breakSeconds += $mergedEnd->timestamp
                    - $mergedStart->timestamp;
            }
            $breakMinutes = intdiv($breakSeconds, 60);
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

        $intervalMinutes = (int) $session->intervals()
            ->whereNotNull('check_out_at')->sum('worked_minutes');
        $span = $intervalMinutes > 0
            ? $intervalMinutes
            : (int) $session->check_in_at->diffInMinutes($session->check_out_at);
        $worked = max(0, $span - $breakMinutes);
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
                // V150: payroll er motoi legacy ' Approved '
                // o floor, duplicate row jog na — max tai.
                $approvedOt = (int) \App\Models\OvertimeRequest::query()
                    ->where('user_id', $userId)
                    ->whereDate('work_date', $workDate)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                    ->max('minutes');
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
