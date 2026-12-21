<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blog_posts', function (Blueprint $table): void {
            $table->unsignedBigInteger('views_count')->default(0);
            $table->unsignedBigInteger('likes_count')->default(0);
            $table->unsignedBigInteger('shares_count')->default(0);
        });

        Schema::create('blog_post_engagements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('blog_post_id')->constrained()->cascadeOnDelete();
            $table->char('visitor_hash', 64);
            $table->string('type', 12);
            $table->timestamps();

            $table->unique(['blog_post_id', 'visitor_hash', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_post_engagements');

        Schema::table('blog_posts', function (Blueprint $table): void {
            $table->dropColumn(['views_count', 'likes_count', 'shares_count']);
        });
    }
};
