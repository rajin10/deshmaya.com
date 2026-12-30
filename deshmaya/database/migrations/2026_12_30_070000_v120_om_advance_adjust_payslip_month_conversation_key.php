<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V120: (1) advance adjust double-submit atkate
 * salary_advance_adjustments (idem_key unique).
 * (2) salary_adjustments.payroll_month — stale payslip unlink
 * er poreo manual bonus/deduction oi month ei fire asbe.
 * (3) conversations.unique_key — concurrent first-open e
 * team/task/direct duplicate banto. Purono duplicate er
 * sudhu prothom row key pabe, baki null (index bosbe,
 * message/participant hariye jabe na).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('salary_advances')
            && ! Schema::hasTable('salary_advance_adjustments')) {
            Schema::create('salary_advance_adjustments', function (Blueprint $t) {
                $t->id();
                $t->foreignId('advance_id')->constrained('salary_advances')
                    ->cascadeOnDelete();
                $t->decimal('amount', 12, 2);
                $t->string('reason')->nullable();
                $t->foreignId('created_by')->nullable()
                    ->constrained('users')->nullOnDelete();
                $t->string('idem_key', 64)->nullable()->unique();
                $t->timestamps();
            });
        }

        if (Schema::hasTable('salary_adjustments')
            && ! Schema::hasColumn('salary_adjustments', 'payroll_month')) {
            Schema::table('salary_adjustments', function (Blueprint $t) {
                $t->string('payroll_month', 7)->nullable()->index();
            });

            // Linked adjustment: payslip er run month-i tar month.
            if (Schema::hasTable('payslips') && Schema::hasTable('payroll_runs')) {
                DB::statement(
                    'UPDATE salary_adjustments SET payroll_month = '
                    .'(SELECT payroll_runs.month FROM payslips '
                    .'JOIN payroll_runs ON payroll_runs.id = payslips.payroll_run_id '
                    .'WHERE payslips.id = salary_adjustments.payslip_id) '
                    .'WHERE payslip_id IS NOT NULL AND payroll_month IS NULL'
                );
            }
        }

        if (Schema::hasTable('conversations')
            && ! Schema::hasColumn('conversations', 'unique_key')) {
            Schema::table('conversations', function (Blueprint $t) {
                $t->string('unique_key', 64)->nullable();
            });

            $this->backfillConversationKeys();

            try {
                Schema::table('conversations', function (Blueprint $t) {
                    $t->unique('unique_key', 'conversations_unique_key_unique');
                });
            } catch (Throwable $e) {
                // Index age thekei thakle migration atke jabe na.
                report($e);
            }
        }
    }

    /** Proti group er prothom row-i key pabe; baki null. */
    private function backfillConversationKeys(): void
    {
        $seen = [];
        $stamp = function (int $id, string $key) use (&$seen): void {
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            DB::table('conversations')->where('id', $id)
                ->update(['unique_key' => $key]);
        };

        foreach (DB::table('conversations')->where('type', 'team')
            ->orderBy('id')->pluck('id') as $id) {
            $stamp((int) $id, 'team');
        }

        foreach (DB::table('conversations')->where('type', 'task')
            ->whereNotNull('task_id')->orderBy('id')
            ->get(['id', 'task_id']) as $row) {
            $stamp((int) $row->id, 'task:'.$row->task_id);
        }

        if (! Schema::hasTable('conversation_participants')) {
            return;
        }
        foreach (DB::table('conversations')->where('type', 'direct')
            ->orderBy('id')->pluck('id') as $id) {
            $userIds = DB::table('conversation_participants')
                ->where('conversation_id', $id)
                ->orderBy('user_id')->pluck('user_id')
                ->map(fn ($userId) => (int) $userId)->all();
            if (count($userIds) === 2) {
                $stamp((int) $id, 'direct:'.$userIds[0].':'.$userIds[1]);
            }
        }
    }

    public function down(): void
    {
        // Additive only; keep data on rollback.
    }
};
