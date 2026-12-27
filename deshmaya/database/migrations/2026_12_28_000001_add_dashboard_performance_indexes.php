<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        $add = function (string $table, array $cols, string $name) {
            if (Schema::hasTable($table) && Schema::hasColumns($table, $cols)) {
                try { Schema::table($table, fn (Blueprint $t) => $t->index($cols, $name)); } catch (\Throwable) {}
            }
        };
        $add('tasks', ['status','due_at'], 'tasks_status_due_idx');
        $add('tasks', ['assigned_to','status'], 'tasks_assignee_status_idx');
        $add('work_intake_items', ['status','created_at'], 'intake_status_created_idx');
        $add('user_presences', ['last_seen_at'], 'presence_last_seen_idx');
        $add('attendance_sessions', ['work_date','user_id'], 'attendance_date_user_idx');
        $add('messages', ['conversation_id','created_at'], 'messages_conv_created_idx');
    }
    public function down(): void {}
};
