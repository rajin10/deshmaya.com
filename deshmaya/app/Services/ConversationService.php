<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\Task;
use App\Models\User;
use App\Support\Audit;
use App\Support\LikeSearch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Conversation system (Step 6): task threads, 1:1, team channel,
 * OM broadcast with read receipts, mentions, attachments, pin,
 * urgent flag (surfaced in Step 7 action centre), message -> task.
 *
 * Access rule: participants can read/write. Operation Manager can
 * access every WORK channel (task / team / broadcast); a direct 1:1
 * stays between its two people unless the OM is one of them.
 * Guarded pre-migration: reads return empty, writes throw a clear
 * DomainException only when explicitly attempted via endpoints.
 */
class ConversationService
{
    public function available(): bool
    {
        try {
            return Schema::hasTable('conversations')
                && Schema::hasTable('conversation_participants')
                && Schema::hasTable('messages');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function isManager(?User $user): bool
    {
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    /** Active staff users (role set, not deactivated). */
    public function staffUsers(): Collection
    {
        try {
            return User::query()->whereNotNull('role')
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->orderBy('name')->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    public function managers(): Collection
    {
        return $this->staffUsers()->filter(fn (User $u) => $this->isManager($u))->values();
    }

    public function canAccess(?User $user, Conversation $conversation): bool
    {
        if (! $user || ! $this->available()) {
            return false;
        }

        $row = $conversation->participantRows()
            ->where('user_id', $user->id)->first();
        if ($row) {
            // V101/V102: OM thaka obosthay sob task thread e admin
            // participant hoye jay, markRead e member row o bane.
            // Demote holeo purono thread pore/likhte parto. Task
            // thread er jekono row sudhu manager hole, ba nijer
            // assign kora/pawa task hole cholbe.
            if ($conversation->type === 'task'
                && ! $this->isManager($user)) {
                $task = $conversation->task;

                return $task && in_array($user->id,
                    [$task->assigned_to, $task->assigned_by], true);
            }

            return true;
        }

        // OM sees every work channel; direct 1:1 stays private.
        return $this->isManager($user) && $conversation->type !== 'direct';
    }

    protected function assertAccess(User $user, Conversation $conversation): void
    {
        if (! $this->canAccess($user, $conversation)) {
            throw new \DomainException('You do not have access to this conversation.');
        }
    }

    protected function ensureParticipants(Conversation $conversation, array $userIds, array $adminIds = []): void
    {
        foreach (array_unique(array_filter($userIds)) as $id) {
            ConversationParticipant::firstOrCreate(
                ['conversation_id' => $conversation->id, 'user_id' => (int) $id],
                ['role' => in_array((int) $id, $adminIds, true) ? 'admin' : 'member']
            );
        }
    }

    /** One thread per task: assignee + assigner + every OM. */
    public function ensureTaskThread(Task $task): ?Conversation
    {
        if (! $this->available()) {
            return null;
        }

        try {
            $conversation = Conversation::firstOrCreate(
                ['type' => 'task', 'task_id' => $task->id],
                ['title' => 'Task: '.$task->title, 'created_by' => $task->assigned_by]
            );

            $managerIds = $this->managers()->pluck('id')->all();
            $this->ensureParticipants($conversation,
                array_merge([$task->assigned_to, $task->assigned_by], $managerIds),
                $managerIds);

            return $conversation->fresh(['participants', 'task']);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Idempotent 1:1 between two people. */
    public function directBetween(User $a, User $b): Conversation
    {
        $existing = Conversation::query()->where('type', 'direct')
            ->whereHas('participantRows', fn ($q) => $q->where('user_id', $a->id))
            ->whereHas('participantRows', fn ($q) => $q->where('user_id', $b->id))
            ->first();

        if ($existing) {
            return $existing->fresh(['participants']);
        }

        $conversation = Conversation::create([
            'type' => 'direct', 'created_by' => $a->id,
        ]);
        $this->ensureParticipants($conversation, [$a->id, $b->id]);

        return $conversation->fresh(['participants']);
    }

    /** Single team channel; membership syncs to active staff on open. */
    public function teamChannel(?User $actor = null): ?Conversation
    {
        if (! $this->available()) {
            return null;
        }

        try {
            $conversation = Conversation::firstOrCreate(
                ['type' => 'team'],
                ['title' => 'Team Channel', 'created_by' => $actor?->id]
            );
            $staff = $this->staffUsers();
            $this->ensureParticipants($conversation, $staff->pluck('id')->all(),
                $this->managers()->pluck('id')->all());

            return $conversation->fresh(['participants']);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * OM broadcast to all staff, one role, or selected people.
     * Read receipt = each participant's last_read_at vs message time.
     */
    public function broadcast(User $actor, string $audience, ?array $userIds, string $body, ?string $title = null, bool $urgent = false): Conversation
    {
        if (! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can broadcast.');
        }

        $recipients = match (true) {
            $audience === 'all' => $this->staffUsers(),
            $audience === 'users' => $this->staffUsers()->whereIn('id', $userIds ?? []),
            default => $this->staffUsers()->filter(
                fn (User $u) => $u->role?->value === $audience),
        };

        if ($recipients->isEmpty()) {
            throw new \DomainException('Broadcast audience is empty.');
        }

        return DB::transaction(function () use ($actor, $recipients, $body, $title, $urgent) {
            $conversation = Conversation::create([
                'type' => 'broadcast',
                'title' => $title ?: 'Announcement',
                'created_by' => $actor->id,
            ]);
            $this->ensureParticipants($conversation,
                array_merge([$actor->id], $recipients->pluck('id')->all()),
                [$actor->id]);

            $this->send($actor, $conversation, $body, [], $urgent);
            Audit::log('conversation.broadcast', $conversation, after: [
                'recipients' => $recipients->count(), 'urgent' => $urgent,
            ], actor: $actor);

            return $conversation->fresh(['participants', 'messages']);
        });
    }

    /**
     * Send a message. $attachments: UploadedFile list or stored
     * [path, original_name, mime, size] arrays (controller stores).
     */
    public function send(User $actor, Conversation $conversation, ?string $body, array $attachments = [], bool $urgent = false): Message
    {
        $this->assertAccess($actor, $conversation);

        if (! filled($body) && $attachments === []) {
            throw new \DomainException('Message needs text or an attachment.');
        }

        return DB::transaction(function () use ($actor, $conversation, $body, $attachments, $urgent) {
            $stored = [];
            foreach ($attachments as $attachment) {
                if ($attachment instanceof UploadedFile) {
                    $stored[] = [
                        'path' => $attachment->store('conversations/'.$conversation->id, 'public'),
                        'original_name' => $attachment->getClientOriginalName(),
                        'mime' => $attachment->getMimeType(),
                        'size' => $attachment->getSize(),
                    ];
                } elseif (is_array($attachment) && filled($attachment['path'] ?? null)) {
                    $stored[] = $attachment;
                }
            }

            $type = 'text';
            if ($stored !== []) {
                $type = str_starts_with((string) ($stored[0]['mime'] ?? ''), 'audio/')
                    ? 'voice' : 'file';
            }

            $message = Message::create([
                'conversation_id' => $conversation->id,
                'sender_id' => $actor->id,
                'body' => $body,
                'type' => $type,
                'is_urgent' => $urgent,
            ]);

            foreach ($stored as $file) {
                $message->attachments()->create($file);
            }

            $this->recordMentions($message, $conversation, (string) $body);

            $conversation->update(['last_message_at' => now()]);
            $this->markRead($actor, $conversation);

            return $message->fresh(['sender', 'attachments', 'mentions']);
        });
    }

    /** Auto-posted system line (task assigned / status changed). */
    public function systemMessage(Task $task, ?User $actor, string $body): ?Message
    {
        $conversation = $this->ensureTaskThread($task);
        if (! $conversation) {
            return null;
        }

        try {
            $message = Message::create([
                'conversation_id' => $conversation->id,
                'sender_id' => $actor?->id,
                'body' => $body,
                'type' => 'system',
            ]);
            $conversation->update(['last_message_at' => now()]);

            return $message;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @mentions by employee_code or name token, participants only. */
    protected function recordMentions(Message $message, Conversation $conversation, string $body): void
    {
        if (! str_contains($body, '@')) {
            return;
        }

        preg_match_all('/@([\p{L}\p{N}_-]+)/u', $body, $matches);
        $tokens = collect($matches[1] ?? [])->map(fn ($t) => mb_strtolower($t));
        if ($tokens->isEmpty()) {
            return;
        }

        foreach ($conversation->participants()->get() as $participant) {
            $names = collect([
                $participant->employee_code,
                Str::slug($participant->name),
                Str::before($participant->name, ' '),
            ])->filter()->map(fn ($n) => mb_strtolower((string) $n));

            if ($tokens->intersect($names)->isNotEmpty()
                && $participant->id !== $message->sender_id) {
                $message->mentions()->syncWithoutDetaching([$participant->id]);
            }
        }
    }

    public function markRead(User $user, Conversation $conversation): void
    {
        if (! $this->available()) {
            return;
        }

        try {
            ConversationParticipant::updateOrCreate(
                ['conversation_id' => $conversation->id, 'user_id' => $user->id],
                ['last_read_at' => now()]
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function unreadFor(User $user, Conversation $conversation): int
    {
        if (! $this->available()) {
            return 0;
        }

        try {
            $lastRead = $conversation->participantRows()
                ->where('user_id', $user->id)->value('last_read_at');

            return Message::where('conversation_id', $conversation->id)
                ->where(fn ($q) => $q->whereNull('sender_id')->orWhere('sender_id', '!=', $user->id))
                ->when($lastRead, fn ($q) => $q->where('created_at', '>', $lastRead))
                ->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    public function unreadCount(User $user): int
    {
        if (! $this->available()) {
            return 0;
        }

        try {
            return $this->inboxFor($user)->sum('unread_count');
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    public function urgentUnreadCount(User $user): int
    {
        if (! $this->available()) {
            return 0;
        }

        try {
            $ids = $this->accessibleIds($user);

            return Message::whereIn('conversation_id', $ids)
                ->where('is_urgent', true)
                ->where(fn ($q) => $q->whereNull('sender_id')->orWhere('sender_id', '!=', $user->id))
                ->where('created_at', '>=', now()->subDays(7))
                ->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** Conversation ids the user may read (participant, or OM work). */
    public function accessibleIds(User $user): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        $participantIds = ConversationParticipant::where('user_id', $user->id)
            ->with('conversation.task')->get()
            ->filter(function ($row) use ($user) {
                // V101/V102: demoted OM er inbox eo purono task
                // thread thakto, member row diyeo (canAccess er
                // motoi niyom, role jai hok).
                if ($this->isManager($user)
                    || $row->conversation?->type !== 'task') {
                    return true;
                }
                $task = $row->conversation->task;

                return $task && in_array($user->id,
                    [$task->assigned_to, $task->assigned_by], true);
            })
            ->pluck('conversation_id');

        if ($this->isManager($user)) {
            $workIds = Conversation::where('type', '!=', 'direct')->pluck('id');

            return $participantIds->merge($workIds)->unique()->values();
        }

        return $participantIds;
    }

    /**
     * Inbox list with unread counts, latest message, presence-ready
     * participants. Optional type filter + search over title/body.
     */
    public function inboxFor(User $user, ?string $type = null, ?string $search = null): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            $conversations = Conversation::query()
                ->whereIn('id', $this->accessibleIds($user))
                ->when($type, fn ($q) => $q->where('type', $type))
                ->when(filled($search), fn ($q) => $q->where(fn ($inner) => LikeSearch::apply($inner, 'title', $search)
                    ->orWhereHas('messages', fn ($m) => LikeSearch::apply($m, 'body', $search))))
                ->with(['participants.presence', 'task', 'latestMessage.sender'])
                ->orderByDesc('last_message_at')
                ->limit(100)->get();

            return $conversations->map(function (Conversation $conversation) use ($user) {
                $conversation->unread_count = $this->unreadFor($user, $conversation);

                return $conversation;
            });
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /** Permission-filtered message search. */
    public function search(User $user, string $query): Collection
    {
        if (! $this->available() || ! filled($query)) {
            return collect();
        }

        try {
            return LikeSearch::apply(
                Message::query()->whereIn('conversation_id', $this->accessibleIds($user)),
                'body',
                $query
            )
                ->with(['sender', 'conversation'])
                ->latest()->limit(50)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    public function togglePin(User $actor, Message $message): Message
    {
        $this->assertAccess($actor, $message->conversation);
        // V97: broadcast pawa keu OM announcement unpin korte
        // parto. Pin sudhu sender ba OM/admin.
        if ($message->sender_id !== $actor->id && ! $this->isManager($actor)) {
            throw new \DomainException('Only the sender or OM can pin this message.');
        }
        $message->update(['is_pinned' => ! $message->is_pinned]);
        Audit::log($message->is_pinned ? 'message.pinned' : 'message.unpinned',
            $message, actor: $actor);

        return $message->fresh();
    }

    public function editMessage(User $actor, Message $message, string $body): Message
    {
        // V94: system line (task assigned/status) sender nijeo
        // bodlate parbe na — history falsify hoto.
        if ($message->type === 'system') {
            throw new \DomainException('System messages cannot be changed.');
        }

        // V97: OM bypass e direct 1:1 (jekhane OM nai) messageo
        // edit hoto — privacy rule bhangto.
        $this->assertAccess($actor, $message->conversation);
        if ($message->sender_id !== $actor->id && ! $this->isManager($actor)) {
            throw new \DomainException('You can only edit your own messages.');
        }

        $before = ['body' => $message->body];
        $message->update(['body' => $body, 'edited_at' => now()]);
        Audit::log('message.edited', $message, before: $before,
            after: ['body' => $body], actor: $actor);

        return $message->fresh();
    }

    public function deleteMessage(User $actor, Message $message): void
    {
        if ($message->type === 'system') {
            throw new \DomainException('System messages cannot be changed.');
        }

        $this->assertAccess($actor, $message->conversation);
        if ($message->sender_id !== $actor->id && ! $this->isManager($actor)) {
            throw new \DomainException('You can only delete your own messages.');
        }

        Audit::log('message.deleted', $message,
            before: ['body' => $message->body], actor: $actor);
        $message->delete();
    }

    /** OM converts a message into an assigned task, message as source. */
    public function convertMessageToTask(User $actor, Message $message, int $assigneeId, ?string $dueAt = null, ?string $title = null): Task
    {
        if (! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can convert a message to a task.');
        }
        // V97: private direct message task brief e beriye jeto.
        $this->assertAccess($actor, $message->conversation);

        // V96: double submit / stale page e ek-i message theke duibar
        // task banto, dujon ke ek-i kaj assign hoye jeto.
        try {
            $already = \App\Models\AuditLog::where('action', 'message.converted_to_task')
                ->where('subject_type', Message::class)
                ->where('subject_id', $message->id)
                ->exists();
        } catch (\Throwable $e) {
            $already = false;
        }
        if ($already) {
            throw new \DomainException('Task already created from this message.');
        }

        $body = trim((string) $message->body);
        $task = app(TaskService::class)->assign($actor, [
            'title' => $title ?: Str::limit($body ?: 'Task from message', 80),
            'brief' => $body,
            'assigned_to' => $assigneeId,
            'due_at' => $dueAt,
            'priority' => $message->is_urgent ? 'urgent' : 'normal',
        ], [[
            'type' => 'source_link',
            'title' => 'Source message #'.$message->id,
            'note' => $body ?: 'See conversation thread',
            'is_required' => true,
        ]]);

        Audit::log('message.converted_to_task', $message,
            after: ['task_id' => $task->id, 'assigned_to' => $assigneeId], actor: $actor);

        $this->systemMessage($task, $actor,
            'Task created from message #'.$message->id.' by '.$actor->name.'.');

        return $task;
    }

    /** Read receipts for a broadcast: who read, who has not yet. */
    public function readReceipts(Conversation $conversation): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            $sentAt = $conversation->messages()->max('created_at');

            return $conversation->participantRows()->with('user')->get()
                ->map(fn (ConversationParticipant $row) => [
                    'user' => $row->user,
                    'read_at' => $row->last_read_at,
                    'has_read' => $row->last_read_at && $sentAt
                        && $row->last_read_at->gte(\Carbon\Carbon::parse($sentAt)),
                ]);
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /** Pinned broadcasts = announcements. */
    public function announcements(User $user): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return Message::query()
                ->whereIn('conversation_id', $this->accessibleIds($user))
                ->whereHas('conversation', fn ($q) => $q->where('type', 'broadcast'))
                ->where('is_pinned', true)
                ->with(['sender', 'conversation', 'attachments'])
                ->latest()->limit(50)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /** Latest unread messages for the Overview preview. */
    public function latestUnread(User $user, int $limit = 3): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return $this->inboxFor($user)
                ->filter(fn (Conversation $c) => $c->unread_count > 0)
                ->take($limit)
                ->map(fn (Conversation $c) => [
                    'conversation_id' => $c->id,
                    'title' => $c->displayTitle($user),
                    'type' => $c->type,
                    'unread' => $c->unread_count,
                    'last_body' => Str::limit((string) $c->latestMessage?->body, 90),
                    'last_sender' => $c->latestMessage?->sender?->name ?? 'System',
                    'urgent' => (bool) $c->latestMessage?->is_urgent,
                ])->values();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    public function roleOptions(): array
    {
        return collect(StaffRole::cases())
            ->mapWithKeys(fn (StaffRole $role) => [$role->value => $role->label()])
            ->all();
    }
}
