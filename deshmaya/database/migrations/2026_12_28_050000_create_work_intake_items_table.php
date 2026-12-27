<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_intake_items', function (Blueprint $table) {
            $table->id();
            // quote|contact|buyer|product_gap|content|social|quality|payment|recurring|system|manual
            $table->string('source', 30)->default('manual');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('priority', 10)->default('normal'); // low|normal|high|urgent
            // new|organised|assigned|done|dismissed
            $table->string('status', 20)->default('new');
            $table->string('linked_type')->nullable();
            $table->unsignedBigInteger('linked_id')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'source']);
            $table->index(['linked_type', 'linked_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_intake_items');
    }
};
