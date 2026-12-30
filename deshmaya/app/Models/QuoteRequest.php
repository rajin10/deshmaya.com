<?php

namespace App\Models;

use Database\Factories\QuoteRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['name', 'company', 'email', 'phone', 'country', 'product_id', 'product_name', 'quantity', 'unit', 'message', 'status', 'ip', 'user_agent', 'assigned_to', 'note', 'amount', 'currency', 'follow_up_at', 'buyer_type', 'closed_at'])]
class QuoteRequest extends Model
{
    public const STATUS_NEW = 'new';

    public const STATUS_REVIEWING = 'reviewing';

    public const STATUS_QUOTED = 'quoted';

    public const STATUS_CLOSED = 'closed';

    /** @use HasFactory<QuoteRequestFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => self::STATUS_NEW,
    ];

    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'quantity' => 'decimal:3',
            'assigned_to' => 'integer',
            'amount' => 'decimal:2',
            'follow_up_at' => 'date',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // V100: every close path (Sales, admin) stamps closed_at;
        // reopen clears it. Guarded for pre-migration databases.
        static::saving(function (QuoteRequest $quote) {
            try {
                if (! \Illuminate\Support\Facades\Schema::hasColumn(
                    'quote_requests', 'closed_at')) {
                    return;
                }
            } catch (\Throwable) {
                return;
            }
            // V125: legacy "Closed"/"closed " lock bypass korto.
            // V129: normalization ei isDirty('status') true kore
            // legacy closed e ajker closed_at stamp dito.
            $originalNorm = strtolower(trim((string) $quote->getOriginal('status')));
            $norm = strtolower(trim((string) $quote->status));
            if (in_array($norm, ['new', 'reviewing', 'quoted', 'closed'], true)) {
                $quote->status = $norm;
            }
            if ($quote->status === self::STATUS_CLOSED) {
                // V125: legacy closed (closed_at null) edit korlei
                // ajker closed_at boshe target credit barto.
                // Sudhu transition / notun row te stamp.
                if (! $quote->closed_at
                    && (! $quote->exists || $originalNorm !== self::STATUS_CLOSED)) {
                    $quote->closed_at = now();
                }
            } else {
                $quote->closed_at = null;
            }
        });
    }

    /** V125: case/space variant legacy status o closed. */
    public function isClosed(): bool
    {
        return strtolower(trim((string) $this->status)) === self::STATUS_CLOSED;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Sales owner handling this quote (Sales point 58). */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** Same assignee, BD naming. */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
