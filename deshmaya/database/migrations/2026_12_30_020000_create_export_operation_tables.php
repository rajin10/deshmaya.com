<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Export operation system (Fahad, 30 Dec 2026): per-shipment step +
 * document checklist ticks and quality check records. Additive and
 * guarded — safe to re-run, old code ignores these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shipment_checks')) {
            Schema::create('shipment_checks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
                $table->string('kind', 20); // step | document
                $table->string('item_key', 60);
                $table->boolean('is_done')->default(false);
                $table->string('note', 500)->nullable();
                $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('done_at')->nullable();
                $table->timestamps();
                $table->unique(['shipment_id', 'kind', 'item_key']);
            });
        }

        if (! Schema::hasTable('quality_checks')) {
            Schema::create('quality_checks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shipment_id')->nullable()->constrained()->nullOnDelete();
                $table->string('product', 160);
                $table->string('grade', 60)->nullable();
                $table->string('note', 1000)->nullable();
                $table->string('decision', 10); // pass | hold
                $table->unsignedTinyInteger('score')->nullable();
                $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_checks');
        Schema::dropIfExists('shipment_checks');
    }
};
