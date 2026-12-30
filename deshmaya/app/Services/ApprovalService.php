<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\AttendanceSession;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Approvals (Step 7): one OM decision queue for price / publish /
 * payment / salary / leave / overtime / delete / role / other.
 *
 * Leave and overtime have their own records (Step 8 salary reads the
 * approved rows) and are mirrored into approval_requests so the OM
 * decides everything in one place. Deciding either record syncs both.
 * Payment/salary execution itself is Step 8; here the decision and
 * payload are recorded with audit.
 */
class ApprovalService
{
    public function available(): bool
    {
        try {
            return Schema::hasTable('approval_requests');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function leaveAvailable(): bool
    {
        try {
            return Schema::hasTable('leave_requests') && Schema::hasTable('overtime_requests');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function isManager(?User $user): bool
    {
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    /** V137: role sorano user approval/leave/OT file korte parbe na. */
    protected function assertHasRole(User $user): void
    {
        if ($user->role === null && ! $user->is_admin) {
            throw new \DomainException('Your role was removed. Ask Operation Manager.');
        }
    }

    public function request(User $requester, string $type, string $title, array $payload = []): ApprovalRequest
    {
        $this->assertHasRole($requester);
        if (! $this->available()) {
            throw new \DomainException('Approvals are starting; database update pending.');
        }

        if (! in_array($type, ApprovalRequest::TYPES, true)) {
            throw new \DomainException('Unknown approval type: '.$type);
        }

        // V121: dedupe check transaction er baire chilo —
        // ekshathe double submit e duitai check pass kore
        // twin pending banto. Requester row lock kore
        // check+create vitore (requestLeave er moto).
        return DB::transaction(function () use ($requester, $type, $title, $payload) {
            User::whereKey($requester->id)->lockForUpdate()->first();

            // V114: double submit e ek-i approval duibar queue te
            // jeto; ekta decide hole twin pending thakto. 2 minute
            // er hubohu ek pending thakle setai ferot.
            $existing = ApprovalRequest::query()
                ->where('requester_id', $requester->id)
                ->where('type', $type)->where('title', $title)
                ->where('status', 'pending')
                ->where('created_at', '>=', now()->subMinutes(2))
                ->latest('id')->limit(5)->get()
                ->first(fn ($a) => ($a->payload ?? []) == $payload);
            if ($existing) {
                return $existing->fresh(['requester', 'decider']);
            }

            $approval = ApprovalRequest::create([
                'type' => $type,
                'title' => $title,
                'payload' => $payload,
                'requester_id' => $requester->id,
                'status' => 'pending',
            ]);

            Audit::log('approval.requested', $approval, after: [
                'type' => $type, 'title' => $title,
            ], actor: $requester);

            return $approval->fresh(['requester', 'decider']);
        });
    }

    /** OM decision. Only pending requests can be decided, once. */
    public function decide(User $actor, ApprovalRequest $approval, string $decision, ?string $note = null): ApprovalRequest
    {
        if (! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can decide approvals.');
        }

        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw new \DomainException('Unknown approval decision: '.$decision);
        }

        if ($approval->status !== 'pending') {
            throw new \DomainException('This approval has already been decided.');
        }

        return DB::transaction(function () use ($actor, $approval, $decision, $note) {
            // V102: stale model diye decided approval abar decide
            // hoto. Lock kore fresh status check korei decide.
            $approval = ApprovalRequest::whereKey($approval->id)
                ->lockForUpdate()->firstOrFail();
            if ($approval->status !== 'pending') {
                throw new \DomainException('This approval has already been decided.');
            }
            // V119: reject reason sudhu JS e badha chilo — direct
            // POST e reason charai reject hoto, requester "—" dekhto.
            if ($decision === 'rejected'
                && ($note === null || \App\Support\TextGuard::invisibleOnly($note))) {
                throw new \DomainException('Write the reason for rejecting.');
            }
            // V125: released payroll month er leave/OT approve
            // hole taka kokhono asto na, keu janto na.
            if ($decision === 'approved') {
                $this->assertPayrollOpenForApproval($approval);
            }
            $before = ['status' => $approval->status];
            $approval->update([
                'status' => $decision,
                'decided_by' => $actor->id,
                'decision_note' => $note,
                'decided_at' => now(),
            ]);

            $this->syncDomainRecord($actor, $approval, $decision, $note);

            Audit::log('approval.decided', $approval, before: $before, after: [
                'type' => $approval->type,
                'status' => $decision,
                'requester_id' => $approval->requester_id,
            ], reason: $note, actor: $actor);

            return $approval->fresh(['requester', 'decider']);
        });
    }

    /** Pending queue for the OM, oldest first. */
    public function pending(): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return ApprovalRequest::query()->where('status', 'pending')
                ->with(['requester', 'decider'])
                ->orderBy('created_at')->limit(200)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    public function ownRequests(User $user, int $limit = 50): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            // V120: leave/overtime mirror row limit kheye
            // nito, purono generic request hariye jeto. Mirror
            // bad diyei limit (page eo alada list ache).
            return ApprovalRequest::query()->where('requester_id', $user->id)
                ->whereNotIn('type', ['leave', 'overtime'])
                ->with(['requester', 'decider'])
                ->orderByDesc('created_at')->limit($limit)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    public function pendingCount(): int
    {
        if (! $this->available()) {
            return 0;
        }

        try {
            return ApprovalRequest::where('status', 'pending')->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** Create a leave record + its approval-queue mirror. */
    public function requestLeave(User $user, array $data): LeaveRequest
    {
        $this->assertHasRole($user);
        if (! $this->leaveAvailable() || ! $this->available()) {
            throw new \DomainException('Leave requests are starting; database update pending.');
        }

        $from = Carbon::parse($data['from_date'])->toDateString();
        $to = Carbon::parse($data['to_date'] ?? $data['from_date'])->toDateString();
        if ($to < $from) {
            throw new \DomainException('Leave end date cannot be before the start date.');
        }

        // V102: attendance marking 62 dine cap; lomba leave approve
        // hole baki din attendance e asto na. Request ei cap.
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1 > 62) {
            throw new \DomainException('Leave cannot be more than 62 days.');
        }

        return DB::transaction(function () use ($user, $data, $from, $to) {
            // V110: check transaction er baire chilo — ekshathe
            // double submit e duita overlap leave save hoto.
            // User row lock kore check vitore.
            User::whereKey($user->id)->lockForUpdate()->first();
            // V91: overlap leave double-count hoto — unpaid leave
            // salary theke duibar katto. Pending/approved badha.
            $overlap = LeaveRequest::where('user_id', $user->id)
                ->whereIn('status', ['pending', 'approved'])
                ->whereDate('from_date', '<=', $to)
                ->whereDate('to_date', '>=', $from)
                ->exists();
            if ($overlap) {
                throw new \DomainException('Leave already requested for these dates.');
            }

            $leave = LeaveRequest::create([
                'user_id' => $user->id,
                'type' => in_array($data['type'] ?? null, LeaveRequest::TYPES, true)
                    ? $data['type'] : 'casual',
                'from_date' => $from,
                'to_date' => $to,
                'reason' => $data['reason'] ?? null,
                'status' => 'pending',
            ]);

            $this->request($user, 'leave',
                'Leave '.$from.' to '.$to.' ('.ucfirst($leave->type).')',
                ['leave_request_id' => $leave->id, 'from_date' => $from,
                    'to_date' => $to, 'leave_type' => $leave->type,
                    'reason' => $leave->reason]);

            return $leave->fresh(['user', 'decider']);
        });
    }

    /** Create an overtime record + its approval-queue mirror. */
    public function requestOvertime(User $user, array $data): OvertimeRequest
    {
        $this->assertHasRole($user);
        if (! $this->leaveAvailable() || ! $this->available()) {
            throw new \DomainException('Overtime requests are starting; database update pending.');
        }

        $minutes = (int) ($data['minutes'] ?? 0);
        if ($minutes <= 0 || $minutes > 1440) {
            throw new \DomainException('Overtime minutes must be between 1 and 1440.');
        }

        $workDate = Carbon::parse($data['work_date'])->toDateString();

        return DB::transaction(function () use ($user, $data, $workDate, $minutes) {
            // V110: check baire chilo — concurrent double submit
            // e duita OT, approve hole double taka. Lock vitore.
            User::whereKey($user->id)->lockForUpdate()->first();
            // V91: duplicate overtime approve hole double taka.
            // Pending/approved badha; rejected hole abar pare.
            $duplicate = OvertimeRequest::where('user_id', $user->id)
                ->whereIn('status', ['pending', 'approved'])
                ->whereDate('work_date', $workDate)
                ->exists();
            if ($duplicate) {
                throw new \DomainException('Overtime already requested for this date.');
            }

            $overtime = OvertimeRequest::create([
                'user_id' => $user->id,
                'work_date' => $workDate,
                'minutes' => $minutes,
                'reason' => $data['reason'] ?? null,
                'status' => 'pending',
            ]);

            $this->request($user, 'overtime',
                'Overtime '.$minutes.'m on '.$workDate,
                ['overtime_request_id' => $overtime->id, 'work_date' => $workDate,
                    'minutes' => $minutes, 'reason' => $overtime->reason]);

            return $overtime->fresh(['user', 'decider']);
        });
    }

    /** Decide a leave record directly; syncs its approval mirror. */
    public function decideLeave(User $actor, LeaveRequest $leave, string $decision, ?string $note = null): LeaveRequest
    {
        $approval = $this->linkedApproval('leave', 'leave_request_id', $leave->id);
        if ($approval?->status === 'pending') {
            $this->decide($actor, $approval, $decision, $note);

            return $leave->fresh(['user', 'decider']);
        }

        // V111: stale model diye decided leave ulta hoto
        // (attendance mark theke jeto). Lock + fresh check.
        DB::transaction(function () use ($actor, $leave, $decision, $note) {
            $leave = LeaveRequest::whereKey($leave->id)->lockForUpdate()->firstOrFail();
            $this->assertDecidable($actor, $leave->status, $decision, $note);
            if ($decision === 'approved') {
                $this->assertPayrollOpen($leave->from_date, $leave->to_date);
            }
            $leave->update(['status' => $decision, 'decided_by' => $actor->id,
                'decision_note' => $note]);
            if ($decision === 'approved') {
                $this->markLeaveAttendance($leave);
            }
            Audit::log('leave.decided', $leave, after: ['status' => $decision],
                reason: $note, actor: $actor);
        });

        return $leave->fresh(['user', 'decider']);
    }

    /** Decide an overtime record directly; syncs its approval mirror. */
    public function decideOvertime(User $actor, OvertimeRequest $overtime, string $decision, ?string $note = null): OvertimeRequest
    {
        $approval = $this->linkedApproval('overtime', 'overtime_request_id', $overtime->id);
        if ($approval?->status === 'pending') {
            $this->decide($actor, $approval, $decision, $note);

            return $overtime->fresh(['user', 'decider']);
        }

        DB::transaction(function () use ($actor, $overtime, $decision, $note) {
            $overtime = OvertimeRequest::whereKey($overtime->id)->lockForUpdate()->firstOrFail();
            $this->assertDecidable($actor, $overtime->status, $decision, $note);
            if ($decision === 'approved') {
                $this->assertPayrollOpen($overtime->work_date, $overtime->work_date);
            }
            $overtime->update(['status' => $decision, 'decided_by' => $actor->id,
                'decision_note' => $note]);
            if ($decision === 'approved') {
                $this->applyOvertimeToAttendance($overtime);
            }
            Audit::log('overtime.decided', $overtime, after: ['status' => $decision],
                reason: $note, actor: $actor);
        });

        return $overtime->fresh(['user', 'decider']);
    }

    public function ownLeave(User $user): Collection
    {
        return $this->ownDomainRows(LeaveRequest::class, $user);
    }

    public function ownOvertime(User $user): Collection
    {
        return $this->ownDomainRows(OvertimeRequest::class, $user);
    }

    protected function ownDomainRows(string $model, User $user): Collection
    {
        if (! $this->leaveAvailable()) {
            return collect();
        }

        try {
            return $model::query()->where('user_id', $user->id)
                ->with(['user', 'decider'])->orderByDesc('created_at')->limit(50)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    protected function assertDecidable(User $actor, string $status, string $decision, ?string $note = null): void
    {
        if (! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can decide this request.');
        }

        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw new \DomainException('Unknown decision: '.$decision);
        }

        if ($status !== 'pending') {
            throw new \DomainException('This request has already been decided.');
        }

        // V119: fallback path eo reject reason lagbe.
        if ($decision === 'rejected'
            && ($note === null || \App\Support\TextGuard::invisibleOnly($note))) {
            throw new \DomainException('Write the reason for rejecting.');
        }
    }

    /** V125: released month er leave/OT approve hole taka asto na. */
    protected function assertPayrollOpen($from, $to): void
    {
        if (! Schema::hasTable('payroll_runs') || ! $from) {
            return;
        }
        $start = Carbon::parse((string) $from)->startOfMonth();
        $end = Carbon::parse((string) ($to ?: $from))->startOfMonth();
        // Legacy ulta/huge range (2000-2037) hole hajar month
        // query loop hoto; leave max 62 din, tai 6 month er
        // beshi span mane date-i vul — clear error dao.
        if ($end->lt($start) || $start->diffInMonths($end) > 6) {
            throw new \DomainException(
                'Leave/overtime dates look wrong. Check the dates, then decide again.');
        }
        for ($m = $start->copy(); $m->lte($end); $m->addMonth()) {
            $run = \App\Models\PayrollRun::query()
                ->where('month', $m->format('Y-m'))
                ->whereRaw("LOWER(TRIM(status)) IN ('released','approved')")
                ->lockForUpdate()->first();
            // V138: approved run er pore OT/leave approve hole
            // taka kokhono asto na (generate sudhu agei pore).
            // Run draft e namiye dao — OM regenerate+approve
            // korlei OT/leave dhukbe. Released hole ager motoi block.
            if ($run && strtolower(trim((string) $run->status)) === 'approved') {
                $run->payslips()->whereRaw("LOWER(TRIM(status)) = 'approved'")
                    ->update(['status' => 'draft']);
                $run->forceFill(['status' => 'draft',
                    'approved_by' => null, 'approved_at' => null])->save();
                Audit::log('payroll.demoted', $run, before: ['status' => 'approved'],
                    after: ['status' => 'draft'],
                    reason: 'Leave/overtime approved after payroll approval; regenerate needed.');
                $run = null;
            }
            if ($run) {
                throw new \DomainException('Payroll for '.$m->format('Y-m')
                    .' is already released. Use a payslip adjustment or advance instead.');
            }
        }
    }

    protected function assertPayrollOpenForApproval(ApprovalRequest $approval): void
    {
        $payload = is_array($approval->payload) ? $approval->payload : [];
        if ($approval->type === 'leave' && ! empty($payload['leave_request_id'])) {
            $leave = LeaveRequest::find($payload['leave_request_id']);
            if ($leave) {
                $this->assertPayrollOpen($leave->from_date, $leave->to_date);
            }
        } elseif ($approval->type === 'overtime' && ! empty($payload['overtime_request_id'])) {
            $ot = OvertimeRequest::find($payload['overtime_request_id']);
            if ($ot) {
                $this->assertPayrollOpen($ot->work_date, $ot->work_date);
            }
        }
    }

    protected function linkedApproval(string $type, string $payloadKey, int $id): ?ApprovalRequest
    {
        if (! $this->available()) {
            return null;
        }

        try {
            return ApprovalRequest::query()->where('type', $type)
                ->where('payload->'.$payloadKey, $id)
                ->latest('id')->first();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Mirror an approval decision into its leave/overtime record. */
    protected function syncDomainRecord(User $actor, ApprovalRequest $approval, string $decision, ?string $note): void
    {
        if (! $this->leaveAvailable()) {
            return;
        }

        $payload = $approval->payload ?? [];

        // V94: payload er id onno karo record hole sync hobe na —
        // record er malik ar approval requester ek-i manush hote hobe.
        if ($approval->type === 'leave' && ! empty($payload['leave_request_id'])) {
            $leave = LeaveRequest::find($payload['leave_request_id']);
            if ($leave && $leave->status === 'pending'
                && (int) $leave->user_id === (int) $approval->requester_id) {
                $leave->update(['status' => $decision, 'decided_by' => $actor->id,
                    'decision_note' => $note]);
                if ($decision === 'approved') {
                    $this->markLeaveAttendance($leave);
                }
            }
        }

        if ($approval->type === 'overtime' && ! empty($payload['overtime_request_id'])) {
            $overtime = OvertimeRequest::find($payload['overtime_request_id']);
            if ($overtime && $overtime->status === 'pending'
                && (int) $overtime->user_id === (int) $approval->requester_id) {
                $overtime->update(['status' => $decision, 'decided_by' => $actor->id,
                    'decision_note' => $note]);
                if ($decision === 'approved') {
                    $this->applyOvertimeToAttendance($overtime);
                }
            }
        }
    }

    /**
     * Note column varchar(255): lomba check-in note er seshe
     * tag jog korle overflow e puro update fail hoto (catch
     * e chupchap), leave status-i boshto na. Tag rekhe
     * ager lekha chhoto koro.
     */
    protected function noteWithTag(?string $note, string $tag): string
    {
        $note = trim((string) $note);
        if (str_contains($note, $tag) && mb_strlen($note) <= 255) {
            return $note;
        }
        $combined = trim(($note !== '' ? $note.' · ' : '').$tag);
        if (mb_strlen($combined) <= 255) {
            return $combined;
        }
        $keep = 255 - mb_strlen(' · '.$tag);

        return rtrim(mb_substr($note, 0, max(0, $keep))).' · '.$tag;
    }

    /**
     * Approved leave marks attendance status leave for each date
     * (creating the day row when absent). A day already checked in
     * keeps its real times; the leave approval is noted instead of
     * rewriting worked history.
     */
    protected function markLeaveAttendance(LeaveRequest $leave): void
    {
        try {
            if (! Schema::hasTable('attendance_sessions')) {
                return;
            }

            $date = $leave->from_date->copy();
            $guard = 0;
            while ($date->lte($leave->to_date) && $guard < 62) {
                $session = AttendanceSession::query()
                    ->where('user_id', $leave->user_id)
                    ->whereDate('work_date', $date->toDateString())->first();

                if (! $session) {
                    AttendanceSession::create([
                        'user_id' => $leave->user_id,
                        'work_date' => $date->toDateString(),
                        'status' => AttendanceSession::LEAVE,
                        'note' => 'Approved leave #'.$leave->id,
                    ]);
                } elseif (! $session->check_in_at) {
                    // V111: note ekbar-i (re-approve e duplicate na).
                    $tag = 'Approved leave #'.$leave->id;
                    $session->update([
                        'status' => AttendanceSession::LEAVE,
                        'note' => $this->noteWithTag($session->note, $tag),
                    ]);
                } else {
                    $tag = 'Leave approved #'.$leave->id.' (checked in)';
                    if (! str_contains((string) $session->note, $tag)) {
                        $session->update([
                            'note' => $this->noteWithTag($session->note, $tag),
                        ]);
                    }
                }

                $date->addDay();
                $guard++;
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Approved overtime raises the day's overtime minutes when an
     * attendance row exists; Step 8 salary also reads the approved
     * overtime_requests rows directly, so no attendance row is faked.
     */
    protected function applyOvertimeToAttendance(OvertimeRequest $overtime): void
    {
        try {
            if (! Schema::hasTable('attendance_sessions')) {
                return;
            }

            $session = AttendanceSession::query()
                ->where('user_id', $overtime->user_id)
                ->whereDate('work_date', $overtime->work_date->toDateString())
                ->first();

            if ($session) {
                $session->update([
                    'overtime_minutes' => max((int) $session->overtime_minutes, (int) $overtime->minutes),
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
