<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quality check record: product, grade, defect note, pass/hold, score. */
class QualityCheck extends Model
{
    public const DECISIONS = ['pass', 'hold'];

    protected $fillable = [
        'shipment_id', 'product', 'grade', 'note', 'decision', 'score', 'checked_by',
    ];

    protected function casts(): array
    {
        return ['score' => 'integer'];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function checkedBy(): BelongsTo
    {
        // V157: actor soft-delete hole history te naam hariye jeto.
        return $this->belongsTo(User::class, 'checked_by')->withTrashed();
    }
}
