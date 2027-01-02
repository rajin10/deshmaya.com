<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One tick on a shipment: export step or document checklist item. */
class ShipmentCheck extends Model
{
    protected $fillable = [
        'shipment_id', 'kind', 'item_key', 'is_done', 'note', 'done_by', 'done_at',
    ];

    protected function casts(): array
    {
        return ['is_done' => 'boolean', 'done_at' => 'datetime'];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function doneBy(): BelongsTo
    {
        // V157: actor soft-delete hole history te naam hariye jeto.
        return $this->belongsTo(User::class, 'done_by')->withTrashed();
    }
}
