<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_intervals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_session_id')
                ->constrained('attendance_sessions')->cascadeOnDelete();
            $table->timestamp('check_in_at');
            $table->timestamp('check_out_at')->nullable();
            $table->unsignedInteger('worked_minutes')->default(0);
            $table->timestamps();
            $table->index(['attendance_session_id', 'check_in_at']);
        });

        DB::table('attendance_sessions')
            ->whereNotNull('check_in_at')
            ->orderBy('id')
            ->chunkById(500, function ($sessions): void {
                $now = now();
                $rows = $sessions->map(fn ($session): array => [
                    'attendance_session_id' => $session->id,
                    'check_in_at' => $session->check_in_at,
                    'check_out_at' => $session->check_out_at,
                    'worked_minutes' => (int) $session->worked_minutes,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

                DB::table('attendance_intervals')->insert($rows);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_intervals');
    }
};
