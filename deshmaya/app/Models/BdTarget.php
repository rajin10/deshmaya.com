<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** BD country enquiry target for one month (YYYY-MM). */
class BdTarget extends Model
{
    protected $fillable = ['country', 'month', 'target_enquiries', 'created_by'];

    protected function casts(): array
    {
        return ['target_enquiries' => 'integer'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
