<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V106: reason column varchar(255) kintu validation 500-2000 —
 * lomba reason dile MySQL strict e 500 crash hoto (advance,
 * payslip adjust, QA defect), ar audit_logs.reason e lomba
 * decision note gele Audit chupchap fail kore audit row-i
 * hariye jeto. V105 er moto column text kore dao.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'salary_advances' => 'reason',
            'salary_adjustments' => 'reason',
            'qa_reviews' => 'defect_reason',
            'audit_logs' => 'reason',
        ] as $table => $column) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                Schema::table($table, function (Blueprint $t) use ($column) {
                    $t->text($column)->nullable()->change();
                });
            }
        }
    }

    public function down(): void
    {
        // Narrowing back could truncate live data — keep text.
    }
};
