<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales points 98/99: buyer greeting reminders + price change notes. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('greeting_reminders')) {
            Schema::create('greeting_reminders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('name', 180);
                $table->date('remind_on');
                $table->string('type', 40)->default('greeting');
                $table->string('note', 500)->nullable();
                $table->timestamps();
                $table->index(['user_id', 'remind_on']);
            });
        }

        if (! Schema::hasTable('price_notes')) {
            Schema::create('price_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->nullable()
                    ->constrained('products')->nullOnDelete();
                $table->text('note');
                $table->foreignId('created_by')->nullable()
                    ->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['product_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('price_notes');
        Schema::dropIfExists('greeting_reminders');
    }
};
