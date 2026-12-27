<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            // source_link|file|photo|brand|template|sop|example|claim_note|proof_requirement
            $table->string('type', 30)->default('source_link');
            $table->string('title');
            $table->string('url')->nullable();
            $table->string('path')->nullable();
            $table->text('note')->nullable();
            $table->boolean('is_required')->default(false);
            $table->integer('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('task_checklists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->string('label');
            $table->boolean('is_done')->default(false);
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('done_at')->nullable();
            $table->integer('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('task_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role', 40)->nullable();
            $table->text('brief')->nullable();
            $table->json('checklist')->nullable();
            $table->json('assets')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_templates');
        Schema::dropIfExists('task_checklists');
        Schema::dropIfExists('task_assets');
    }
};
