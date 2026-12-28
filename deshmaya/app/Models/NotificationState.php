<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Server notification read/working state, one row per user + item. */
class NotificationState extends Model
{
    public const READ = 'read';

    public const WORKING = 'working';

    protected $fillable = ['user_id', 'notification_key', 'state'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
