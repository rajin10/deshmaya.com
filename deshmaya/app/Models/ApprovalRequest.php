<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One OM decision queue for sensitive actions (Step 7).
 * Payment/salary execution itself arrives in Step 8; this records the
 * request, payload and OM decision with audit.
 */
class ApprovalRequest extends Model
{
    public const TYPES = ['price', 'publish', 'payment', 'salary', 'leave', 'overtime', 'delete', 'role', 'other'];
    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $fillable = [
        'type', 'title', 'payload', 'requester_id', 'status',
        'decided_by', 'decision_note', 'decided_at',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array', 'decided_at' => 'datetime'];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id')->withTrashed(); // V171
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed(); // V171
    }

    public function typeLabel(): string
    {
        // V187: legacy ' Payment ' label e space/case thakto.
        return ucwords(str_replace('_', ' ',
            \App\Support\TextGuard::statusKey((string) $this->type)));
    }
}
