<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notification read/working state on the server (OM95, Sales73, BD62):
 * same state on every device, not only this browser.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notification_states')) {
            return;
        }

        Schema::create('notification_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Stable Action Centre item key (type + hash).
            $table->string('notification_key', 191);
            // read | working
            $table->string('state', 20);
            $table->timestamps();
            $table->unique(['user_id', 'notification_key']);
            $table->index(['user_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_states');
    }
};
