<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One source asset in a task bundle: link/file/photo/brand/template/SOP. */
class TaskAsset extends Model
{
    public const TYPES = ['source_link', 'file', 'photo', 'brand', 'template', 'sop', 'example', 'claim_note', 'proof_requirement', 'brief'];

    protected $fillable = ['task_id', 'type', 'title', 'url', 'path', 'note', 'is_required', 'sort'];

    protected function casts(): array
    {
        return ['is_required' => 'boolean'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** A required asset is present only with a link, file or usable note. */
    public function isPresent(): bool
    {
        return filled($this->url) || filled($this->path) || filled($this->note);
    }
}
