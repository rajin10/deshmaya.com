<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
/** Step 8 salary/payroll. Money decimal(12,2); use App\Support\Money. */
class SalaryStructure extends Model {
    protected $fillable = ['user_id','basic','allowances','allowances_total','overtime_rate_per_hour','bonus_rules','deductions','deductions_total','mode','effective_from','is_active'];
    protected function casts(): array { return ['basic'=>'decimal:2','allowances_total'=>'decimal:2','overtime_rate_per_hour'=>'decimal:2','deductions_total'=>'decimal:2','allowances'=>'array','bonus_rules'=>'array','deductions'=>'array','effective_from'=>'date','is_active'=>'boolean']; }
    public function user(): BelongsTo { return $this->belongsTo(User::class)->withTrashed(); } // V182: deleted employee naam dekhabe, history moto.
}
