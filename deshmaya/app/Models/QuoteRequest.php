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
            if ($quote->status === self::STATUS_CLOSED) {
                if (! $quote->closed_at) {
                    $quote->closed_at = now();
                }
            } else {
                $quote->closed_at = null;
            }
        });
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
