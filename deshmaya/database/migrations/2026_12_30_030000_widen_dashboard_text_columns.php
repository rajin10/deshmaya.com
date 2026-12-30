<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V105: validation cap column er cheye boro chilo — proof_url /
 * asset_url max:1000, blocked_reason / correction_reason max:500,
 * kintu column varchar(255). MySQL strict e lomba value dile
 * clear error er bodle 500 crash hoto. Column text kore dao,
 * validation cap-i asol limit thakbe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tasks')) {
            Schema::table('tasks', function (Blueprint $table) {
                if (Schema::hasColumn('tasks', 'proof_url')) {
                    $table->text('proof_url')->nullable()->change();
                }
                if (Schema::hasColumn('tasks', 'blocked_reason')) {
                    $table->text('blocked_reason')->nullable()->change();
                }
            });
        }
        if (Schema::hasTable('task_assets') && Schema::hasColumn('task_assets', 'url')) {
            Schema::table('task_assets', function (Blueprint $table) {
                $table->text('url')->nullable()->change();
            });
        }
        if (Schema::hasTable('attendance_sessions')
            && Schema::hasColumn('attendance_sessions', 'correction_reason')) {
            Schema::table('attendance_sessions', function (Blueprint $table) {
                $table->text('correction_reason')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Narrowing back could truncate live data — keep text.
    }
};
