<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Own monthly closed-quote target (Sales point 88). */
class SalesTarget extends Model
{
    protected $fillable = ['user_id', 'month', 'target_quotes'];

    protected function casts(): array
    {
        return ['target_quotes' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
