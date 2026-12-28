<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Own buyer greeting reminder (Sales point 98). */
class GreetingReminder extends Model
{
    public const TYPES = ['greeting', 'birthday', 'eid', 'new_year', 'festival', 'other'];

    protected $fillable = ['user_id', 'name', 'remind_on', 'type', 'note'];

    protected function casts(): array
    {
        return ['remind_on' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
