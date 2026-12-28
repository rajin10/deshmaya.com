<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales point 100: honest stock status, unknown until a person sets it. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'stock_status')) {
            Schema::table('products', fn (Blueprint $table) => $table
                ->string('stock_status', 20)->default('unknown'));
        }
    }

    public function down(): void
    {
        // Additive only; keep data on rollback.
    }
};
