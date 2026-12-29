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

    public function request(User $requester, string $type, string $title, array $payload = []): ApprovalRequest
    {
        if (! $this->available()) {
            throw new \DomainException('Approvals are starting; database update pending.');
        }

        if (! in_array($type, ApprovalRequest::TYPES, true)) {
            throw new \DomainException('Unknown approval type: '.$type);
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
            return ApprovalRequest::query()->where('requester_id', $user->id)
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

        // V91: overlap leave double-count hoto — unpaid leave salary
        // theke duibar katto, attendance note o duplicate hoto.
        // Pending/approved overlap badha; rejected hole abar chaite pare.
        $overlap = LeaveRequest::where('user_id', $user->id)
            ->whereIn('status', ['pending', 'approved'])
            ->whereDate('from_date', '<=', $to)
            ->whereDate('to_date', '>=', $from)
            ->exists();
        if ($overlap) {
            throw new \DomainException('Leave already requested for these dates.');
        }

        return DB::transaction(function () use ($user, $data, $from, $to) {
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
        if (! $this->leaveAvailable() || ! $this->available()) {
            throw new \DomainException('Overtime requests are starting; database update pending.');
        }

        $minutes = (int) ($data['minutes'] ?? 0);
        if ($minutes <= 0 || $minutes > 1440) {
            throw new \DomainException('Overtime minutes must be between 1 and 1440.');
        }

        $workDate = Carbon::parse($data['work_date'])->toDateString();

        // V91: ek din e duplicate overtime approve hole salary te
        // minute jog hoye double taka asto. Pending/approved badha;
        // rejected hole abar chaite pare.
        $duplicate = OvertimeRequest::where('user_id', $user->id)
            ->whereIn('status', ['pending', 'approved'])
            ->whereDate('work_date', $workDate)
            ->exists();
        if ($duplicate) {
            throw new \DomainException('Overtime already requested for this date.');
        }

        return DB::transaction(function () use ($user, $data, $workDate, $minutes) {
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

        $this->assertDecidable($actor, $leave->status, $decision);
        DB::transaction(function () use ($actor, $leave, $decision, $note) {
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

        $this->assertDecidable($actor, $overtime->status, $decision);
        DB::transaction(function () use ($actor, $overtime, $decision, $note) {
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

    protected function assertDecidable(User $actor, string $status, string $decision): void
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
                    $session->update([
                        'status' => AttendanceSession::LEAVE,
                        'note' => trim(($session->note ? $session->note.' · ' : '')
                            .'Approved leave #'.$leave->id),
                    ]);
                } else {
                    $session->update([
                        'note' => trim(($session->note ? $session->note.' · ' : '')
                            .'Leave approved #'.$leave->id.' (checked in)'),
                    ]);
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
