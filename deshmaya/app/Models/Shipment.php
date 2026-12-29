<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Shipment row shared by Sales status view (point 87) and BD route
 * view. Sales fields: product/country/eta/note. BD fields:
 * product_name/origin/destination/departure_date/arrival_date.
 * Staff read; OM creates.
 */
class Shipment extends Model
{
    public const STATUSES = ['planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held'];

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

    public function statusLabel(): string
    {
        return ucwords(str_replace('_', ' ', (string) $this->status));
    }
}
