<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V209: market wording alignment. The default meta description (also
 * used in Organization schema) moves from present-tense "exports ...
 * in the UK and Europe, Malaysia and Saudi Arabia" to focus wording
 * with inquiries welcome elsewhere, trimmed to <=160 chars.
 * Only the exact previous default is replaced; a value Fahad has
 * customised in admin is left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        DB::table('settings')
            ->where('group', 'seo')
            ->where('key', 'default_description')
            ->where('value', 'Desh Maya exports fresh Bangladeshi vegetables and fruits for importers, wholesalers, ethnic groceries and South Asian restaurants in the UK and Europe, Malaysia and Saudi Arabia.')
            ->update([
                'value' => 'Fresh Bangladeshi vegetables and fruits for buyers focused on the UK and Europe, Malaysia and Saudi Arabia. Inquiries welcome from other markets.',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Wording alignment is intentionally not reverted.
    }
};
