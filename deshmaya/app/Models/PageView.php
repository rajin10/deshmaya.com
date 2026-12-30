<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Aggregated public page views per path per day (no visitor data). */
class PageView extends Model
{
    protected $fillable = ['path', 'viewed_on', 'views'];

    protected function casts(): array
    {
        // date:Y-m-d — plain 'date' cast stored 'Y-m-d 00:00:00'
        // in sqlite, so today's row fell outside the
        // viewed_on <= today window on the BD page.
        return ['viewed_on' => 'date:Y-m-d', 'views' => 'integer'];
    }
}
