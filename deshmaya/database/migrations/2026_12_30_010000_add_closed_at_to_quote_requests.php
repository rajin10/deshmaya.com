<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V100: Sales target counted closed quotes by updated_at, so a
 * note edit/reassign next month counted an old close again.
 * Real closed_at, backfilled from updated_at for old rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quote_requests')) {
            return;
        }
        if (! Schema::hasColumn('quote_requests', 'closed_at')) {
            Schema::table('quote_requests', function (Blueprint $table) {
                $table->timestamp('closed_at')->nullable();
            });
            DB::table('quote_requests')->where('status', 'closed')
                ->whereNull('closed_at')
                ->update(['closed_at' => DB::raw('updated_at')]);
        }
    }

    public function down(): void
    {
        // Additive only; keep data on rollback.
    }
};
