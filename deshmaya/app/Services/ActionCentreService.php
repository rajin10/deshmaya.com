<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\PayrollRun;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkIntakeItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Action Centre (Step 7): every real decision/action waiting, in one
 * severity + age sorted queue. Operation Manager sees the whole
 * operation; other staff see only their own actions. Each source is
 * guarded independently so a pre-migration table never breaks the page.
 *
 * Item shape: type, title, meta, age_label, age_minutes, severity
 * (1 = act now), tone, link, action_label, person.
 */
class ActionCentreService
{
    public function isManager(?User $user): bool
    {
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    /** @return array{items:Collection,counts:array<string,int>,total:int} */
    public function forUser(User $user, int $limit = 50): array
    {
        $manager = $this->isManager($user);
        // V115: mark-all boro limit diye dake — 50 cap er baire
        // item kokhono read hoto na, badge atke thakto.
        $items = collect()
            ->merge($this->approvalItems($user, $manager, $limit))
            ->merge($this->qualityItems($manager, $limit))
            ->merge($this->taskItems($user, $manager, $limit))
            ->merge($this->missingCheckInItems($user, $manager, $limit))
            ->merge($this->missingUpdateItems($user, $manager, $limit))
            ->merge($this->urgentMessageItems($user, $limit))
            ->merge($this->intakeItems($manager, $limit))
            ->merge($this->moneyItems($manager, $limit))
            ->sortBy(fn (array $item) => [$item['severity'], -$item['age_minutes']])
            ->values();

        $counts = $items->countBy('type')->all();

        // V112: proti source 50 cap — 55 approval thakleo badge
        // 50 bolto. Jekhane exact count shohoj, setai nao;
        // list cap ager motoi thakbe.
        foreach ($this->exactCounts($user, $manager) as $type => $exact) {
            if ($exact > ($counts[$type] ?? 0)) {
                $counts[$type] = $exact;
            }
        }
        $counts['total'] = array_sum($counts);

        return ['items' => $items, 'counts' => $counts, 'total' => $counts['total']];
    }

    /** Exact totals for capped sources (V112). @return array<string, int> */
    protected function exactCounts(User $user, bool $manager): array
    {
        $exact = [];
        try {
            $approvals = app(ApprovalService::class);
            if ($approvals->available()) {
                $exact['approval'] = $manager
                    ? $approvals->pendingCount()
                    : ApprovalRequest::where('status', 'pending')
                        ->where('requester_id', $user->id)->count();
            }
            // V114: overdue/blocked/not-started badge 50 cap e
            // atke thakto; exact scoped count nao.
            if (app(TaskService::class)->available()) {
                $scope = fn ($q) => $manager ? $q
                    : $q->where('assigned_to', $user->id);
                $exact['overdue'] = $scope(Task::query()
                    ->whereIn('status', Task::OPEN_STATUSES)
                    ->whereNotNull('due_at')->where('due_at', '<', now()))
                    ->count();
                $exact['blocked'] = $scope(Task::query()
                    ->where('status', 'blocked')
                    ->where('updated_at', '<', now()->subHours(4)))
                    ->count();
                $exact['not_started'] = $scope(Task::query()
                    ->where('status', 'new')
                    ->whereNotNull('planned_start_at')
                    ->where('planned_start_at', '<', now()))
                    ->count();
            }
            // V114: urgent unread exact — 100 purono read
            // urgent notun unread lukiye rakhto, count o
            // 50 te atke thakto.
            if (Schema::hasTable('messages')
                && Schema::hasTable('conversation_participants')) {
                $accessible = app(ConversationService::class)
                    ->accessibleIds($user);
                if ($accessible->isNotEmpty()) {
                    $exact['urgent_message'] = Message::query()
                        ->join('conversation_participants', function ($join) use ($user) {
                            $join->on('conversation_participants.conversation_id',
                                    '=', 'messages.conversation_id')
                                ->where('conversation_participants.user_id', $user->id);
                        })
                        ->whereIn('messages.conversation_id', $accessible)
                        ->where('messages.is_urgent', true)
                        ->where(fn ($q) => $q->whereNull('messages.sender_id')
                            ->orWhere('messages.sender_id', '!=', $user->id))
                        ->where('messages.created_at', '>=', now()->subDays(7))
                        ->where(fn ($q) => $q
                            ->whereNull('conversation_participants.last_read_at')
                            ->orWhereColumn('messages.created_at', '>',
                                'conversation_participants.last_read_at'))
                        ->count();
                }
            }
            // V116: missing check-in/update count 50 cap e atke
            // thakto. Manager = team total, staff = sudhu nijer.
            $attendance = app(AttendanceService::class);
            if ($manager) {
                $exact['missing_check_in'] = $attendance->missingCheckInCount();
            } elseif ($attendance->missingCheckInCount() > 0
                && $user->is_active !== false && $user->role !== null) {
                $ownSession = $attendance->todayFor($user);
                $exact['missing_check_in'] = (! $ownSession?->check_in_at
                    && $ownSession?->status !== \App\Models\AttendanceSession::LEAVE) ? 1 : 0;
            } else {
                $exact['missing_check_in'] = 0;
            }
            $exact['missing_daily_update'] = app(DailyUpdateService::class)
                ->missingCount($manager ? null : $user);
            if ($manager) {
                $exact['quality'] = app(QualityService::class)->queueCount();
                $exact['payment_due'] = app(PaymentService::class)->dueCount();
                // V120: payroll item list 3 te cap, badge o 3 te
                // atke thakto. Exact count nao.
                if (Schema::hasTable('payroll_runs')) {
                    $exact['payroll_draft'] = PayrollRun::query()
                        ->whereIn('status', ['draft', 'approved'])->count();
                }
                if (app(TaskService::class)->available()) {
                    // V117: organised (assign baki) o action queue te.
                    $exact['intake'] = WorkIntakeItem::whereIn('status', ['new', 'organised'])->count();
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $exact;
    }

    /** Counts only, for the Overview decision strip. */
    public function countsFor(User $user): array
    {
        $result = $this->forUser($user);

        return array_merge([
            'approval' => 0, 'quality' => 0, 'overdue' => 0, 'blocked' => 0,
            'not_started' => 0, 'missing_check_in' => 0,
            'missing_daily_update' => 0, 'urgent_message' => 0, 'intake' => 0,
            'payment_due' => 0, 'payroll_draft' => 0,
        ], $result['counts']);
    }

    protected function approvalItems(User $user, bool $manager, int $limit = 50): Collection
    {
        if (! app(ApprovalService::class)->available()) {
            return collect();
        }

        try {
            $query = ApprovalRequest::query()->where('status', 'pending')
                ->with('requester')->orderBy('created_at')->limit($limit);
            if (! $manager) {
                $query->where('requester_id', $user->id);
            }

            return $query->get()->map(fn (ApprovalRequest $approval) => $this->item(
                type: 'approval',
                title: ($manager ? 'Approve: ' : 'Waiting approval: ').$approval->title,
                meta: $approval->typeLabel().' · requested by '
                    .($approval->requester?->name ?? 'team member'),
                at: $approval->created_at,
                severity: in_array($approval->type, ['payment', 'salary'], true) ? 1 : 2,
                tone: 'warning',
                link: url('/operations/approvals'),
                actionLabel: $manager ? 'Decide' : 'View',
                person: $approval->requester?->name,
                entity: 'approval-'.$approval->id,
            ));
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    protected function qualityItems(bool $manager, int $limit = 50): Collection
    {
        if (! $manager) {
            return collect();
        }

        return app(QualityService::class)->queue($limit)->take($limit)
            ->map(fn (Task $task) => $this->item(
                type: 'quality',
                title: 'Quality review: '.$task->title,
                meta: 'Proof by '.($task->assignee?->name ?? 'team member'),
                at: $task->submitted_at ?? $task->updated_at,
                severity: 2,
                tone: 'warning',
                link: url('/operations/quality-review'),
                actionLabel: 'Review proof',
                person: $task->assignee?->name,
                entity: 'task-'.$task->id,
            ));
    }

    protected function taskItems(User $user, bool $manager, int $limit = 50): Collection
    {
        $tasks = app(TaskService::class);
        if (! $tasks->available()) {
            return collect();
        }

        try {
            // V118: non-manager er nijer task SQL scope ei,
            // 200/type cap er age — mark-all eo badge clear hobe.
            $monitor = $tasks->todayMonitor($manager ? null : $user);
            $items = collect();
            $own = fn (Task $task) => $manager || $task->assigned_to === $user->id;
            $link = $manager ? url('/operations/assign-board') : url('/operations/my-tasks');

            foreach ($monitor['overdue']->filter($own)->take($limit) as $task) {
                $items->push($this->item('overdue', 'Overdue: '.$task->title,
                    ($task->assignee?->name ?? '').' · due '.$task->due_at?->diffForHumans(),
                    $task->due_at, 1, 'danger', $link,
                    $manager ? 'Act now' : 'Open task', $task->assignee?->name, 'task-'.$task->id));
            }
            foreach ($monitor['blocked_long']->filter($own)->take($limit) as $task) {
                $items->push($this->item('blocked', 'Blocked 4h+: '.$task->title,
                    $task->blocked_reason ?: ($task->assignee?->name ?? ''),
                    $task->updated_at, 1, 'danger', $link,
                    $manager ? 'Unblock' : 'Open task', $task->assignee?->name, 'task-'.$task->id));
            }
            foreach ($monitor['not_started']->filter($own)->take($limit) as $task) {
                $items->push($this->item('not_started', 'Not started: '.$task->title,
                    ($task->assignee?->name ?? '').' · planned '
                    .$task->planned_start_at?->diffForHumans(),
                    $task->planned_start_at, 3, 'warning', $link,
                    $manager ? 'Follow up' : 'Start work', $task->assignee?->name, 'task-'.$task->id));
            }

            return $items;
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    protected function missingCheckInItems(User $user, bool $manager, int $limit = 50): Collection
    {
        $attendance = app(AttendanceService::class);
        if ($attendance->missingCheckInCount() <= 0) {
            return collect();
        }

        try {
            return $attendance->teamToday()
                ->filter(fn (User $member) => $member->is_active !== false
                    && ! $member->attendance_session?->check_in_at
                    && $member->attendance_status !== 'leave'
                    && ($manager || $member->id === $user->id))
                ->take($limit)
                ->map(fn (User $member) => $this->item(
                    'missing_check_in',
                    $manager ? 'Not checked in: '.$member->name : 'You have not checked in today',
                    $member->designationLabel(),
                    $attendance->localNow()->startOfDay(),
                    2, 'warning', url('/operations/attendance'),
                    $manager ? 'Follow up' : 'Check in', $member->name,
                    'user-'.$member->id.'-'.$attendance->localNow()->toDateString()));
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    protected function missingUpdateItems(User $user, bool $manager, int $limit = 50): Collection
    {
        $updates = app(DailyUpdateService::class);
        if (! $updates->available() || ! $updates->cutoffPassed()) {
            return collect();
        }

        return $updates->missingToday()
            ->filter(fn (User $member) => $manager || $member->id === $user->id)
            ->take($limit)
            ->map(fn (User $member) => $this->item(
                'missing_daily_update',
                $manager ? 'Daily update missing: '.$member->name : 'Your daily update is missing',
                'Cut-off '.config('dashboard.attendance.daily_update_cutoff', '21:00').' passed',
                Carbon::now($updates->timezone())->startOfDay(),
                2, 'warning', url('/operations/daily-updates'),
                $manager ? 'Remind' : 'Submit update', $member->name,
                'user-'.$member->id.'-'.Carbon::now($updates->timezone())->toDateString()));
    }

    /**
     * Truly unread urgent messages: participant rows only, so a direct
     * 1:1 the viewer is not part of never surfaces (Step 6 privacy).
     */
    protected function urgentMessageItems(User $user, int $limit = 50): Collection
    {
        try {
            if (! Schema::hasTable('messages')
                || ! Schema::hasTable('conversation_participants')) {
                return collect();
            }

            // V106: demoted OM er purono task-thread participant row
            // diye urgent preview beriye jeto (inbox bondho thakleo).
            // accessibleIds er niyom ei ekhaneo: task thread sudhu
            // manager ba nijer assign kora/pawa hole.
            $accessible = app(ConversationService::class)
                ->accessibleIds($user);
            $participantRows = ConversationParticipant::query()
                ->where('user_id', $user->id)
                ->whereIn('conversation_id', $accessible)
                ->get()->keyBy('conversation_id');
            if ($participantRows->isEmpty()) {
                return collect();
            }

            // V114: unread filter SQL ei — age 100 purono
            // read urgent notun unread lukiye rakhto.
            return Message::query()->select('messages.*')
                ->join('conversation_participants', function ($join) use ($user) {
                    $join->on('conversation_participants.conversation_id',
                            '=', 'messages.conversation_id')
                        ->where('conversation_participants.user_id', $user->id);
                })
                ->whereIn('messages.conversation_id', $participantRows->keys())
                ->where('messages.is_urgent', true)
                ->where(fn ($q) => $q->whereNull('messages.sender_id')
                    ->orWhere('messages.sender_id', '!=', $user->id))
                ->where('messages.created_at', '>=', now()->subDays(7))
                ->where(fn ($q) => $q
                    ->whereNull('conversation_participants.last_read_at')
                    ->orWhereColumn('messages.created_at', '>',
                        'conversation_participants.last_read_at'))
                ->with(['sender', 'conversation'])
                ->orderBy('messages.created_at')->limit($limit)->get()
                ->map(fn (Message $message) => $this->item(
                    'urgent_message',
                    'Urgent message: '.($message->conversation?->displayTitle($user) ?? 'Conversation'),
                    ($message->sender?->name ?? 'System').': '
                    .\Illuminate\Support\Str::limit((string) $message->body, 90),
                    $message->created_at, 1, 'danger',
                    url('/operations/inbox?conversation='.$message->conversation_id),
                    'Open thread', $message->sender?->name, 'message-'.$message->id));
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    protected function intakeItems(bool $manager, int $limit = 50): Collection
    {
        if (! $manager || ! app(TaskService::class)->available()) {
            return collect();
        }

        try {
            return WorkIntakeItem::query()->whereIn('status', ['new', 'organised'])
                ->orderBy('created_at')->limit($limit)->get()
                ->map(fn (WorkIntakeItem $item) => $this->item(
                    'intake',
                    ($item->status === 'organised' ? 'Assign intake: ' : 'New intake: ').$item->title,
                    ucwords(str_replace('_', ' ', $item->source))
                    .' · '.ucfirst($item->priority).' priority',
                    $item->created_at,
                    $item->priority === 'urgent' ? 1 : 3,
                    $item->priority === 'urgent' ? 'danger' : 'warning',
                    url('/operations/work-intake'),
                    ($item->status === 'organised' ? 'Assign now' : 'Organise + assign'), null, 'intake-'.$item->id));
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }


    /** Step 8: payments due + payroll draft, OM only. */
    protected function moneyItems(bool $manager, int $limit = 50): Collection
    {
        if (! $manager) return collect();
        $items = collect();
        try {
            $payments = app(PaymentService::class);
            foreach ($payments->dueList()->take(max(20, $limit)) as $payment) {
                // V108: due_at date-only (midnight UTC = sokal 6ta
                // Dhaka) — ajker due sokalei overdue dekhaito.
                $overdue = $payment->due_at
                    && $payment->due_at->toDateString() < now('Asia/Dhaka')->toDateString();
                $items->push($this->item(
                    type: 'payment_due',
                    title: 'Payment due: '.$payment->party_name,
                    meta: \App\Support\Money::format($payment->amount, $payment->currency).' · '.$payment->status,
                    at: $payment->due_at ?? $payment->created_at,
                    severity: $overdue ? 1 : 2,
                    tone: 'gold',
                    link: '/operations/payments',
                    actionLabel: 'Release',
                    person: $payment->party_name,
                    entity: 'payment-'.$payment->id,
                ));
            }
            // V117: ager month er unpaid payroll notun month
            // ele queue theke hariye jeto. Sob draft/approved
            // run (purono age) dekhabe.
            // V122: mark-all boro limit e sob payroll key
            // lagbe — display 3 tei thakbe, na hole 4+ run
            // thakle badge kokhono clear hoto na.
            $runs = Schema::hasTable('payroll_runs')
                ? PayrollRun::query()->whereIn('status', ['draft', 'approved'])
                    ->orderBy('month')->limit($limit > 50 ? $limit : 3)->get()
                : collect();
            foreach ($runs as $run) {
                $items->push($this->item(
                    type: 'payroll_draft',
                    title: 'Payroll '.$run->status.': '.$run->month,
                    meta: 'Total '.\App\Support\Money::format($run->total_net).' · release needs password',
                    at: $run->created_at,
                    severity: 2,
                    tone: 'gold',
                    link: '/operations/salary-payroll',
                    actionLabel: 'Open payroll',
                    person: null,
                    entity: 'run-'.$run->id.'-'.$run->status,
                ));
            }
        } catch (\Throwable $e) { return collect(); }
        return $items;
    }

    protected function item(
        string $type,
        string $title,
        string $meta,
        ?Carbon $at,
        int $severity,
        string $tone,
        string $link,
        string $actionLabel,
        ?string $person,
        ?string $entity = null,
    ): array {
        return [
            // Stable key so notification swipe read/working state
            // survives reloads for the same underlying item.
            // V100: meta carries diffForHumans ("59 minutes ago"
            // -> "1 hour ago"); key changed and read state was
            // lost. Relative time is not part of identity.
            // V115: entity id key — same title er duita item
            // ek key te ekta read hole duitai lukato; title/
            // reason edit hole read item abar unread hoto.
            'key' => $entity !== null ? $type.'-'.$entity
                : $type.'-'.md5($title.'|'.preg_replace(
                '/\b(?:in\s+)?\d+\s+(?:second|minute|hour|day|week|month|year)s?(?:\s+ago)?\b/i',
                '', $meta).'|'.($at?->timestamp ?? 0)),
            'type' => $type,
            'title' => $title,
            'meta' => trim($meta, " ·"),
            'age_label' => $at ? $at->diffForHumans() : '',
            'age_minutes' => $at ? max(0, (int) $at->diffInMinutes(now())) : 0,
            'severity' => $severity,
            'tone' => $tone,
            'link' => $link,
            'action_label' => $actionLabel,
            'person' => $person,
        ];
    }
}
