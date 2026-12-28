<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Aggregated public page views per path per day (no visitor data). */
class PageView extends Model
{
    protected $fillable = ['path', 'viewed_on', 'views'];

    protected function casts(): array
    {
        return ['viewed_on' => 'date', 'views' => 'integer'];
    }
}
