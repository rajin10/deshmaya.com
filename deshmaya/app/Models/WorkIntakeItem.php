<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Where work is needed, before it is organised/assigned (Step 5). */
class WorkIntakeItem extends Model
{
    public const SOURCES = ['quote', 'contact', 'buyer', 'product_gap', 'content', 'social', 'quality', 'payment', 'recurring', 'system', 'manual'];
    public const STATUSES = ['new', 'organised', 'assigned', 'done', 'dismissed'];

    protected $fillable = ['source', 'title', 'description', 'priority', 'status', 'linked_type', 'linked_id', 'due_at', 'created_by'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'linked_id' => 'integer'];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'intake_item_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['new', 'organised'], true);
    }
}
