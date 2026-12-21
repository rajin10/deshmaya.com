<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blog_submissions', function (Blueprint $table): void {
            $table->string('cover_image_path')->nullable()->after('journal_image_key');
        });
    }

    public function down(): void
    {
        Schema::table('blog_submissions', function (Blueprint $table): void {
            $table->dropColumn('cover_image_path');
        });
    }
};
