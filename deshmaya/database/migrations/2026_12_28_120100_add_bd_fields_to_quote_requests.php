<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BD enquiry handling: assign to Sales, follow-up date, buyer type.
 * Guarded per column so re-running / partial states stay safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quote_requests')) {
            return;
        }

        Schema::table('quote_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('quote_requests', 'assigned_to')) {
                $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('quote_requests', 'follow_up_at')) {
                $table->date('follow_up_at')->nullable()->index();
            }
            if (! Schema::hasColumn('quote_requests', 'buyer_type')) {
                $table->string('buyer_type', 40)->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('quote_requests')) {
            return;
        }

        Schema::table('quote_requests', function (Blueprint $table) {
            foreach (['assigned_to', 'follow_up_at', 'buyer_type'] as $column) {
                if (Schema::hasColumn('quote_requests', $column)) {
                    if ($column === 'assigned_to') {
                        $table->dropConstrainedForeignId('assigned_to');
                    } else {
                        $table->dropColumn($column);
                    }
                }
            }
        });
    }
};
