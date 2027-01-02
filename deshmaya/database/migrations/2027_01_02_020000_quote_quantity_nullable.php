<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A buyer enquiry can legitimately arrive before a quantity is agreed,
        // so quantity must be optional instead of blocking the record.
        Schema::table('quote_requests', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->nullable()->change();
            $table->string('unit', 40)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('quote_requests', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->nullable(false)->default(0)->change();
            $table->string('unit', 40)->nullable(false)->default('kg')->change();
        });
    }
};
