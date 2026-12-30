<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Conversation: task thread, 1:1, team channel or broadcast (Step 6). */
class Conversation extends Model
{
    public const TYPES = ['task', 'direct', 'team', 'broadcast'];

    protected $fillable = ['type', 'title', 'task_id', 'created_by', 'last_message_at'];

    /** Broadcast announcement message id (transient, not a column). */
    public ?int $broadcastMessageId = null;

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'conversation_participants')
            ->withPivot(['role', 'last_read_at'])
            ->withTimestamps();
    }

    public function participantRows(): HasMany
    {
        return $this->hasMany(ConversationParticipant::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('created_at');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->latestOfMany();
    }

    /** V117: broadcast er asol ghoshona prothom message. */
    public function firstMessage(): HasOne
    {
        return $this->hasOne(Message::class)->oldestOfMany();
    }

    public function displayTitle(?User $viewer = null): string
    {
        if (filled($this->title)) {
            return $this->title;
        }

        if ($this->type === 'task') {
            return 'Task: '.($this->task?->title ?? 'Task thread');
        }

        if ($this->type === 'team') {
            return 'Team Channel';
        }

        if ($this->type === 'direct' && $viewer) {
            $other = $this->participants->firstWhere('id', '!=', $viewer->id);

            return $other?->name ?? 'Direct message';
        }

        return ucfirst($this->type);
    }
}
