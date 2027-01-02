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

    /** V192: last_read_message_id column ache kina (pre-migration guard). */
    public function hasReadIdColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Schema::hasColumn(
                    'conversation_participants', 'last_read_message_id');
            } catch (\Throwable $e) {
                $has = false;
            }
        }

        return $has;
    }

    /**
     * V192: joined participant row diye unread condition —
     * message id thakle id diye, na hole purono timestamp
     * rule. Ek-i second er message ar hariye jabe na.
     */
    public function unreadWhere($query): void
    {
        if ($this->hasReadIdColumn()) {
            $query->where(fn ($q) => $q
                ->where(fn ($w) => $w
                    ->whereNotNull('conversation_participants.last_read_message_id')
                    ->whereColumn('messages.id', '>',
                        'conversation_participants.last_read_message_id'))
                ->orWhere(fn ($w) => $w
                    ->whereNull('conversation_participants.last_read_message_id')
                    ->where(fn ($x) => $x
                        ->whereNull('conversation_participants.last_read_at')
                        ->orWhereColumn('messages.created_at', '>',
                            'conversation_participants.last_read_at'))));
        } else {
            $query->where(fn ($q) => $q
                ->whereNull('conversation_participants.last_read_at')
                ->orWhereColumn('messages.created_at', '>',
                    'conversation_participants.last_read_at'));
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
            // V129: role-null admin owner broadcast/picker e asto na.
            // V142: invalid legacy role picker/broadcast e ele
            // enum cast e Inbox 500 hoto; SQL ei valid role nao.
            // V190: legacy-role staff o broadcast/picker e.
            return User::query()
                ->where(fn ($q) => $q
                    ->where(fn ($staff) => $staff
                        ->withNormalizedRoles(StaffRole::cases()))
                    ->orWhere('is_admin', true))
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

    /** V120: role soriye neya / non-staff account er access nai. */
    public function isActiveStaff(?User $user): bool
    {
        return (bool) $user && $user->is_active !== false
            && ($user->staffRole() !== null || $user->is_admin);
    }

    public function canAccess(?User $user, ?Conversation $conversation): bool
    {
        // V131: orphan legacy message (conversation nai) edit/
        // delete e TypeError 500 hoto.
        if (! $user || ! $conversation || ! $this->available() || ! $this->isActiveStaff($user)) {
            return false;
        }

        // Legacy row te type/role case alada ('Direct',
        // 'Observer') hole exact match e private 1:1 manager
        // er kache khule jeto, observer o member hoye jeto.
        $type = \App\Support\TextGuard::statusKey((string) $conversation->type);
        $row = $conversation->participantRows()
            ->where('user_id', $user->id)->first();
        // V116: markRead e bana 'observer' row access dey na —
        // non-recipient manager demote hole purono broadcast
        // porte parto. Manager hole niche work-channel rule.
        // V131: manager er observer row direct thread eo access
        // dito (private 1:1 leak) — observer sobar jonnoi row
        // na; manager work-channel rule diyei dhukbe.
        if ($row && \App\Support\TextGuard::statusKey((string) $row->role) === 'observer') {
            $row = null;
        }
        if ($row) {
            // V101/V102: OM thaka obosthay sob task thread e admin
            // participant hoye jay, markRead e member row o bane.
            // Demote holeo purono thread pore/likhte parto. Task
            // thread er jekono row sudhu manager hole, ba nijer
            // assign kora/pawa task hole cholbe.
            if ($type === 'task'
                && ! $this->isManager($user)) {
                $task = $conversation->task;

                return $task && in_array($user->id,
                    [$task->assigned_to, $task->assigned_by], true);
            }

            return true;
        }

        // OM sees every work channel; direct 1:1 stays private.
        // Unknown/faka legacy type work channel dhora hobe na.
        return $this->isManager($user)
            && in_array($type, ['task', 'team', 'broadcast'], true);
    }

    protected function assertAccess(User $user, Conversation $conversation): void
    {
        if (! $this->canAccess($user, $conversation)) {
            throw new \DomainException('You do not have access to this conversation.');
        }
    }

    /** V155: Viewer read-only — service diyeo write na (admin exempt). */
    protected function assertNotViewer(User $user): void
    {
        if ($user->isReadOnlyViewer()) {
            throw new \DomainException('Viewer account is read-only.');
        }
    }

    protected function ensureParticipants(Conversation $conversation, array $userIds, array $adminIds = []): void
    {
        foreach (array_unique(array_filter($userIds)) as $id) {
            // V120: ekshathe first-open e firstOrCreate unique
            // hit kore 500 dito. insertOrIgnore + refetch.
            ConversationParticipant::insertOrIgnore([[
                'conversation_id' => $conversation->id,
                'user_id' => (int) $id,
                'role' => in_array((int) $id, $adminIds, true) ? 'admin' : 'member',
                'created_at' => now(), 'updated_at' => now(),
            ]]);
            $row = ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', (int) $id)->first();
            if (! $row) {
                continue;
            }
            // V116: age observer thakle asol member hisebe upgrade —
            // na hole access filter e atke thakto.
            // V131: legacy 'Observer' exact match e upgrade hoto na.
            if (\App\Support\TextGuard::statusKey((string) $row->role) === 'observer') {
                $row->update(['role' => in_array((int) $id, $adminIds, true) ? 'admin' : 'member']);
            }
        }
    }

    private function hasUniqueKey(): bool
    {
        try {
            return Schema::hasColumn('conversations', 'unique_key');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * V120: unique_key diye ekta-i conversation. Column na
     * thakle null (caller purono firstOrCreate e jabe).
     * Ekshathe create hole unique atkay, winner tai ferot.
     */
    private function uniqueConversation(string $key, array $attributes): ?Conversation
    {
        if (! $this->hasUniqueKey()) {
            return null;
        }
        $existing = Conversation::where('unique_key', $key)->first();
        if ($existing) {
            return $existing;
        }
        try {
            $conversation = new Conversation($attributes);
            $conversation->forceFill(['unique_key' => $key]);
            $conversation->save();

            return $conversation;
        } catch (\Illuminate\Database\QueryException $e) {
            $existing = Conversation::where('unique_key', $key)->first();
            if (! $existing) {
                throw $e;
            }

            return $existing;
        }
    }

    /** V120: purono (key chara) row te key stamp, parle. */
    private function stampUniqueKey(Conversation $conversation, string $key): void
    {
        if (! $this->hasUniqueKey() || filled($conversation->getAttribute('unique_key'))) {
            return;
        }
        try {
            $conversation->forceFill(['unique_key' => $key])->save();
        } catch (\Illuminate\Database\QueryException $e) {
            // Onno row age key niyeche; purono tai thakbe.
        }
    }

    /** One thread per task: assignee + assigner + every OM. */
    public function ensureTaskThread(Task $task): ?Conversation
    {
        if (! $this->available()) {
            return null;
        }

        try {
            // V120: purono thread age, na hole unique_key diye
            // ekta-i (concurrent first-open duplicate na).
            // V147: legacy ' Task '/' Team ' thread miss kore
            // duplicate thread banto, message bhag hoye jeto.
            $conversation = Conversation::query()->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')." = 'task'")
                ->where('task_id', $task->id)->orderBy('id')->first()
                ?? $this->uniqueConversation('task:'.$task->id, [
                    'type' => 'task', 'task_id' => $task->id,
                    // V105: lomba task title varchar(255) overflow.
                    'title' => mb_substr('Task: '.$task->title, 0, 255),
                    'created_by' => $task->assigned_by,
                ])
                ?? Conversation::firstOrCreate(
                    ['type' => 'task', 'task_id' => $task->id],
                    ['title' => mb_substr('Task: '.$task->title, 0, 255), 'created_by' => $task->assigned_by]
                );
            $this->stampUniqueKey($conversation, 'task:'.$task->id);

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
        // V145: legacy direct thread e A+B+C thakle A->B private
        // mone kore lekha C o porto; observer row wala thread o
        // match korto. Sudhu hubohu {A,B} member set-i 1:1.
        $pair = [min($a->id, $b->id), max($a->id, $b->id)];
        $isExactPair = function (Conversation $c) use ($pair): bool {
            $ids = $c->participantRows()->get()
                ->reject(fn ($r) => \App\Support\TextGuard::statusKey((string) $r->role) === 'observer')
                ->pluck('user_id')->map(fn ($i) => (int) $i)
                ->sort()->values()->all();

            return $ids === $pair;
        };
        $existing = Conversation::query()
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')." = 'direct'")
            ->whereHas('participantRows', fn ($q) => $q->where('user_id', $a->id))
            ->whereHas('participantRows', fn ($q) => $q->where('user_id', $b->id))
            ->orderBy('id')->get()
            ->first($isExactPair);

        $key = 'direct:'.$pair[0].':'.$pair[1];
        if ($existing) {
            $this->stampUniqueKey($existing, $key);

            return $existing->fresh(['participants']);
        }

        // V120: concurrent first-open e duita 1:1 banto.
        // V145: keyed row tai jodi 3-person legacy hoy, seta
        // ferot na — key chara notun exact pair banao (porer
        // bar uporer exact-pair khujai seta pabe).
        $conversation = $this->uniqueConversation($key, [
            'type' => 'direct', 'created_by' => $a->id,
        ]);
        if ($conversation && $conversation->participantRows()->exists()
            && ! $isExactPair($conversation)) {
            $conversation = Conversation::create([
                'type' => 'direct', 'created_by' => $a->id,
            ]);
        }
        $conversation ??= Conversation::create([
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
            $conversation = Conversation::query()->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')." = 'team'")
                ->orderBy('id')->first()
                ?? $this->uniqueConversation('team', [
                    'type' => 'team', 'title' => 'Team Channel',
                    'created_by' => $actor?->id,
                ])
                ?? Conversation::firstOrCreate(
                    ['type' => 'team'],
                    ['title' => 'Team Channel', 'created_by' => $actor?->id]
                );
            $this->stampUniqueKey($conversation, 'team');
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
                fn (User $u) => $u->staffRole()?->value === $audience),
        };

        if ($recipients->isEmpty()) {
            throw new \DomainException('Broadcast audience is empty.');
        }

        return DB::transaction(function () use ($actor, $recipients, $body, $title, $urgent) {
            // V112: double click / retry te ek broadcast duibar
            // jeto, sobai duita announcement peto. Actor lock kore
            // 2 minute er moddhe ek-i title/body/audience thakle
            // ager tai ferot (notun kore pathano hobe na).
            User::whereKey($actor->id)->lockForUpdate()->first();
            $wantedIds = collect([$actor->id])
                ->merge($recipients->pluck('id'))->unique()->sort()->values()->all();
            $recent = Conversation::query()->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')." = 'broadcast'")
                ->where('created_by', $actor->id)
                ->where('title', $title ?: 'Announcement')
                ->where('created_at', '>=', now()->subMinutes(2))
                ->latest('id')->get(); // V218: limit-5 e original baire pore duplicate hoto
            foreach ($recent as $candidate) {
                $first = $candidate->messages()->orderBy('id')->first();
                $firstBody = $first?->body;
                // V157: observer read-receipt row dedupe bhenge
                // dito — manager khullei double broadcast jeto.
                $participantIds = $candidate->participantRows()
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('COALESCE(role, \'\')')." != 'observer'")
                    ->pluck('user_id')->map(fn ($id) => (int) $id)
                    ->sort()->values()->all();
                // V114: urgent flag alada hole notun broadcast
                // (normal er por urgent pathale hariye jeto).
                if ($firstBody === $body && $participantIds === $wantedIds
                    && (bool) ($first?->is_urgent ?? false) === $urgent) {
                    $existing = $candidate->fresh(['participants', 'messages']);
                    $firstId = $candidate->messages()->orderBy('id')->value('id');
                    $existing->broadcastMessageId =
                        $firstId !== null ? (int) $firstId : null;

                    return $existing;
                }
            }

            $conversation = Conversation::create([
                'type' => 'broadcast',
                'title' => $title ?: 'Announcement',
                'created_by' => $actor->id,
            ]);
            $this->ensureParticipants($conversation,
                array_merge([$actor->id], $recipients->pluck('id')->all()),
                [$actor->id]);

            // V110: pin er jonno created message id rakha —
            // latest() nile instant reply pin hoye jeto.
            $message = $this->send($actor, $conversation, $body, [], $urgent);
            $conversation->broadcastMessageId = $message->id;
            Audit::log('conversation.broadcast', $conversation, after: [
                'recipients' => $recipients->count(), 'urgent' => $urgent,
            ], actor: $actor);

            $fresh = $conversation->fresh(['participants', 'messages']);
            $fresh->broadcastMessageId = $message->id;

            return $fresh;
        });
    }

    /**
     * Send a message. $attachments: UploadedFile list or stored
     * [path, original_name, mime, size] arrays (controller stores).
     */
    public function send(User $actor, Conversation $conversation, ?string $body, array $attachments = [], bool $urgent = false): Message
    {
        $this->assertNotViewer($actor);
        $this->assertAccess($actor, $conversation);

        // V125: ZWSP-only message blank bubble hoto.
        if ((! filled($body)
                || \App\Support\TextGuard::invisibleOnly($body))
            && $attachments === []) {
            throw new \DomainException('Message needs text or an attachment.');
        }

        // V118: UploadedFile ekhane store hole fail e orphan
        // file jome jeto; path mone rekhe catch e muche dao.
        // Array attachment caller er (controller cleanup kore).
        $uploadedPaths = [];
        try {
            return $this->sendInTransaction($actor, $conversation, $body, $attachments, $urgent, $uploadedPaths);
        } catch (\Throwable $e) {
            foreach ($uploadedPaths as $path) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    /** @param  array<int, string>  $uploadedPaths */
    protected function sendInTransaction(User $actor, Conversation $conversation, ?string $body, array $attachments, bool $urgent, array &$uploadedPaths): Message
    {
        return DB::transaction(function () use ($actor, $conversation, $body, $attachments, $urgent, &$uploadedPaths) {
            $stored = [];
            foreach ($attachments as $attachment) {
                if ($attachment instanceof UploadedFile) {
                    // V118: private local disk — public link e
                    // keu file pabe na, route diye access check.
                    $path = $attachment->store('conversations/'.$conversation->id, 'local');
                    // V134: store false hole faka message na.
                    if (! is_string($path) || $path === '') {
                        throw new \DomainException('File could not be saved. Try again.');
                    }
                    $uploadedPaths[] = $path;
                    $stored[] = [
                        'path' => $path,
                        'original_name' => mb_substr((string) $attachment->getClientOriginalName(), 0, 255), // V108: lomba naam varchar(255) overflow 500 + orphan file
                        'mime' => mb_substr((string) $attachment->getMimeType(), 0, 100),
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
        // V210: code e punctuation thakle ('DM-212;')
        // @DM-212 mention milto na — statusKey fold duidik ei.
        $tokens = collect($matches[1] ?? [])
            ->map(fn ($t) => \App\Support\TextGuard::statusKey($t));
        if ($tokens->isEmpty()) {
            return;
        }

        foreach ($conversation->participants()->get() as $participant) {
            $names = collect([
                $participant->employee_code,
                Str::slug($participant->name),
                Str::before($participant->name, ' '),
            ])->filter()->map(fn ($n) => \App\Support\TextGuard::statusKey((string) $n));

            if ($tokens->intersect($names)->isNotEmpty()
                && $participant->id !== $message->sender_id) {
                $message->mentions()->syncWithoutDetaching([$participant->id]);
            }
        }
    }

    /**
     * Mark read up to $upTo (default now). V112: inbox load er
     * pore asa message na dekhei read hoye jeto, ar purono
     * timestamp diye last_read_at pichiyeo jeto. Sudhu samne
     * egobe, $upTo er pore na.
     */
    public function markRead(User $user, Conversation $conversation, ?\Carbon\Carbon $upTo = null, ?int $upToMessageId = null): void
    {
        if (! $this->available()) {
            return;
        }

        try {
            // V197: future target read cursor future e niye
            // jeto — notun message o read dekhaito. Now te clamp.
            $now = now();
            $target = $upTo ?? $now;
            if ($target->gt($now)) {
                $target = $now;
            }
            // V192: ek-i second er porer message timestamp e
            // alada hoy na — dekhano sesh message id porjonto
            // read. Id na dile $target porjonto sesh message.
            // V197: id conversation er max er beshi hobe na.
            $readId = null;
            $maxId = null;
            if ($this->hasReadIdColumn()) {
                $max = Message::query()
                    ->where('conversation_id', $conversation->id)
                    ->max('id');
                $maxId = $max !== null ? (int) $max : null;
                $readId = $upToMessageId ?? Message::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('created_at', '<=', $target)
                    ->max('id');
                $readId = $readId !== null
                    ? max(0, min((int) $readId, $maxId ?? 0)) : null;
            }
            $row = ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $user->id)->first();
            if (! $row) {
                // V116: recipient na hoye porle (manager broadcast
                // dekhle) permanent member row banto — receipt e
                // asto, demote holeo access thakto. Observer row
                // sudhu last_read_at rakhe, access/receipt dey na.
                // role column string(20), 'observer' safe.
                ConversationParticipant::create(array_filter([
                    'conversation_id' => $conversation->id,
                    'user_id' => $user->id,
                    'role' => 'observer',
                    'last_read_at' => $target,
                    'last_read_message_id' => $readId,
                ], fn ($v) => $v !== null));
            } else {
                $updates = [];
                // V197: stored cursor future hole heal kore
                // clamped target e nambe; normal purono
                // target e sudhu samnei egobe (V112).
                if (! $row->last_read_at
                    || $row->last_read_at->lt($target)
                    || $row->last_read_at->gt($now)) {
                    $updates['last_read_at'] = $target;
                }
                if ($this->hasReadIdColumn()) {
                    $storedId = $row->last_read_message_id !== null
                        ? (int) $row->last_read_message_id : null;
                    if ($storedId !== null && $storedId > ($maxId ?? 0)) {
                        // Beyond-max heal: clamped read id te
                        // nambe (message na thakle null).
                        $updates['last_read_message_id'] = $readId;
                    } elseif ($readId !== null
                        && ($storedId ?? 0) < $readId) {
                        $updates['last_read_message_id'] = $readId;
                    }
                }
                if ($updates !== []) {
                    $row->update($updates);
                }
            }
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
            $row = $conversation->participantRows()
                ->where('user_id', $user->id)->first();
            $lastRead = $row?->last_read_at;
            // V192: id thakle id diyei — same-second message
            // unread thakbe.
            $lastReadId = $this->hasReadIdColumn()
                ? $row?->last_read_message_id : null;

            return Message::where('conversation_id', $conversation->id)
                ->where(fn ($q) => $q->whereNull('sender_id')->orWhere('sender_id', '!=', $user->id))
                ->when($lastReadId !== null,
                    fn ($q) => $q->where('id', '>', (int) $lastReadId))
                ->when($lastReadId === null && $lastRead,
                    fn ($q) => $q->where('created_at', '>', $lastRead))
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
            // V110: inboxFor limit(100) — 101st chat er unread
            // badge e asto na. Direct count, cap nai.
            $ids = $this->accessibleIds($user);
            if ($ids->isEmpty()) {
                return 0;
            }

            return Message::query()
                ->whereIn('messages.conversation_id', $ids)
                ->leftJoin('conversation_participants', function ($join) use ($user) {
                    $join->on('conversation_participants.conversation_id', '=', 'messages.conversation_id')
                        ->where('conversation_participants.user_id', '=', $user->id);
                })
                ->where(fn ($q) => $q->whereNull('messages.sender_id')
                    ->orWhere('messages.sender_id', '!=', $user->id))
                ->tap(fn ($q) => $this->unreadWhere($q))
                ->count();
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

            // V192: naam unread, kintu read urgent o count
            // hoto — participant row diye unread filter.
            return Message::query()
                ->leftJoin('conversation_participants', function ($join) use ($user) {
                    $join->on('conversation_participants.conversation_id', '=', 'messages.conversation_id')
                        ->where('conversation_participants.user_id', '=', $user->id);
                })
                ->whereIn('messages.conversation_id', $ids)
                ->where('messages.is_urgent', true)
                ->where(fn ($q) => $q->whereNull('messages.sender_id')
                    ->orWhere('messages.sender_id', '!=', $user->id))
                ->where('messages.created_at', '>=', now()->subDays(7))
                ->tap(fn ($q) => $this->unreadWhere($q))
                ->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** Conversation ids the user may read (participant, or OM work). */
    public function accessibleIds(User $user): Collection
    {
        if (! $this->available() || ! $this->isActiveStaff($user)) {
            return collect();
        }

        $participantIds = ConversationParticipant::where('user_id', $user->id)
            ->with('conversation.task')->get()
            ->filter(function ($row) use ($user) {
                // V116: observer row inbox e ane na (manager hole
                // work channel emnitei niche merge hoy).
                // V131: manager observer row diye direct thread
                // inbox eo asto (canAccess er motoi).
                if (\App\Support\TextGuard::statusKey((string) $row->role) === 'observer') {
                    return false;
                }
                // V101/V102: demoted OM er inbox eo purono task
                // thread thakto, member row diyeo (canAccess er
                // motoi niyom, role jai hok).
                if ($this->isManager($user)
                    || \App\Support\TextGuard::statusKey((string) $row->conversation?->type) !== 'task') {
                    return true;
                }
                $task = $row->conversation->task;

                return $task && in_array($user->id,
                    [$task->assigned_to, $task->assigned_by], true);
            })
            ->pluck('conversation_id');

        if ($this->isManager($user)) {
            // Legacy 'Direct' / unknown type manager inbox e na.
            $workIds = Conversation::query()
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')." IN ('task', 'team', 'broadcast')")
                ->pluck('id');

            return $participantIds->merge($workIds)->unique()->values();
        }

        return $participantIds;
    }

    /** Filtered inbox query shared by list + count (V112). */
    protected function inboxQuery(User $user, ?string $type = null, ?string $search = null)
    {
        return Conversation::query()
            ->whereIn('id', $this->accessibleIds($user))
            // V147: type filter legacy row lukiye dito.
            ->when($type, fn ($q) => $q->whereRaw(
                \App\Support\TextGuard::sqlStatusKey('type').' = ?', [\App\Support\TextGuard::normKey((string) $type)]))
            ->when(filled($search), fn ($q) => $q->where(fn ($inner) => LikeSearch::apply($inner, 'title', $search)
                ->orWhereHas('messages', fn ($m) => LikeSearch::apply($m, 'body', $search))));
    }

    /** V112: search/filter shoho asol total — "Showing X of Y". */
    public function inboxCount(User $user, ?string $type = null, ?string $search = null): int
    {
        if (! $this->available()) {
            return 0;
        }

        try {
            return $this->inboxQuery($user, $type, $search)->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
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
            $conversations = $this->inboxQuery($user, $type, $search)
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

    /**
     * V121: desired state pathale setai hobe — double submit /
     * stale tab e pin ulta hoye jeto na, already oi state
     * thakle no-op (false audit o na). Desired na dile ager
     * toggle-i (purono caller der jonno).
     */
    public function togglePin(User $actor, Message $message, ?bool $desired = null): Message
    {
        $this->assertNotViewer($actor);

        return DB::transaction(function () use ($actor, $message, $desired) {
            $fresh = Message::whereKey($message->id)->lockForUpdate()->first();
            if (! $fresh) {
                throw new \DomainException('This message is no longer available.');
            }
            $this->assertAccess($actor, $fresh->conversation);
            // V97: broadcast pawa keu OM announcement unpin korte
            // parto. Pin sudhu sender ba OM/admin.
            if ($fresh->sender_id !== $actor->id && ! $this->isManager($actor)) {
                throw new \DomainException('Only the sender or OM can pin this message.');
            }
            $target = $desired ?? ! $fresh->is_pinned;
            if ((bool) $fresh->is_pinned === $target) {
                return $fresh;
            }
            $fresh->update(['is_pinned' => $target]);
            Audit::log($target ? 'message.pinned' : 'message.unpinned',
                $fresh, actor: $actor);

            return $fresh->fresh();
        });
    }

    public function editMessage(User $actor, Message $message, string $body): Message
    {
        $this->assertNotViewer($actor);
        // V120: stale model diye delete kora / bodle jawa
        // message edit hoto. Lock kore fresh row tei sob check;
        // trashed/missing hole clear error.
        return DB::transaction(function () use ($actor, $message, $body) {
            $fresh = Message::whereKey($message->id)->lockForUpdate()->first();
            if (! $fresh) {
                throw new \DomainException('This message is no longer available.');
            }
            // V94: system line sender nijeo bodlate parbe na.
            // V144: legacy ' System ' casing o system-i.
            if (\App\Support\TextGuard::statusKey((string) $fresh->type) === 'system') {
                throw new \DomainException('System messages cannot be changed.');
            }
            // V97: OM bypass e direct 1:1 message edit hobe na.
            // V128: service eo own-only — OM onner message
            // bodle sender er namei rekhe dite parto.
            // (Delete e OM moderation thakbe, edit e na.)
            $this->assertAccess($actor, $fresh->conversation);
            if ($fresh->sender_id !== $actor->id) {
                throw new \DomainException('You can only edit your own messages.');
            }
            // V120: hubohu same body hole false audit / edited_at na.
            if ($fresh->body === $body) {
                return $fresh;
            }
            $before = ['body' => $fresh->body];
            $fresh->update(['body' => $body, 'edited_at' => now()]);
            // V171: edit e mention jog/bad — purono mention
            // theke jeto, notun mention asto na.
            if (Schema::hasTable('message_mentions')) {
                $fresh->mentions()->detach();
                $this->recordMentions($fresh, $fresh->conversation, $body);
            }
            Audit::log('message.edited', $fresh, before: $before,
                after: ['body' => $body], actor: $actor);

            return $fresh->fresh();
        });
    }

    public function deleteMessage(User $actor, Message $message): void
    {
        $this->assertNotViewer($actor);
        // V123: editMessage er motoi — lock kore fresh row
        // te system/access/sender abar check. Stale model
        // diye bodle jawa sender er message delete hoto,
        // double delete e duita audit o hoto. Trashed/
        // missing hole chupchap ferot (already deleted).
        $paths = DB::transaction(function () use ($actor, $message) {
            $fresh = Message::whereKey($message->id)
                ->lockForUpdate()->first();
            if (! $fresh) {
                return [];
            }
            // V144: legacy ' System ' casing o system-i.
            if (\App\Support\TextGuard::statusKey((string) $fresh->type) === 'system') {
                throw new \DomainException('System messages cannot be changed.');
            }
            $this->assertAccess($actor, $fresh->conversation);
            if ($fresh->sender_id !== $actor->id && ! $this->isManager($actor)) {
                throw new \DomainException('You can only delete your own messages.');
            }

            // V118: message delete hole attachment row + file o
            // jabe — age file public disk e theke jeto, link
            // janlei pora jeto. Row age (transaction), file pore;
            // legacy public file o muche dao.
            $paths = $fresh->attachments()->pluck('path')->all();
            $fresh->attachments()->delete();
            if (! $fresh->delete()) {
                return [];
            }
            // V123: audit sudhu sotti delete holei.
            Audit::log('message.deleted', $fresh,
                before: ['body' => $fresh->body], actor: $actor);

            return $paths;
        });
        foreach ($paths as $path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
            \Illuminate\Support\Facades\Storage::disk('public')->delete($path);
        }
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
        // V119: check lock chara chilo — duita tab alada assignee
        // dile duitai pass korto. Message row lock kore puro
        // convert transaction e (audit o vitorei).
        return DB::transaction(function () use ($actor, $message, $assigneeId, $dueAt, $title) {
        $message = Message::query()->whereKey($message->id)
            ->lockForUpdate()->firstOrFail();
        $already = \App\Models\AuditLog::where('action', 'message.converted_to_task')
            ->where('subject_type', Message::class)
            ->where('subject_id', $message->id)
            ->exists();
        if ($already) {
            throw new \DomainException('Task already created from this message.');
        }

        $body = trim((string) $message->body);
        // V125: message theke task e buyer contact raw jeto —
        // Sales/OM chara assignee hole mask (title shoho).
        $assignee = User::query()->whereKey($assigneeId)->first();
        $assigneeRole = $assignee?->staffRole();
        // V161: admin assignee keo mask hoto, direct assign e
        // raw dekhto — TaskService er moto admin contact dekhbe.
        $maskContact = ! $assignee?->is_admin
            && ! in_array($assigneeRole, [\App\Enums\StaffRole::OperationManager,
                \App\Enums\StaffRole::SalesManager], true);
        // V177: attachment naam assign er pore per-field mask
        // hoto — body 'buyer@' + file 'gmail.com.txt' jora
        // dile email beriye jeto. Naam agei tule ek-i split
        // check e dhukao, offender Hidden.
        $attachments = $message->attachments()->orderBy('id')->get();
        $attachmentTitles = [];
        foreach ($attachments as $i => $file) {
            $attachmentTitles['attach'.$i] =
                trim((string) $file->original_name) !== ''
                    ? mb_substr(trim((string) $file->original_name), 0, 255)
                    : 'Attachment '.($i + 1);
        }
        if ($maskContact) {
            $raw = ['title' => $title, 'body' => $body]
                + $attachmentTitles;
            $masked = [
                'title' => $title
                    ? \App\Support\ContactGuard::maskText($title) : $title,
                'body' => \App\Support\ContactGuard::maskText($body),
            ];
            foreach ($attachmentTitles as $key => $name) {
                $masked[$key] = \App\Support\ContactGuard::maskText($name);
            }
            // V148: title/body alada mask pass korleo duita
            // jora dile phone/email hoye jeto — assignee
            // task thekei contact baniye felto. Split hole
            // jora field gula Hidden.
            $splitMasked = \App\Support\ContactGuard::maskSplitRow(
                $raw, $masked);
            $title = $splitMasked['title'];
            $body = $splitMasked['body'];
            foreach ($attachmentTitles as $key => $name) {
                $attachmentTitles[$key] = $splitMasked[$key] ?? $name;
            }
        }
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

        // V173: attachment task e jeto na — attachment-only
        // message convert hole assignee file-i peto na (source
        // conversation eo access nai). File copy kore task
        // asset (share na — message delete hole task file
        // thakbe), download route diye pabe.
        foreach ($attachments as $i => $file) {
            // V177: naam uporei mask + split-check hoye geche.
            $assetTitle = $attachmentTitles['attach'.$i];
            $copied = null;
            if (filled($file->path)) {
                $target = 'task-assets/'.$task->id.'/'
                    .$file->id.'-'.basename((string) $file->path);
                foreach (['local', 'public'] as $disk) {
                    try {
                        if (\Illuminate\Support\Facades\Storage::disk($disk)
                                ->exists($file->path)) {
                            $contents = \Illuminate\Support\Facades\Storage::disk($disk)
                                ->get($file->path);
                            if ($contents !== null
                                && \Illuminate\Support\Facades\Storage::disk('local')
                                    ->put($target, $contents)) {
                                $copied = $target;
                            }
                            break;
                        }
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            }
            $task->assets()->create([
                'type' => $file->isImage() ? 'photo' : 'file',
                'title' => $assetTitle,
                'path' => $copied,
                'note' => $copied ? 'From message #'.$message->id
                    : 'Attachment file missing — ask the sender.',
                'is_required' => true,
                'sort' => $i + 1,
            ]);
        }

        Audit::log('message.converted_to_task', $message,
            after: ['task_id' => $task->id, 'assigned_to' => $assigneeId], actor: $actor);

        $this->systemMessage($task, $actor,
            'Task created from message #'.$message->id.' by '.$actor->name.'.');

        return $task;
        });
    }

    /** Read receipts for a broadcast: who read, who has not yet. */
    public function readReceipts(Conversation $conversation): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            // V112: max(created_at) nile keu reply dilei sobai
            // abar "unread" hoye jeto. Broadcast message tai
            // prothom; sender nije receipt total e thakbe na.
            $sentAt = $conversation->messages()->min('created_at');
            $sentId = $conversation->messages()->min('id');

            return $conversation->participantRows()->with('user')
                // V116: observer recipient na, receipt total e na.
                // V147: ' Observer ' dhuke jeto, null role bad jeto.
                ->where(fn ($q) => $q->whereNull('role')
                    ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('role')." != 'observer'"))
                ->when($conversation->created_by,
                    fn ($q) => $q->where('user_id', '!=', $conversation->created_by))
                ->get()
                ->map(fn (ConversationParticipant $row) => [
                    'user' => $row->user,
                    'read_at' => $row->last_read_at,
                    // V192: id thakle id diye — broadcast er
                    // ager same-second read e has_read hobe na.
                    'has_read' => $this->hasReadIdColumn()
                        && $row->last_read_message_id !== null && $sentId
                        ? (int) $row->last_read_message_id >= (int) $sentId
                        : (bool) ($row->last_read_at && $sentAt
                            && $row->last_read_at->gte(\Carbon\Carbon::parse($sentAt))),
                ]);
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /** V187: cap-50 silent chilo — total alada nao. */
    public function announcementsCount(User $user): int
    {
        if (! $this->available()) {
            return 0;
        }

        try {
            return $this->announcementsQuery($user)->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    protected function announcementsQuery(User $user)
    {
        return Message::query()
                ->whereIn('conversation_id', $this->accessibleIds($user))
                // V146: legacy ' Broadcast ' pinned holeo
                // Announcements e asto na (Inbox e dekha jeto).
                ->whereHas('conversation', fn ($q) => $q->whereRaw(
                    \App\Support\TextGuard::sqlStatusKey('type')." = 'broadcast'"))
                // V149: worker nijer broadcast reply pin kore
                // Announcement banate parto — sudhu broadcast
                // creator er pinned message-i announcement.
                ->whereExists(fn ($q) => $q->select(DB::raw(1))
                    ->from('conversations')
                    ->whereColumn('conversations.id', 'messages.conversation_id')
                    ->whereColumn('conversations.created_by', 'messages.sender_id'))
                ->where('is_pinned', true);
    }

    /** Pinned broadcasts = announcements. */
    public function announcements(User $user): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return $this->announcementsQuery($user)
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
            // V189: age inbox cap-100 er pore unread filter hoto —
            // 101st chat e unread thakle Overview faka dekhato.
            // Unread condition ekhon query tei: onner message,
            // ar participant row te oi message porjonto read na.
            $conversations = $this->inboxQuery($user)
                ->whereHas('messages', function ($m) use ($user) {
                    $m->where(fn ($q) => $q->whereNull('sender_id')
                            ->orWhere('sender_id', '!=', $user->id))
                        ->whereNotExists(function ($sub) use ($user) {
                            $sub->select(DB::raw(1))
                                ->from('conversation_participants')
                                ->whereColumn(
                                    'conversation_participants.conversation_id',
                                    'messages.conversation_id')
                                ->where('conversation_participants.user_id',
                                    $user->id)
                                // V192: id thakle id diye read,
                                // na hole timestamp rule.
                                ->where(fn ($w) => $this->hasReadIdColumn()
                                    ? $w->where(fn ($x) => $x
                                            ->whereNotNull('conversation_participants.last_read_message_id')
                                            ->whereColumn('conversation_participants.last_read_message_id',
                                                '>=', 'messages.id'))
                                        ->orWhere(fn ($x) => $x
                                            ->whereNull('conversation_participants.last_read_message_id')
                                            ->whereNotNull('conversation_participants.last_read_at')
                                            ->whereColumn('conversation_participants.last_read_at',
                                                '>=', 'messages.created_at'))
                                    : $w->whereNotNull('conversation_participants.last_read_at')
                                        ->whereColumn('conversation_participants.last_read_at',
                                            '>=', 'messages.created_at'));
                        });
                })
                ->with(['participants', 'latestMessage.sender'])
                ->orderByDesc('last_message_at')
                ->limit(max(1, $limit))->get();

            return $conversations
                ->map(fn (Conversation $c) => [
                    'conversation_id' => $c->id,
                    'title' => $c->displayTitle($user),
                    'type' => $c->type,
                    'unread' => $this->unreadFor($user, $c),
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
