<?php

namespace App\Models;

use Database\Factories\ContactMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'company', 'country', 'email', 'phone', 'products', 'subject', 'message', 'status', 'ip', 'user_agent', 'read_at', 'handled_by'])]
class ContactMessage extends Model
{
    public const STATUS_NEW = 'new';

    public const STATUS_READ = 'read';

    public const STATUS_REPLIED = 'replied';

    /** @use HasFactory<ContactMessageFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => self::STATUS_NEW,
        // subject NOT NULL; public form derives it from products,
        // other creation paths get the same fallback as the
        // contact controller instead of a DB error.
        'subject' => 'Contact inquiry',
    ];

    protected static function booted(): void
    {
        // V125: legacy "Replied" lock bypass korto.
        static::saving(function (ContactMessage $contact) {
            $norm = strtolower(trim((string) $contact->status));
            if (in_array($norm, ['new', 'read', 'replied'], true)) {
                $contact->status = $norm;
            }
        });
    }

    public function handler(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function isReplied(): bool
    {
        return strtolower(trim((string) $this->status)) === self::STATUS_REPLIED;
    }

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
        ];
    }
}
