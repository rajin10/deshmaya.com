<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Dashboard identity (Step 1): employee card + per-user options.
            $table->string('employee_code')->nullable()->unique()->after('role');
            $table->string('designation')->nullable()->after('employee_code');
            $table->string('photo_path')->nullable()->after('designation');
            $table->string('phone')->nullable()->after('photo_path');
            $table->boolean('is_active')->default(true)->after('phone');
            // Per-user dashboard option overrides (sidebar visibility/order,
            // widgets). Operation Manager edits these; role defaults live
            // in config/dashboard.php.
            $table->json('dashboard_options')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'employee_code',
                'designation',
                'photo_path',
                'phone',
                'is_active',
                'dashboard_options',
            ]);
        });
    }
};
