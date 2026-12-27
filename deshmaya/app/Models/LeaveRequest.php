<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Leave request feeding attendance + Step 8 salary (Step 7). */
class LeaveRequest extends Model
{
    public const TYPES = ['casual', 'sick', 'earned', 'unpaid', 'other'];
    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $fillable = [
        'user_id', 'type', 'from_date', 'to_date', 'reason',
        'status', 'decided_by', 'decision_note',
    ];

    protected function casts(): array
    {
        return ['from_date' => 'date', 'to_date' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function days(): int
    {
        return $this->from_date && $this->to_date
            ? (int) $this->from_date->diffInDays($this->to_date) + 1
            : 0;
    }
}
