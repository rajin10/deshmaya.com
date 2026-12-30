<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V131: payroll_runs.total_net decimal(12,2) — ek payslip er
 * soman width. Dui staff er basic jog holei MySQL strict e
 * overflow 500, generate/release rollback hoto. Sum er jonno
 * boro width.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_runs')
            && Schema::hasColumn('payroll_runs', 'total_net')) {
            Schema::table('payroll_runs', function (Blueprint $t) {
                $t->decimal('total_net', 20, 2)->default(0)->change();
            });
        }
    }

    public function down(): void
    {
        // Narrowing back could overflow live totals — keep wide.
    }
};
