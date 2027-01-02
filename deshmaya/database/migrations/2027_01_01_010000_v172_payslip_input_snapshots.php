<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V172: payslip e generate-time input snapshot chilo na —
 * draft er pore unpaid leave approve / OT rate, structure
 * deduction, mode bodlale approve purono takay hoto.
 * Snapshot column nullable: purono payslip e null thakbe,
 * approve check null hole skip (false-block na).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payslips')) {
            return;
        }
        Schema::table('payslips', function (Blueprint $t) {
            if (! Schema::hasColumn('payslips', 'unpaid_leave_days')) {
                $t->unsignedInteger('unpaid_leave_days')->nullable();
            }
            if (! Schema::hasColumn('payslips', 'overtime_rate_per_hour')) {
                $t->decimal('overtime_rate_per_hour', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('payslips', 'structure_deductions')) {
                $t->decimal('structure_deductions', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('payslips', 'salary_mode')) {
                $t->string('salary_mode')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payslips')) {
            return;
        }
        foreach (['unpaid_leave_days', 'overtime_rate_per_hour',
            'structure_deductions', 'salary_mode'] as $column) {
            if (Schema::hasColumn('payslips', $column)) {
                Schema::table('payslips', function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
    }
};
