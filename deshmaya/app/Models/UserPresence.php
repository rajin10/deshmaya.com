<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Passive presence signal (dashboard Step 3). Presence is NOT
 * attendance: it only says who is active in the dashboard now.
 */
class UserPresence extends Model
{
    protected $fillable = [
        'user_id',
        'status',
        'last_heartbeat_at',
        'last_activity_at',
        'current_path',
        'ip',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'last_heartbeat_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
