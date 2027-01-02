<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only audit history. Rows are never edited or deleted from the
 * dashboard; Operation Manager and Owner can view them.
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'actor_id',
        'action',
        'subject_type',
        'subject_id',
        'before',
        'after',
        'reason',
        'ip',
    ];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        // V146: deleted employee er history "System" hoye
        // jeto — actor naam thakbe, audit trail harabe na.
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
