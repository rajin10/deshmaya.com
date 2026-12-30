<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V136: contact message e owner/claim chilo na — duijon Sales
 * ek-i buyer ke reply kore ekjon onnojon ke lock-out korto.
 * Prothom Read/Replied ei handled_by bosbe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contact_messages')
            && ! Schema::hasColumn('contact_messages', 'handled_by')) {
            Schema::table('contact_messages', function (Blueprint $t) {
                $t->unsignedBigInteger('handled_by')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('contact_messages')
            && Schema::hasColumn('contact_messages', 'handled_by')) {
            Schema::table('contact_messages', function (Blueprint $t) {
                $t->dropColumn('handled_by');
            });
        }
    }
};
