<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('brief')->nullable();
            $table->foreignId('assigned_to')->constrained('users')->cascadeOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('intake_item_id')->nullable()->constrained('work_intake_items')->nullOnDelete();
            // new|accepted|in_progress|blocked|submitted|qa_review|approved|rework|cancelled
            $table->string('status', 20)->default('new');
            $table->string('priority', 10)->default('normal');
            $table->timestamp('planned_start_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('blocked_reason')->nullable();
            $table->string('proof_type', 30)->nullable();
            $table->string('proof_url')->nullable();
            $table->text('proof_note')->nullable();
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['assigned_to', 'status']);
            $table->index(['status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
