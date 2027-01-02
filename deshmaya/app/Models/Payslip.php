<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
/** Step 8 salary/payroll. Money decimal(12,2); use App\Support\Money. */
class Payslip extends Model {
    protected $fillable = ['payroll_run_id','user_id','basic','allowances','overtime_minutes','overtime_amount','bonus','deductions','advance_adjusted','absent_days','late_days','net','status','note','unpaid_leave_days','overtime_rate_per_hour','structure_deductions','salary_mode']; // V172 snapshot
    protected function casts(): array { return ['basic'=>'decimal:2','allowances'=>'decimal:2','overtime_amount'=>'decimal:2','bonus'=>'decimal:2','deductions'=>'decimal:2','advance_adjusted'=>'decimal:2','net'=>'decimal:2','overtime_minutes'=>'integer','absent_days'=>'integer','late_days'=>'integer','unpaid_leave_days'=>'integer','overtime_rate_per_hour'=>'decimal:2','structure_deductions'=>'decimal:2']; }
    public function run(): BelongsTo { return $this->belongsTo(PayrollRun::class,'payroll_run_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class)->withTrashed(); } // V171
}
