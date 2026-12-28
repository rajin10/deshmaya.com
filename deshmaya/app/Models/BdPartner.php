<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** BD partner/lead. No phone/email here — Sales owns buyer contact. */
class BdPartner extends Model
{
    public const TYPES = ['importer', 'wholesaler', 'ethnic_grocery', 'restaurant', 'distributor', 'other'];

    public const STATUSES = ['lead', 'talking', 'active', 'paused', 'closed'];

    protected $fillable = ['name', 'country', 'type', 'status', 'contact_note', 'created_by'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
