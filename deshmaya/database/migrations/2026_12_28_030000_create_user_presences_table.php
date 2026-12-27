<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_presences', function (Blueprint $table) {
            $table->id();
            // One presence row per person; removed with the account.
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            // Manual state: online | away | offline. Effective status
            // (online/idle/away/offline) is derived from timestamps.
            $table->string('status', 20)->default('offline');
            $table->timestamp('last_heartbeat_at')->nullable()->index();
            $table->timestamp('last_activity_at')->nullable();
            $table->string('current_path')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_presences');
    }
};
