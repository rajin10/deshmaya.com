<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\ConversationParticipant;
use App\Models\Message;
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
    public function forUser(User $user): array
    {
        $manager = $this->isManager($user);
        $items = collect()
            ->merge($this->approvalItems($user, $manager))
            ->merge($this->qualityItems($manager))
            ->merge($this->taskItems($user, $manager))
            ->merge($this->missingCheckInItems($user, $manager))
            ->merge($this->missingUpdateItems($user, $manager))
            ->merge($this->urgentMessageItems($user))
            ->merge($this->intakeItems($manager))
            ->merge($this->moneyItems($manager))
            ->sortBy(fn (array $item) => [$item['severity'], -$item['age_minutes']])
            ->values();

        $counts = $items->countBy('type')->all();
        $counts['total'] = $items->count();

        return ['items' => $items, 'counts' => $counts, 'total' => $items->count()];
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

    protected function approvalItems(User $user, bool $manager): Collection
    {
        if (! app(ApprovalService::class)->available()) {
            return collect();
        }

        try {
            $query = ApprovalRequest::query()->where('status', 'pending')
                ->with('requester')->orderBy('created_at')->limit(50);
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
            ));
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    protected function qualityItems(bool $manager): Collection
    {
        if (! $manager) {
            return collect();
        }

        return app(QualityService::class)->queue()->take(50)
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
            ));
    }

    protected function taskItems(User $user, bool $manager): Collection
    {
        $tasks = app(TaskService::class);
        if (! $tasks->available()) {
            return collect();
        }

        try {
            $monitor = $tasks->todayMonitor();
            $items = collect();
            $own = fn (Task $task) => $manager || $task->assigned_to === $user->id;
            $link = $manager ? url('/operations/assign-board') : url('/operations/my-tasks');

            foreach ($monitor['overdue']->filter($own)->take(50) as $task) {
                $items->push($this->item('overdue', 'Overdue: '.$task->title,
                    ($task->assignee?->name ?? '').' · due '.$task->due_at?->diffForHumans(),
                    $task->due_at, 1, 'danger', $link,
                    $manager ? 'Act now' : 'Open task', $task->assignee?->name));
            }
            foreach ($monitor['blocked_long']->filter($own)->take(50) as $task) {
                $items->push($this->item('blocked', 'Blocked 4h+: '.$task->title,
                    $task->blocked_reason ?: ($task->assignee?->name ?? ''),
                    $task->updated_at, 1, 'danger', $link,
                    $manager ? 'Unblock' : 'Open task', $task->assignee?->name));
            }
            foreach ($monitor['not_started']->filter($own)->take(50) as $task) {
                $items->push($this->item('not_started', 'Not started: '.$task->title,
                    ($task->assignee?->name ?? '').' · planned '
                    .$task->planned_start_at?->diffForHumans(),
                    $task->planned_start_at, 3, 'warning', $link,
                    $manager ? 'Follow up' : 'Start work', $task->assignee?->name));
            }

            return $items;
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    protected function missingCheckInItems(User $user, bool $manager): Collection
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
                ->take(50)
                ->map(fn (User $member) => $this->item(
                    'missing_check_in',
                    $manager ? 'Not checked in: '.$member->name : 'You have not checked in today',
                    $member->designationLabel(),
                    $attendance->localNow()->startOfDay(),
                    2, 'warning', url('/operations/attendance'),
                    $manager ? 'Follow up' : 'Check in', $member->name));
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    protected function missingUpdateItems(User $user, bool $manager): Collection
    {
        $updates = app(DailyUpdateService::class);
        if (! $updates->available() || ! $updates->cutoffPassed()) {
            return collect();
        }

        return $updates->missingToday()
            ->filter(fn (User $member) => $manager || $member->id === $user->id)
            ->take(50)
            ->map(fn (User $member) => $this->item(
                'missing_daily_update',
                $manager ? 'Daily update missing: '.$member->name : 'Your daily update is missing',
                'Cut-off '.config('dashboard.attendance.daily_update_cutoff', '21:00').' passed',
                Carbon::now($updates->timezone())->startOfDay(),
                2, 'warning', url('/operations/daily-updates'),
                $manager ? 'Remind' : 'Submit update', $member->name));
    }

    /**
     * Truly unread urgent messages: participant rows only, so a direct
     * 1:1 the viewer is not part of never surfaces (Step 6 privacy).
     */
    protected function urgentMessageItems(User $user): Collection
    {
        try {
            if (! Schema::hasTable('messages')
                || ! Schema::hasTable('conversation_participants')) {
                return collect();
            }

            $participantRows = ConversationParticipant::query()
                ->where('user_id', $user->id)->get()->keyBy('conversation_id');
            if ($participantRows->isEmpty()) {
                return collect();
            }

            return Message::query()
                ->whereIn('conversation_id', $participantRows->keys())
                ->where('is_urgent', true)
                ->where(fn ($q) => $q->whereNull('sender_id')
                    ->orWhere('sender_id', '!=', $user->id))
                ->where('created_at', '>=', now()->subDays(7))
                ->with(['sender', 'conversation'])
                ->orderBy('created_at')->limit(100)->get()
                ->filter(function (Message $message) use ($participantRows): bool {
                    $lastRead = $participantRows->get($message->conversation_id)?->last_read_at;

                    return ! $lastRead || $message->created_at->gt($lastRead);
                })
                ->take(50)
                ->map(fn (Message $message) => $this->item(
                    'urgent_message',
                    'Urgent message: '.($message->conversation?->displayTitle($user) ?? 'Conversation'),
                    ($message->sender?->name ?? 'System').': '
                    .\Illuminate\Support\Str::limit((string) $message->body, 90),
                    $message->created_at, 1, 'danger',
                    url('/operations/inbox?conversation='.$message->conversation_id),
                    'Open thread', $message->sender?->name));
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    protected function intakeItems(bool $manager): Collection
    {
        if (! $manager || ! app(TaskService::class)->available()) {
            return collect();
        }

        try {
            return WorkIntakeItem::query()->where('status', 'new')
                ->orderBy('created_at')->limit(50)->get()
                ->map(fn (WorkIntakeItem $item) => $this->item(
                    'intake',
                    'New intake: '.$item->title,
                    ucwords(str_replace('_', ' ', $item->source))
                    .' · '.ucfirst($item->priority).' priority',
                    $item->created_at,
                    $item->priority === 'urgent' ? 1 : 3,
                    $item->priority === 'urgent' ? 'danger' : 'warning',
                    url('/operations/work-intake'),
                    'Organise + assign', null));
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }


    /** Step 8: payments due + payroll draft, OM only. */
    protected function moneyItems(bool $manager): Collection
    {
        if (! $manager) return collect();
        $items = collect();
        try {
            $payments = app(PaymentService::class);
            foreach ($payments->dueList()->take(20) as $payment) {
                $overdue = $payment->due_at && $payment->due_at->isPast();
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
                ));
            }
            $run = app(PayrollService::class)->currentRun();
            if ($run && in_array($run->status, ['draft', 'approved'], true)) {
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
    ): array {
        return [
            // Stable key so notification swipe read/working state
            // survives reloads for the same underlying item.
            // V100: meta carries diffForHumans ("59 minutes ago"
            // -> "1 hour ago"); key changed and read state was
            // lost. Relative time is not part of identity.
            'key' => $type.'-'.md5($title.'|'.preg_replace(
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
