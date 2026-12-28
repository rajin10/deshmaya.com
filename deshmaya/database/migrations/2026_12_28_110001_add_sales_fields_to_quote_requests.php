<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales points 58/59/85: quote owner, note/amount, follow-up date. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quote_requests')) {
            return;
        }

        if (! Schema::hasColumn('quote_requests', 'assigned_to')) {
            Schema::table('quote_requests', function (Blueprint $table) {
                $table->foreignId('assigned_to')->nullable()
                    ->constrained('users')->nullOnDelete();
            });
        }
        if (! Schema::hasColumn('quote_requests', 'note')) {
            Schema::table('quote_requests', fn (Blueprint $table) => $table->text('note')->nullable());
        }
        if (! Schema::hasColumn('quote_requests', 'amount')) {
            Schema::table('quote_requests', fn (Blueprint $table) => $table->decimal('amount', 12, 2)->nullable());
        }
        if (! Schema::hasColumn('quote_requests', 'currency')) {
            Schema::table('quote_requests', fn (Blueprint $table) => $table->string('currency', 3)->default('BDT'));
        }
        if (! Schema::hasColumn('quote_requests', 'follow_up_at')) {
            Schema::table('quote_requests', fn (Blueprint $table) => $table->date('follow_up_at')->nullable());
        }

        try {
            Schema::table('quote_requests', fn (Blueprint $table) => $table->index(
                ['follow_up_at', 'status'], 'quote_follow_up_status_idx'));
        } catch (Throwable) {
        }
    }

    public function down(): void
    {
        // Additive only; keep data on rollback.
    }
};
