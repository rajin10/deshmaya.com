<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Immutable quality decision on a submitted task (Step 7). */
class QaReview extends Model
{
    public const DECISIONS = ['approved', 'rework'];

    protected $fillable = [
        'task_id', 'reviewer_id', 'decision', 'score',
        'checklist', 'defect_reason', 'note',
    ];

    protected function casts(): array
    {
        return ['score' => 'integer', 'checklist' => 'array'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
