<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One end-of-day update per person per Dhaka work date (Step 7). */
class DailyUpdate extends Model
{
    public const STATUSES = ['draft', 'submitted', 'approved', 'needs_correction'];

    protected $fillable = [
        'user_id', 'work_date', 'plan', 'done', 'blockers', 'tomorrow',
        'status', 'reviewed_by', 'review_note', 'submitted_at',
    ];

    protected function casts(): array
    {
        return ['work_date' => 'date', 'submitted_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isSubmitted(): bool
    {
        // V138: legacy casing o submitted dhora hobe.
        return in_array(\App\Support\TextGuard::statusKey((string) $this->status), ['submitted', 'approved', 'needs_correction'], true);
    }

    public function statusLabel(): string
    {
        // V147: legacy padded status label o porishkar.
        return ucwords(str_replace('_', ' ', \App\Support\TextGuard::statusKey((string) $this->status)));
    }
}
