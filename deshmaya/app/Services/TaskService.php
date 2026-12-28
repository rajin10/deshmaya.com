<?php

namespace App\Services;

use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\TaskChecklist;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work intake + assign-with-source-assets + task flow (Step 5).
 *
 * Rules locked with Fahad: task + brief + source assets + template/SOP
 * + proof requirement travel together; a missing required asset blocks
 * assignment unless the Operation Manager overrides with a reason
 * (audit-logged). Blocked needs a reason, submitted needs proof,
 * approved/rework are OM decisions.
 */
class TaskService
{
    public function available(): bool
    {
        try {
            return Schema::hasTable('tasks') && Schema::hasTable('work_intake_items');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function isManager(?User $user): bool
    {
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    /**
     * Assign a task (optionally from an intake item) with its asset
     * bundle. $assets: list of [type,title,url,path,note,is_required].
     * $checklist: list of labels.
     *
     * @throws \DomainException when a required asset is missing and no
     *                          OM override reason is given.
     */
    public function assign(User $actor, array $data, array $assets = [], array $checklist = [], ?string $overrideReason = null): Task
    {
        $missing = $this->missingRequiredAssets($assets);

        if ($missing !== [] && ! filled($overrideReason)) {
            throw new \DomainException(
                'Missing required source asset(s): '.implode(', ', $missing)
                .'. Add the asset bundle or give an override reason.');
        }

        if ($missing !== [] && ! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can override a missing required asset.');
        }

        return DB::transaction(function () use ($actor, $data, $assets, $checklist, $missing, $overrideReason) {
            $task = Task::create([
                'title' => $data['title'],
                'brief' => $data['brief'] ?? null,
                'assigned_to' => $data['assigned_to'],
                'assigned_by' => $actor->id,
                'intake_item_id' => $data['intake_item_id'] ?? null,
                'status' => 'new',
                'priority' => in_array($data['priority'] ?? null, Task::PRIORITIES, true)
                    ? $data['priority'] : 'normal',
                'planned_start_at' => $data['planned_start_at'] ?? null,
                'due_at' => $data['due_at'] ?? null,
            ]);

            foreach (array_values($assets) as $i => $asset) {
                if (! filled($asset['title'] ?? null)) {
                    continue;
                }
                $task->assets()->create([
                    'type' => in_array($asset['type'] ?? null, \App\Models\TaskAsset::TYPES, true)
                        ? $asset['type'] : 'source_link',
                    'title' => $asset['title'],
                    'url' => $asset['url'] ?? null,
                    'path' => $asset['path'] ?? null,
                    'note' => $asset['note'] ?? null,
                    'is_required' => (bool) ($asset['is_required'] ?? false),
                    'sort' => $i,
                ]);
            }

            foreach (array_values($checklist) as $i => $label) {
                if (filled($label)) {
                    $task->checklist()->create(['label' => $label, 'sort' => $i]);
                }
            }

            if ($task->intake_item_id) {
                WorkIntakeItem::whereKey($task->intake_item_id)
                    ->update(['status' => 'assigned']);
            }

            // Step 6: task thread travels with the task (guarded).
            try {
                app(ConversationService::class)->systemMessage($task, $actor,
                    'Task assigned to '.($task->assignee?->name ?? 'team member')
                    .' by '.$actor->name.'. Source assets are attached to this task.');
            } catch (\Throwable $e) {
                report($e);
            }

            Audit::log('task.assigned', $task, after: [
                'assigned_to' => $task->assigned_to,
                'due_at' => $task->due_at?->toIso8601String(),
                'assets' => $task->assets()->count(),
                'missing_required' => $missing,
            ], reason: $overrideReason, actor: $actor);

            return $task->fresh(['assets', 'checklist', 'assignee']);
        });
    }

    /** @return array<int, string> titles of required-but-absent assets */
    public function missingRequiredAssets(array $assets): array
    {
        $present = collect($assets)->filter(
            fn ($a) => filled($a['url'] ?? null) || filled($a['path'] ?? null) || filled($a['note'] ?? null));

        $missing = collect($assets)
            ->filter(fn ($a) => ! empty($a['is_required']))
            ->reject(fn ($a) => filled($a['url'] ?? null) || filled($a['path'] ?? null) || filled($a['note'] ?? null))
            ->map(fn ($a) => $a['title'] ?? 'Untitled asset')
            ->values()->all();

        // A task with no source asset at all is not ready to assign.
        if ($present->isEmpty() && $missing === []) {
            $missing[] = 'Source asset bundle (at least one link/file/photo/SOP)';
        }

        return $missing;
    }

    /**
     * Move a task through the locked status flow with rule checks.
     * $data may carry reason, proof_url, proof_note, proof_type, progress.
     */
    public function transition(User $actor, Task $task, string $to, array $data = []): Task
    {
        if (! in_array($to, Task::STATUSES, true)) {
            throw new \DomainException('Unknown task status: '.$to);
        }

        $isAssignee = $task->assigned_to === $actor->id;
        $isManager = $this->isManager($actor);

        if (! $isAssignee && ! $isManager) {
            throw new \DomainException('You can only update your own tasks.');
        }

        if (in_array($to, ['approved', 'rework', 'cancelled', 'qa_review'], true) && ! $isManager) {
            throw new \DomainException('Only the Operation Manager can move a task to '.$to.'.');
        }

        $before = ['status' => $task->status];
        $changes = ['status' => $to];

        if ($to === 'blocked') {
            if (! filled($data['reason'] ?? null)) {
                throw new \DomainException('Blocked needs a reason.');
            }
            $changes['blocked_reason'] = $data['reason'];
        }

        if ($to === 'submitted') {
            $proofUrl = $data['proof_url'] ?? $task->proof_url;
            $proofNote = $data['proof_note'] ?? $task->proof_note;
            if (! filled($proofUrl) && ! filled($proofNote)) {
                throw new \DomainException('Submitted needs proof (link or note).');
            }
            $changes['proof_url'] = $proofUrl;
            $changes['proof_note'] = $proofNote;
            $changes['proof_type'] = $data['proof_type'] ?? $task->proof_type ?? 'link';
            $changes['submitted_at'] = now();
            $changes['progress_percent'] = 100;
        }

        if ($to === 'rework' && ! filled($data['reason'] ?? null)) {
            throw new \DomainException('Rework needs a reason.');
        }

        if ($to === 'in_progress') {
            $changes['started_at'] = $task->started_at ?? now();
            $changes['blocked_reason'] = null;
        }

        if ($to === 'approved') {
            $changes['completed_at'] = now();
            $changes['progress_percent'] = 100;
        }

        if (isset($data['progress'])) {
            $changes['progress_percent'] = max(0, min(100, (int) $data['progress']));
        }

        $task->update($changes);

        if ($to === 'approved' && $task->intake_item_id) {
            WorkIntakeItem::whereKey($task->intake_item_id)->update(['status' => 'done']);
        }

        // Step 6: status changes auto-post into the task thread.
        try {
            app(ConversationService::class)->systemMessage($task, $actor,
                $actor->name.' moved this task: '
                .ucwords(str_replace('_', ' ', $before['status'])).' -> '.$task->statusLabel().'.'
                .(filled($data['reason'] ?? null) ? ' Reason: '.$data['reason'] : ''));
        } catch (\Throwable $e) {
            report($e);
        }

        Audit::log('task.transition', $task, before: $before,
            after: ['status' => $to], reason: $data['reason'] ?? null, actor: $actor);

        return $task->fresh();
    }

    /** Tick / untick one checklist item. Assignee or OM only. */
    public function toggleChecklist(User $actor, TaskChecklist $item): TaskChecklist
    {
        $task = $item->task;
        if (! $task || ($task->assigned_to !== $actor->id && ! $this->isManager($actor))) {
            throw new \DomainException('You can only update your own checklist.');
        }
        if (in_array($task->status, ['approved', 'cancelled'], true)) {
            throw new \DomainException('This task is closed.');
        }
        $done = ! $item->is_done;
        $item->update([
            'is_done' => $done,
            'done_by' => $done ? $actor->id : null,
            'done_at' => $done ? now() : null,
        ]);
        $total = $task->checklist()->count();
        if ($total > 0 && ! in_array($task->status, ['submitted', 'qa_review'], true)) {
            $task->update(['progress_percent' => (int) round(
                $task->checklist()->where('is_done', true)->count() * 100 / $total)]);
        }
        Audit::log('task.checklist', $task, after: ['item' => $item->label, 'done' => $done], actor: $actor);

        return $item->fresh();
    }

    /** OM reassign / deadline / priority change, always audited. */
    public function reassign(User $actor, Task $task, array $data, ?string $reason = null): Task
    {
        if (! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can reassign tasks.');
        }

        $before = $task->only(['assigned_to', 'due_at', 'priority']);
        $changes = array_filter([
            'assigned_to' => $data['assigned_to'] ?? null,
            'due_at' => $data['due_at'] ?? null,
            'priority' => isset($data['priority']) && in_array($data['priority'], Task::PRIORITIES, true)
                ? $data['priority'] : null,
        ], fn ($v) => $v !== null);

        $task->update($changes);
        Audit::log('task.reassigned', $task, before: $before,
            after: $task->only(['assigned_to', 'due_at', 'priority']),
            reason: $reason, actor: $actor);

        return $task->fresh();
    }

    public function myTasks(User $user): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return Task::query()->where('assigned_to', $user->id)
                ->whereNotIn('status', ['approved', 'cancelled'])
                ->with(['assets', 'checklist'])
                ->orderByRaw('due_at IS NULL, due_at ASC')
                ->limit(100)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /** Current task per person for the live team constellation. */
    public function currentTaskByUser(): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return Task::query()
                ->whereIn('status', ['in_progress', 'accepted', 'blocked', 'rework', 'new'])
                ->orderByRaw("CASE status WHEN 'in_progress' THEN 0 WHEN 'blocked' THEN 1 WHEN 'accepted' THEN 2 WHEN 'rework' THEN 3 ELSE 4 END")
                ->orderByRaw('due_at IS NULL, due_at ASC')
                ->get()
                ->groupBy('assigned_to')
                ->map(fn (Collection $tasks) => $tasks->first());
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    public function openLoadByUser(): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return Task::query()->whereIn('status', Task::OPEN_STATUSES)
                ->selectRaw('assigned_to, COUNT(*) as total')
                ->groupBy('assigned_to')->pluck('total', 'assigned_to');
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /** Today monitor: overdue, blocked 4h+, due soon, not started. */
    public function todayMonitor(): array
    {
        $empty = ['overdue' => collect(), 'blocked_long' => collect(),
            'due_soon' => collect(), 'not_started' => collect(), 'timeline' => collect()];

        if (! $this->available()) {
            return $empty;
        }

        try {
            $open = Task::query()->whereIn('status', Task::OPEN_STATUSES)
                ->with('assignee')->orderByRaw('due_at IS NULL, due_at ASC')
                ->limit(200)->get();

            return [
                'overdue' => $open->filter(fn (Task $t) => $t->isOverdue())->values(),
                'blocked_long' => $open->filter(fn (Task $t) => $t->status === 'blocked'
                    && $t->updated_at && $t->updated_at->lt(now()->subHours(4)))->values(),
                'due_soon' => $open->filter(fn (Task $t) => $t->due_at
                    && $t->due_at->between(now(), now()->addHours(6)))->values(),
                'not_started' => $open->filter(fn (Task $t) => $t->status === 'new'
                    && $t->planned_start_at && $t->planned_start_at->isPast())->values(),
                'timeline' => $open->filter(fn (Task $t) => $t->due_at
                    && $t->due_at->isToday())->values(),
            ];
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }

    public function counts(): array
    {
        $zero = ['intake_open' => 0, 'overdue' => 0, 'blocked' => 0,
            'qa' => 0, 'submitted' => 0, 'moving' => 0];

        if (! $this->available()) {
            return $zero;
        }

        try {
            return [
                'intake_open' => WorkIntakeItem::whereIn('status', ['new', 'organised'])->count(),
                'overdue' => Task::whereIn('status', Task::OPEN_STATUSES)
                    ->whereNotNull('due_at')->where('due_at', '<', now())->count(),
                'blocked' => Task::where('status', 'blocked')->count(),
                'qa' => Task::whereIn('status', ['submitted', 'qa_review'])->count(),
                'submitted' => Task::where('status', 'submitted')->count(),
                'moving' => Task::whereIn('status', ['accepted', 'in_progress'])->count(),
            ];
        } catch (\Throwable $e) {
            report($e);

            return $zero;
        }
    }

    /** Intake river: open items grouped by source with oldest age. */
    public function intakeBySource(): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return WorkIntakeItem::query()
                ->whereIn('status', ['new', 'organised'])
                ->orderBy('created_at')->limit(300)->get()
                ->groupBy('source')
                ->map(fn (Collection $items, string $source) => [
                    'source' => $source,
                    'label' => ucwords(str_replace('_', ' ', $source)),
                    'count' => $items->count(),
                    'oldest' => $items->first()?->created_at,
                    'items' => $items->take(50),
                ])->values();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /**
     * Idempotently pull new website quote/contact submissions into
     * intake. Safe to call on every intake/overview load; guarded
     * pre-migration. Returns number created.
     */
    public function syncWebsiteIntake(): int
    {
        if (! $this->available()) {
            return 0;
        }

        $created = 0;

        try {
            // Batch the already-in-intake check: one query per source
            // instead of one exists() per submission on every load.
            $quotes = QuoteRequest::where('status', QuoteRequest::STATUS_NEW)
                ->orderBy('created_at')->limit(100)
                ->get(['id', 'product_name', 'company', 'name', 'country', 'quantity', 'unit', 'message']);
            $knownQuotes = WorkIntakeItem::where('linked_type', QuoteRequest::class)
                ->whereIn('linked_id', $quotes->pluck('id'))->pluck('linked_id')->flip();
            foreach ($quotes as $quote) {
                if ($knownQuotes->has($quote->id)) {
                    continue;
                }
                $created += $this->intakeOnce('quote', QuoteRequest::class, $quote->id, [
                    'title' => 'Quote request: '.($quote->product_name ?: 'Product')
                        .' — '.($quote->company ?: $quote->name),
                    'description' => trim(($quote->country ? $quote->country.' · ' : '')
                        .($quote->quantity ? $quote->quantity.' '.($quote->unit ?? '') : '')
                        .($quote->message ? "\n".$quote->message : '')),
                    'priority' => 'high',
                ]);
            }

            $messages = ContactMessage::where('status', ContactMessage::STATUS_NEW)
                ->orderBy('created_at')->limit(100)
                ->get(['id', 'subject', 'name', 'message']);
            $knownMessages = WorkIntakeItem::where('linked_type', ContactMessage::class)
                ->whereIn('linked_id', $messages->pluck('id'))->pluck('linked_id')->flip();
            foreach ($messages as $message) {
                if ($knownMessages->has($message->id)) {
                    continue;
                }
                $created += $this->intakeOnce('contact', ContactMessage::class, $message->id, [
                    'title' => 'Contact: '.($message->subject ?: $message->name),
                    'description' => $message->message,
                    'priority' => 'normal',
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $created;
    }

    protected function intakeOnce(string $source, string $type, int $id, array $data): int
    {
        $exists = WorkIntakeItem::where('linked_type', $type)
            ->where('linked_id', $id)->exists();

        if ($exists) {
            return 0;
        }

        WorkIntakeItem::create(array_merge($data, [
            'source' => $source, 'status' => 'new',
            'linked_type' => $type, 'linked_id' => $id,
        ]));

        return 1;
    }
}
