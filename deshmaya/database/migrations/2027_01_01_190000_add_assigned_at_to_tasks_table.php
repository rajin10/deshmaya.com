<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->timestamp('assigned_at')->nullable()->after('assigned_by');
        });

        DB::table('tasks')->orderBy('id')->chunkById(500, function ($tasks): void {
            $assignees = $tasks->mapWithKeys(
                fn ($task) => [(int) $task->id => (int) $task->assigned_to],
            );
            $assignmentTimes = [];

            DB::table('audit_logs')
                ->where('subject_type', \App\Models\Task::class)
                ->whereIn('subject_id', $tasks->pluck('id'))
                ->whereIn('action', ['task.assigned', 'task.reassigned', 'bd.task_created'])
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(['subject_id', 'after', 'created_at'])
                ->each(function ($event) use ($assignees, &$assignmentTimes): void {
                    $taskId = (int) $event->subject_id;
                    $after = is_array($event->after)
                        ? $event->after : json_decode((string) $event->after, true);

                    if (isset($assignees[$taskId])
                        && is_array($after)
                        && (int) ($after['assigned_to'] ?? 0) === $assignees[$taskId]
                        && $event->created_at) {
                        $assignmentTimes[$taskId] = $event->created_at;
                    }
                });

            foreach ($tasks as $task) {
                DB::table('tasks')->where('id', $task->id)->update([
                    'assigned_at' => $assignmentTimes[(int) $task->id] ?? $task->created_at,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn('assigned_at');
        });
    }
};
