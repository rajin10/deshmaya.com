<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V109: money create double-submit (double click / retry) e
 * advance, payment, payslip adjust duibar record hoto. Form er
 * hidden _idem token idem_key te thakbe, unique — ek token e
 * ekbar-i create. Ar qa_reviews e assignee snapshot: pore task
 * reassign hole ager review onno joner stats e chole jeto.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['salary_advances', 'payments', 'salary_adjustments'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'idem_key')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('idem_key', 64)->nullable()->unique();
                });
            }
        }

        if (Schema::hasTable('qa_reviews') && ! Schema::hasColumn('qa_reviews', 'assignee_id')) {
            Schema::table('qa_reviews', function (Blueprint $t) {
                // FK-ish: alter table e constrained() SQLite te
                // bhangte pare, tai index shoho plain column.
                $t->unsignedBigInteger('assignee_id')->nullable()->index();
            });

            if (Schema::hasTable('tasks')) {
                // Purono review: task er ekhonkar assignee-i
                // snapshot dhore backfill (ager behaviour).
                DB::statement(
                    'UPDATE qa_reviews SET assignee_id = '
                    .'(SELECT assigned_to FROM tasks WHERE tasks.id = qa_reviews.task_id) '
                    .'WHERE assignee_id IS NULL'
                );
            }
        }
    }

    public function down(): void
    {
        // Additive only; keep data on rollback.
    }
};
