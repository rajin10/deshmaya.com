<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One assigned unit of work with its source-asset bundle (Step 5). */
class Task extends Model
{
    use SoftDeletes;

    public const STATUSES = ['new', 'accepted', 'in_progress', 'blocked', 'submitted', 'qa_review', 'approved', 'rework', 'cancelled'];
    // V195: blank status = new (V194) — count/monitor/load eo open.
    public const OPEN_STATUSES = ['new', 'accepted', 'in_progress', 'blocked', 'rework', ''];
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    protected static function booted(): void
    {
        // V131: legacy 'Submitted'/'Accepted' variant save hole
        // canonical status ei thakbe (QuoteRequest er motoi).
        static::saving(function (Task $task): void {
            $norm = \App\Support\TextGuard::statusKey((string) $task->status);
            if (in_array($norm, self::STATUSES, true)) {
                $task->status = $norm;
            }
        });
    }

    protected $fillable = [
        'title', 'brief', 'assigned_to', 'assigned_by', 'intake_item_id',
        'status', 'priority', 'planned_start_at', 'due_at', 'started_at',
        'submitted_at', 'completed_at', 'blocked_reason', 'proof_type',
        'proof_url', 'proof_path', 'proof_note', 'progress_percent', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'planned_start_at' => 'datetime', 'due_at' => 'datetime',
            'started_at' => 'datetime', 'submitted_at' => 'datetime',
            'completed_at' => 'datetime', 'progress_percent' => 'integer',
        ];
    }

    public function assignee(): BelongsTo
    {
        // V166: staff chole gele (soft-delete) QA queue/
        // task board e naam faka dekhato — reviewer er
        // motoi withTrashed, naam thakbe.
        return $this->belongsTo(User::class, 'assigned_to')
            ->withTrashed();
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed(); // V171
    }

    public function intakeItem(): BelongsTo
    {
        return $this->belongsTo(WorkIntakeItem::class, 'intake_item_id');
    }

    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class)->where('type', 'task');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(TaskAsset::class)->orderBy('sort');
    }

    public function checklist(): HasMany
    {
        return $this->hasMany(TaskChecklist::class)->orderBy('sort');
    }

    public function qaReviews(): HasMany
    {
        return $this->hasMany(QaReview::class)->orderBy('created_at');
    }

    public function isOverdue(): bool
    {
        // V208: unknown/blank legacy status board e New
        // (open) — overdue o dekhabe, padded variant shoho.
        $key = \App\Support\TextGuard::statusKey((string) $this->status);

        return $this->due_at && $this->due_at->isPast()
            && (in_array($key, self::OPEN_STATUSES, true)
                || ! in_array($key, self::STATUSES, true));
    }

    public function statusLabel(): string
    {
        // V147: legacy padded status label o porishkar.
        $key = \App\Support\TextGuard::statusKey((string) $this->status);

        return $key === '' ? 'New' : ucwords(str_replace('_', ' ', $key));
    }
}
