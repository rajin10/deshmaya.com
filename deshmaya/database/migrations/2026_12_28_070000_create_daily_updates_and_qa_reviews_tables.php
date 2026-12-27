<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('work_date');
            $table->text('plan')->nullable();
            $table->text('done')->nullable();
            $table->text('blockers')->nullable();
            $table->text('tomorrow')->nullable();
            // draft|submitted|approved|needs_correction
            $table->string('status', 30)->default('draft');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_note')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'work_date']);
            $table->index(['work_date', 'status']);
        });

        Schema::create('qa_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->cascadeOnDelete();
            // approved|rework
            $table->string('decision', 20);
            $table->unsignedTinyInteger('score')->nullable();
            $table->json('checklist')->nullable();
            $table->string('defect_reason')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'created_at']);
            $table->index(['reviewer_id', 'decision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qa_reviews');
        Schema::dropIfExists('daily_updates');
    }
};
