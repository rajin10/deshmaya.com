<?php

namespace App\Services;

use App\Enums\StaffRole;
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

    /** V140: legacy casing; V197: blank status mane pending. */
    protected function normStatus(mixed $status): string
    {
        $key = \App\Support\TextGuard::statusKey((string) $status);

        return $key === '' ? 'pending' : $key;
    }

    /** V154: PayrollService canonicalMonthKey er motoi. */
    protected function canonicalMonthKey(?string $month): ?string
    {
        // V213: PayrollService moto monthKey fold age.
        $value = \App\Support\TextGuard::monthKey($month);
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})$/', $value, $m)
            && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return $m[1].'-'.str_pad($m[2], 2, '0', STR_PAD_LEFT);
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{4})$/', $value, $m)
            && (int) $m[1] >= 1 && (int) $m[1] <= 12) {
            return $m[2].'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
        }

        return null;
    }

    /** V157: attendance correction eo ek-i payroll lock. */
    public function assertPayrollOpenForDate($date): void
    {
        $this->assertPayrollOpen($date, $date);
    }

    /** V157: leave din e OT approve hole payroll duitai dito. */
    protected function assertNoLeaveOnDate(int $userId, string $date): void
    {
        $leave = LeaveRequest::where('user_id', $userId)
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending','','approved')")
            ->whereDate('from_date', '<=', $date)
            ->whereDate('to_date', '>=', $date)
            ->exists();
        if ($leave) {
            throw new \DomainException(
                'Leave is requested or approved on this date, so overtime cannot be approved for it.');
        }
    }

    /** V157: approved OT thaka date e leave approve holeo duitai asto. */
    protected function assertNoApprovedOvertime(int $userId, string $from, string $to): void
    {
        $overtime = OvertimeRequest::where('user_id', $userId)
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $to)
            ->exists();
        if ($overtime) {
            throw new \DomainException(
                'Approved overtime exists on these dates, so leave cannot be approved for them.');
        }
    }

    /** V137: role sorano user approval/leave/OT file korte parbe na. */
    protected function assertHasRole(User $user): void
    {
        // V155: Viewer read-only — leave/OT/generic approval
        // file o korte parbe na (admin exempt, V144 pattern).
        if ($user->isReadOnlyViewer()) {
            throw new \DomainException('Viewer account is read-only.');
        }
        if ($user->staffRole() === null && ! $user->is_admin) {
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

            // V197: blank pending dedupe eo dhora porbe.
            // V114: double submit e ek-i approval duibar queue te
            // jeto; ekta decide hole twin pending thakto. 2 minute
            // er hubohu ek pending thakle setai ferot.
            $existing = ApprovalRequest::query()
                ->where('requester_id', $requester->id)
                // V145: legacy ' Leave ' mirror dedupe e porto na.
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type').' = ?', [$type])
                ->where('title', $title)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending','')")
                ->where('created_at', '>=', now()->subMinutes(2))
                ->latest('id')->get() // V218: limit-5 e original baire pore duplicate hoto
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

    /** V160: leave/OT decide e subject user row lock —
     *  na hole concurrent leave+OT duitai approved hoto. */
    protected function lockSubject(?int $userId): void
    {
        if ($userId) {
            User::query()->whereKey($userId)->lockForUpdate()->first();
        }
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

        if ($this->normStatus($approval->status) !== 'pending') {
            throw new \DomainException('This approval has already been decided.');
        }

        return DB::transaction(function () use ($actor, $approval, $decision, $note) {
            // V102: stale model diye decided approval abar decide
            // hoto. Lock kore fresh status check korei decide.
            $approval = ApprovalRequest::whereKey($approval->id)
                ->lockForUpdate()->firstOrFail();
            if ($this->normStatus($approval->status) !== 'pending') {
                throw new \DomainException('This approval has already been decided.');
            }
            // V158: self-approval block (onno approver thakle).
            $this->assertNotSelfDecision($actor,
                $approval->requester_id !== null
                    ? (int) $approval->requester_id : null);
            // V119: reject reason sudhu JS e badha chilo — direct
            // POST e reason charai reject hoto, requester "—" dekhto.
            if ($decision === 'rejected'
                && ($note === null || \App\Support\TextGuard::invisibleOnly($note))) {
                throw new \DomainException('Write the reason for rejecting.');
            }
            // V160: cross-check er age subject lock.
            $this->lockSubject($approval->requester_id !== null
                ? (int) $approval->requester_id : null);
            // V125: released payroll month er leave/OT approve
            // hole taka kokhono asto na, keu janto na.
            if ($decision === 'approved') {
                // V163: ghost mirror (linked record nai / onno
                // karo) approve hole approval approved kintu
                // leave/OT pending theke jeto, payroll demote o
                // hoye jeto. Agei clear error; reject cholbe.
                $this->assertLinkedRecordForApproval($approval);
                $this->assertPayrollOpenForApproval($approval);
                // V157: pending leave + pending OT duitai approve
                // hole payroll leave deduction + OT pay duitai dito.
                $this->assertOtLeaveClearForApproval($approval);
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
            return ApprovalRequest::query()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending','')")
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
                // V145: legacy ' Leave ' mirror generic list eo asto.
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')." NOT IN ('leave', 'overtime')")
                ->with(['requester', 'decider'])
                ->orderByDesc('created_at')->limit($limit)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /** V188: My requests cap-50 silent chilo — total dao. */
    public function ownRequestsTotal(User $user): int
    {
        if (! $this->available()) {
            return 0;
        }

        try {
            return ApprovalRequest::query()->where('requester_id', $user->id)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')." NOT IN ('leave', 'overtime')")
                ->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    public function pendingCount(): int
    {
        if (! $this->available()) {
            return 0;
        }

        try {
            return ApprovalRequest::whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending','')")->count();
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
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending','','approved')")
                ->whereDate('from_date', '<=', $to)
                ->whereDate('to_date', '>=', $from)
                ->exists();
            if ($overlap) {
                throw new \DomainException('Leave already requested for these dates.');
            }
            // V157: approved OT er date e leave request nile
            // approve er somoy atke jeto — agei clear bolo.
            $this->assertNoApprovedOvertime($user->id, $from, $to);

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
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending','','approved')")
                ->whereDate('work_date', $workDate)
                ->exists();
            if ($duplicate) {
                throw new \DomainException('Overtime already requested for this date.');
            }
            // V157: leave din er OT request-i na (payroll duitai dito).
            $this->assertNoLeaveOnDate($user->id, $workDate);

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
        $approval = $this->linkedApproval('leave', 'leave_request_id', $leave->id, (int) $leave->user_id);
        // V197: blank mirror o pending — delegate; mirror-i na thakle na.
        if ($approval && $this->normStatus($approval->status) === 'pending') {
            $this->decide($actor, $approval, $decision, $note);

            return $leave->fresh(['user', 'decider']);
        }

        // V151: mirror already decided kintu leave pending
        // (desync) hole ulta decision chupchap save hoto,
        // queue ar record alada kotha bolto.
        $this->assertMirrorMatches($approval, $decision);

        // V111: stale model diye decided leave ulta hoto
        // (attendance mark theke jeto). Lock + fresh check.
        DB::transaction(function () use ($actor, $leave, $decision, $note) {
            $leave = LeaveRequest::whereKey($leave->id)->lockForUpdate()->firstOrFail();
            $this->lockSubject((int) $leave->user_id); // V160
            $this->assertDecidable($actor, $leave->status, $decision, $note);
            // V158: mirror chara direct path eo self-decision na.
            $this->assertNotSelfDecision($actor, (int) $leave->user_id);
            if ($decision === 'approved') {
                $this->assertPayrollOpen($leave->from_date, $leave->to_date);
                $this->assertNoApprovedOvertime((int) $leave->user_id,
                    $leave->from_date->toDateString(),
                    $leave->to_date->toDateString());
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
        $approval = $this->linkedApproval('overtime', 'overtime_request_id', $overtime->id, (int) $overtime->user_id);
        if ($approval && $this->normStatus($approval->status) === 'pending') {
            $this->decide($actor, $approval, $decision, $note);

            return $overtime->fresh(['user', 'decider']);
        }

        $this->assertMirrorMatches($approval, $decision);

        DB::transaction(function () use ($actor, $overtime, $decision, $note) {
            $overtime = OvertimeRequest::whereKey($overtime->id)->lockForUpdate()->firstOrFail();
            $this->lockSubject((int) $overtime->user_id); // V160
            $this->assertDecidable($actor, $overtime->status, $decision, $note);
            // V158: mirror chara direct path eo self-decision na.
            $this->assertNotSelfDecision($actor, (int) $overtime->user_id);
            if ($decision === 'approved') {
                $this->assertPayrollOpen($overtime->work_date, $overtime->work_date);
                $this->assertOvertimeApprovable($overtime);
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

    public function ownLeaveTotal(User $user): int
    {
        return $this->ownDomainTotal(LeaveRequest::class, $user);
    }

    public function ownOvertimeTotal(User $user): int
    {
        return $this->ownDomainTotal(OvertimeRequest::class, $user);
    }

    protected function ownDomainTotal(string $model, User $user): int
    {
        if (! $this->leaveAvailable()) {
            return 0;
        }

        try {
            return $model::query()->where('user_id', $user->id)->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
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

        if ($this->normStatus($status) !== 'pending') {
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
            // V148: padded legacy month (' 2026-12') exact
            // match e porto na — released month eo leave/OT
            // approve hoye taka hariye jeto. Sob matching run
            // dekho, released thaklei block (approved twin
            // age pele demote kore beriye jabe na).
            // V154: variant month ('2026/11') run TRIM match e
            // porto na — released month eo OT/leave approve
            // hoto. Canonical key diye milao, lock thakbei.
            // V161: draft run o lock — generate cholakale
            // decide/check-in wait korbe. V162: draft mane
            // released na; lock er pore allow, na hole
            // cholti month er draft ei sob check-in/leave
            // false "already released" e atke jeto.
            // V216: age sob month er run hydrate + lock hoto
            // (deadlock risk) — halka scan e matching id,
            // lock sudhu seguloi.
            $matchingIds = \App\Models\PayrollRun::query()
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('released','approved','draft')")
                ->orderBy('id')->get(['id', 'month'])
                ->filter(fn ($r) => $this->canonicalMonthKey($r->month)
                    === $m->format('Y-m'))->pluck('id');
            $monthRuns = \App\Models\PayrollRun::query()
                ->whereIn('id', $matchingIds)
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(fn ($r) => $this->canonicalMonthKey($r->month)
                    === $m->format('Y-m'))->values();
            if ($monthRuns->contains(
                    fn ($r) => $this->normStatus($r->status) === 'released')) {
                throw new \DomainException('Payroll for '.$m->format('Y-m')
                    .' is already released. Use a payslip adjustment or advance instead.');
            }
            // V138: approved run er pore OT/leave approve hole
            // taka kokhono asto na (generate sudhu agei pore).
            // Run draft e namiye dao — OM regenerate+approve
            // korlei OT/leave dhukbe.
            // V148: padded+canonical duita approved thakle
            // duitai demote, na hole ektay taka atke thakto.
            // V162: sudhu approved-i demote, draft twin e
            // haat/audit na.
            foreach ($monthRuns->filter(
                    fn ($r) => $this->normStatus($r->status) === 'approved')
                    as $approvedRun) {
                $approvedRun->payslips()->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                    ->update(['status' => 'draft']);
                $approvedRun->forceFill(['status' => 'draft',
                    'approved_by' => null, 'approved_at' => null])->save();
                Audit::log('payroll.demoted', $approvedRun, before: ['status' => 'approved'],
                    after: ['status' => 'draft'],
                    reason: 'Leave/overtime approved after payroll approval; regenerate needed.');
            }
        }
    }

    /**
     * V148: payload e array id ({"leave_request_id":[5]})
     * thakle find(array) Collection ferot dito, tarpor
     * property porte giye 500 — approval dead-end. Sudhu
     * int / digit-string id-i domain record, baki null.
     */
    protected function payloadId(array $payload, string $key): ?int
    {
        $value = $payload[$key] ?? null;
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value))) {
            $id = (int) trim($value);

            return $id > 0 ? $id : null;
        }

        return null;
    }

    /** V157: future OT / leave din er OT approve hobe na. */
    protected function assertOvertimeApprovable(OvertimeRequest $overtime): void
    {
        $workDate = $overtime->work_date->toDateString();
        if ($workDate > now('Asia/Dhaka')->toDateString()) {
            throw new \DomainException(
                'Overtime date is in the future. Approve it after the work date.');
        }
        $this->assertNoLeaveOnDate((int) $overtime->user_id, $workDate);
        // V158: absent/leave mark kora din er OT approve hole
        // payroll kaj charai OT taka dito. Age attendance
        // correction, tarpor OT decision.
        $markedOff = AttendanceSession::where('user_id', $overtime->user_id)
            ->whereDate('work_date', $workDate)
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('absent', 'leave')")
            ->exists();
        if ($markedOff) {
            throw new \DomainException(
                'Attendance is marked absent or leave on this date, so overtime cannot be approved. Correct attendance first if the person worked.');
        }
    }

    /**
     * V158: nijer request nije approve kora jabe na — kintu
     * onno eligible approver (active admin/OM) thaklei sudhu.
     * Actor-i ekmatro approver hole allow, na hole Fahad ekai
     * OM thakle sob request atke deadlock hoto.
     */
    protected function assertNotSelfDecision(User $actor, ?int $requesterId): void
    {
        if ($requesterId === null || (int) $actor->id !== $requesterId) {
            return;
        }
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
                'You cannot decide your own request. Another Operation Manager or admin must decide it.');
        }
    }

    /** V157: mirror decide eo OT/leave clear check. */
    protected function assertOtLeaveClearForApproval(ApprovalRequest $approval): void
    {
        $payload = is_array($approval->payload) ? $approval->payload : [];
        $type = \App\Support\TextGuard::statusKey((string) $approval->type);
        $leaveId = $this->payloadId($payload, 'leave_request_id');
        $overtimeId = $this->payloadId($payload, 'overtime_request_id');
        if ($type === 'leave' && $leaveId !== null) {
            $leave = LeaveRequest::find($leaveId);
            if ($leave) {
                $this->assertNoApprovedOvertime((int) $leave->user_id,
                    $leave->from_date->toDateString(),
                    $leave->to_date->toDateString());
            }
        } elseif ($type === 'overtime' && $overtimeId !== null) {
            $ot = OvertimeRequest::find($overtimeId);
            if ($ot) {
                $this->assertOvertimeApprovable($ot);
            }
        }
    }

    /** V163: linked leave/OT record thakte hobe, requester er-i. */
    protected function assertLinkedRecordForApproval(ApprovalRequest $approval): void
    {
        $payload = is_array($approval->payload) ? $approval->payload : [];
        $type = \App\Support\TextGuard::statusKey((string) $approval->type);
        $leaveId = $this->payloadId($payload, 'leave_request_id');
        $overtimeId = $this->payloadId($payload, 'overtime_request_id');
        // V164: payload e id-i na thakle (ba array/vul type)
        // V163 check skip hoye ghost mirror approve hoto —
        // approval approved, kintu leave/OT record nai.
        if ($type === 'leave') {
            $leave = $leaveId !== null
                ? LeaveRequest::find($leaveId) : null;
            if (! $leave
                || (int) $leave->user_id !== (int) $approval->requester_id) {
                throw new \DomainException(
                    'Linked leave record was not found for this requester. Refresh the page, then reject this stale request.');
            }
        } elseif ($type === 'overtime') {
            $overtime = $overtimeId !== null
                ? OvertimeRequest::find($overtimeId) : null;
            if (! $overtime
                || (int) $overtime->user_id !== (int) $approval->requester_id) {
                throw new \DomainException(
                    'Linked overtime record was not found for this requester. Refresh the page, then reject this stale request.');
            }
        }
    }

    protected function assertPayrollOpenForApproval(ApprovalRequest $approval): void
    {
        $payload = is_array($approval->payload) ? $approval->payload : [];
        // V145: legacy type casing/space e payroll-open guard
        // skip hoye released month eo leave approve hoto.
        $type = \App\Support\TextGuard::statusKey((string) $approval->type);
        $leaveId = $this->payloadId($payload, 'leave_request_id');
        $overtimeId = $this->payloadId($payload, 'overtime_request_id');
        if ($type === 'leave' && $leaveId !== null) {
            $leave = LeaveRequest::find($leaveId);
            if ($leave) {
                $this->assertPayrollOpen($leave->from_date, $leave->to_date);
            }
        } elseif ($type === 'overtime' && $overtimeId !== null) {
            $ot = OvertimeRequest::find($overtimeId);
            if ($ot) {
                $this->assertPayrollOpen($ot->work_date, $ot->work_date);
            }
        }
    }

    protected function linkedApproval(string $type, string $payloadKey, int $id, ?int $requesterId = null): ?ApprovalRequest
    {
        if (! $this->available()) {
            return null;
        }

        try {
            // V149: legacy string id ("5") JSON int match e
            // porto na — mirror pending theke jeto. payloadId
            // diye PHP te milao (int/string duitai).
            // V165: onno manush er forged mirror (V163) reject
            // kore queue clear korlei seta real record er
            // linked mirror hoye jeto — pore real leave/OT
            // approve-i hoto na ("already decided as
            // rejected"). Sudhu record malik er mirror-i
            // linked; forged ta ignore.
            return ApprovalRequest::query()
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type').' = ?', [$type])
                ->latest('id')->get()
                ->first(fn ($a) => $this->payloadId(
                        is_array($a->payload) ? $a->payload : [],
                        $payloadKey) === $id
                    && ($requesterId === null
                        || (int) $a->requester_id === $requesterId));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * V151: mirror decided thakle ek-i decision chara onno
     * decision hobe na — desync chupchap barbe na.
     */
    protected function assertMirrorMatches(
        ?ApprovalRequest $approval, string $decision): void
    {
        if (! $approval) {
            return;
        }
        $status = $this->normStatus($approval->status);
        if ($status !== 'pending' && $status !== $decision) {
            throw new \DomainException(
                'This request was already decided as '.$status
                .'. Refresh the page.');
        }
    }

    /** Mirror an approval decision into its leave/overtime record. */
    protected function syncDomainRecord(User $actor, ApprovalRequest $approval, string $decision, ?string $note): void
    {
        if (! $this->leaveAvailable()) {
            return;
        }

        $payload = is_array($approval->payload) ? $approval->payload : [];

        // V94: payload er id onno karo record hole sync hobe na —
        // record er malik ar approval requester ek-i manush hote hobe.
        // V145: legacy ' Leave '/' Overtime ' mirror approve
        // holeo domain record sync hoto na (pay/attendance bad).
        $type = \App\Support\TextGuard::statusKey((string) $approval->type);
        $leaveId = $this->payloadId($payload, 'leave_request_id');
        $overtimeId = $this->payloadId($payload, 'overtime_request_id');
        if ($type === 'leave' && $leaveId !== null) {
            $leave = LeaveRequest::find($leaveId);
            // V151: leave already decided (desync) hole mirror
            // decision chupchap ulta hoto — clear error, puro
            // transaction rollback.
            if ($leave
                && (int) $leave->user_id === (int) $approval->requester_id
                && $this->normStatus($leave->status) !== 'pending'
                && $this->normStatus($leave->status) !== $decision) {
                throw new \DomainException(
                    'Leave record was already decided as '
                    .$this->normStatus($leave->status)
                    .'. Refresh the page.');
            }
            if ($leave && $this->normStatus($leave->status) === 'pending'
                && (int) $leave->user_id === (int) $approval->requester_id) {
                $leave->update(['status' => $decision, 'decided_by' => $actor->id,
                    'decision_note' => $note]);
                if ($decision === 'approved') {
                    $this->markLeaveAttendance($leave);
                }
            } elseif ($leave && $decision === 'approved'
                && $this->normStatus($leave->status) === 'approved'
                && (int) $leave->user_id === (int) $approval->requester_id) {
                // V165: leave approved kintu mirror pending
                // (desync) — mirror approve korleo attendance
                // marking kokhono hoto na, absent theke jeto.
                // Marking idempotent, abar chalao.
                $this->markLeaveAttendance($leave);
            }
        }

        if ($type === 'overtime' && $overtimeId !== null) {
            $overtime = OvertimeRequest::find($overtimeId);
            if ($overtime
                && (int) $overtime->user_id === (int) $approval->requester_id
                && $this->normStatus($overtime->status) !== 'pending'
                && $this->normStatus($overtime->status) !== $decision) {
                throw new \DomainException(
                    'Overtime record was already decided as '
                    .$this->normStatus($overtime->status)
                    .'. Refresh the page.');
            }
            if ($overtime && $this->normStatus($overtime->status) === 'pending'
                && (int) $overtime->user_id === (int) $approval->requester_id) {
                $overtime->update(['status' => $decision, 'decided_by' => $actor->id,
                    'decision_note' => $note]);
                if ($decision === 'approved') {
                    $this->applyOvertimeToAttendance($overtime);
                }
            } elseif ($overtime && $decision === 'approved'
                && $this->normStatus($overtime->status) === 'approved'
                && (int) $overtime->user_id === (int) $approval->requester_id) {
                // V165: OT desync eo ek-i heal (max, idempotent).
                $this->applyOvertimeToAttendance($overtime);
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
            // V155: legacy >62 diner approved leave 62 dine
            // theme jeto — payroll puro leave-i katto, attendance
            // milto na. Puro length-i mark (366 dine simito).
            $guard = 0;
            while ($date->lte($leave->to_date) && $guard < 366) {
              // V171: ek diner race/unique error e baki din
              // chupchap bad jeto — proti din alada try.
              try {
                // V174: session lock chara porto — check-in
                // race e checked-in din leave diye overwrite
                // hoto. Caller er transaction ei lock; fresh
                // locked row er check_in_at diyei branch.
                $session = AttendanceSession::query()
                    ->where('user_id', $leave->user_id)
                    ->whereDate('work_date', $date->toDateString())
                    ->lockForUpdate()->first();

                if (! $session) {
                    AttendanceSession::firstOrCreate(
                        ['user_id' => $leave->user_id,
                            'work_date' => $date->toDateString()],
                        [
                        'user_id' => $leave->user_id,
                        'work_date' => $date->toDateString(),
                        'status' => AttendanceSession::LEAVE,
                        'note' => 'Approved leave #'.$leave->id,
                        ]);
                } elseif (! $session->check_in_at) {
                    // V111: note ekbar-i (re-approve e duplicate na).
                    // V156: legacy row te check-in charai
                    // check-out/worked minute thakle leave row
                    // teo theke jeto — report e leave dine
                    // worked minute jog hoto. Sob clear.
                    $tag = 'Approved leave #'.$leave->id;
                    // V157: orphan break theke jeto — pore check-in
                    // e "on break" + worked minute kata jeto.
                    if (Schema::hasTable('attendance_breaks')) {
                        $session->breaks()->delete();
                    }
                    $session->update([
                        'status' => AttendanceSession::LEAVE,
                        'check_out_at' => null,
                        'worked_minutes' => 0,
                        'overtime_minutes' => 0,
                        'break_minutes' => 0,
                        'late_minutes' => 0,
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

              } catch (\Throwable $e) {
                report($e);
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
