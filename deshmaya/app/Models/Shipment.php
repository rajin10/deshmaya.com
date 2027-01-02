<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Shipment row shared by Sales status view (point 87) and BD route
 * view. Sales fields: product/country/eta/note. BD fields:
 * product_name/origin/destination/departure_date/arrival_date.
 * Staff read; OM creates.
 */
class Shipment extends Model
{
    public const STATUSES = ['planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held'];

    /** Export operation steps, in order (Fahad, 30 Dec 2026). */
    public const STEPS = [
        'grading' => 'Grading',
        'packing' => 'Packing',
        'labelling' => 'Labelling',
        'documents' => 'Documents',
        'cold_chain' => 'Cold chain',
        'handover' => 'Handover',
    ];

    /** Document checklist — ready / not ready only, no licence claim. */
    public const DOCUMENTS = [
        'invoice' => 'Invoice',
        'packing_list' => 'Packing list',
        'phytosanitary' => 'Phytosanitary',
        'certificate_of_origin' => 'Certificate of origin',
        'bl_awb' => 'BL / AWB',
    ];

    protected $fillable = [
        'product', 'country', 'status', 'eta', 'note', 'created_by',
        'product_name', 'origin', 'destination',
        'departure_date', 'arrival_date',
    ];

    protected static function booted(): void
    {
        // product is NOT NULL (Sales migration ran first) while BD
        // rows only carry product_name. Keep both names in sync so
        // either creation path saves and both views show it.
        static::saving(function (Shipment $shipment): void {
            // V131: legacy 'Held'/'Packing ' save hole canonical.
            $norm = \App\Support\TextGuard::statusKey((string) $shipment->status);
            if (in_array($norm, self::STATUSES, true)) {
                $shipment->status = $norm;
            }
            if (! filled($shipment->product) && filled($shipment->product_name)) {
                $shipment->product = $shipment->product_name;
            }
            if (! filled($shipment->product_name) && filled($shipment->product)) {
                $shipment->product_name = $shipment->product;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'eta' => 'date',
            'departure_date' => 'date',
            'arrival_date' => 'date',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function checks(): HasMany
    {
        return $this->hasMany(ShipmentCheck::class);
    }

    public function qualityChecks(): HasMany
    {
        return $this->hasMany(QualityCheck::class);
    }

    public function statusLabel(): string
    {
        // V147: legacy padded status label o porishkar.
        return ucwords(str_replace('_', ' ', \App\Support\TextGuard::statusKey((string) $this->status)));
    }
}
