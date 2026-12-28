<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** BD market note: market/competitor/fair/price/packaging/embassy/import_rule/visit/sample/meeting. */
class BdNote extends Model
{
    public const TYPES = [
        'market' => 'Market note',
        'competitor' => 'Competitor note',
        'fair' => 'Fair / exhibition',
        'price' => 'Price trend note',
        'packaging' => 'Packaging note',
        'embassy' => 'Embassy / trade office',
        'import_rule' => 'Import rule alert',
        'visit' => 'Buyer visit plan',
        'sample' => 'Sample tracker',
        'meeting' => 'Meeting note',
    ];

    public const STATUSES = ['open', 'planned', 'sent', 'received', 'done', 'closed'];

    protected $fillable = ['type', 'title', 'body', 'country', 'event_date', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['event_date' => 'date'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst(str_replace('_', ' ', (string) $this->type));
    }
}
