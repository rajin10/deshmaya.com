<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales points 87/88: shipment status view + monthly quote target. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shipments')) {
            Schema::create('shipments', function (Blueprint $table) {
                $table->id();
                $table->string('product', 180);
                $table->string('country', 100)->nullable();
                $table->string('status', 30)->default('planned');
                $table->date('eta')->nullable();
                $table->string('note', 500)->nullable();
                $table->foreignId('created_by')->nullable()
                    ->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['status', 'eta']);
            });
        }

        if (! Schema::hasTable('sales_targets')) {
            Schema::create('sales_targets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('month', 7); // YYYY-MM
                $table->unsignedInteger('target_quotes')->default(0);
                $table->timestamps();
                $table->unique(['user_id', 'month']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_targets');
        Schema::dropIfExists('shipments');
    }
};
