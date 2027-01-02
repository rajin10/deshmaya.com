<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V192: read state sudhu timestamp chilo — ek-i second e
 * asa message last_read_at er soman hoye chirodin read
 * dekhato, unread badge asto na. Message id diye exact
 * porjonto read mark hobe; purono row te null thakbe,
 * timestamp rule-i cholbe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('conversation_participants')
            || Schema::hasColumn('conversation_participants',
                'last_read_message_id')) {
            return;
        }
        Schema::table('conversation_participants',
            function (Blueprint $t) {
                $t->unsignedBigInteger('last_read_message_id')
                    ->nullable();
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('conversation_participants')
            && Schema::hasColumn('conversation_participants',
                'last_read_message_id')) {
            Schema::table('conversation_participants',
                function (Blueprint $t) {
                    $t->dropColumn('last_read_message_id');
                });
        }
    }
};
