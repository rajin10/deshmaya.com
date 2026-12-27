<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Salary/payroll (Step 8). Money decimal(12,2) BDT; arithmetic in poisha. */
return new class extends Migration {
    public function up(): void {
        Schema::create('salary_structures', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->decimal('basic',12,2)->default(0); $t->json('allowances')->nullable();
            $t->decimal('allowances_total',12,2)->default(0);
            $t->decimal('overtime_rate_per_hour',12,2)->default(0);
            $t->json('bonus_rules')->nullable(); $t->json('deductions')->nullable();
            $t->decimal('deductions_total',12,2)->default(0);
            $t->string('mode')->nullable(); // fixed|attendance, null=config default
            $t->date('effective_from')->nullable(); $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->id(); $t->string('month',7)->unique(); // YYYY-MM
            $t->string('status')->default('draft'); // draft|approved|released
            $t->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('released_at')->nullable();
            $t->decimal('total_net',12,2)->default(0); $t->timestamps();
        });
        Schema::create('payslips', function (Blueprint $t) {
            $t->id(); $t->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->decimal('basic',12,2)->default(0); $t->decimal('allowances',12,2)->default(0);
            $t->unsignedInteger('overtime_minutes')->default(0);
            $t->decimal('overtime_amount',12,2)->default(0);
            $t->decimal('bonus',12,2)->default(0); $t->decimal('deductions',12,2)->default(0);
            $t->decimal('advance_adjusted',12,2)->default(0);
            $t->unsignedInteger('absent_days')->default(0); $t->unsignedInteger('late_days')->default(0);
            $t->decimal('net',12,2)->default(0);
            $t->string('status')->default('draft'); // draft|approved|released|held
            $t->text('note')->nullable(); $t->timestamps();
            $t->unique(['payroll_run_id','user_id']);
        });
        Schema::create('salary_advances', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->decimal('amount',12,2); $t->timestamp('given_at')->nullable();
            $t->string('reason')->nullable();
            $t->string('status')->default('outstanding'); // outstanding|partially|adjusted
            $t->decimal('adjusted_amount',12,2)->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('salary_adjustments', function (Blueprint $t) {
            $t->id(); $t->foreignId('payslip_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('type'); // bonus|deduction|commission
            $t->decimal('amount',12,2); $t->string('reason');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('salary_adjustments'); Schema::dropIfExists('salary_advances');
        Schema::dropIfExists('payslips'); Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('salary_structures');
    }
};
