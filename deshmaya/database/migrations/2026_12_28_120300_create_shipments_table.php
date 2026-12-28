<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shipment routes for the BD read-only route view. The Sales
 * dashboard may create the shipments table first (product/country/
 * eta/note); in that case add the BD route columns to the same
 * table instead of skipping, so both views read real data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shipments')) {
            Schema::create('shipments', function (Blueprint $table) {
                $table->id();
                $table->string('product', 180)->nullable();
                $table->string('country', 100)->nullable();
                $table->string('product_name', 180)->nullable();
                $table->string('origin', 120)->nullable();
                $table->string('destination', 120)->nullable()->index();
                $table->string('status', 30)->default('planned')->index();
                $table->date('eta')->nullable();
                $table->string('note', 500)->nullable();
                $table->date('departure_date')->nullable();
                $table->date('arrival_date')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });

            return;
        }

        $columns = [
            'product' => fn (Blueprint $table) => $table->string('product', 180)->nullable(),
            'country' => fn (Blueprint $table) => $table->string('country', 100)->nullable(),
            'product_name' => fn (Blueprint $table) => $table->string('product_name', 180)->nullable(),
            'origin' => fn (Blueprint $table) => $table->string('origin', 120)->nullable(),
            'destination' => fn (Blueprint $table) => $table->string('destination', 120)->nullable(),
            'eta' => fn (Blueprint $table) => $table->date('eta')->nullable(),
            'note' => fn (Blueprint $table) => $table->string('note', 500)->nullable(),
            'departure_date' => fn (Blueprint $table) => $table->date('departure_date')->nullable(),
            'arrival_date' => fn (Blueprint $table) => $table->date('arrival_date')->nullable(),
        ];

        foreach ($columns as $column => $add) {
            if (! Schema::hasColumn('shipments', $column)) {
                Schema::table('shipments', $add);
            }
        }
    }

    public function down(): void
    {
        // Additive only; keep shipment data on rollback.
    }
};
