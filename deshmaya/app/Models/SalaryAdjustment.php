<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
/** Step 8 salary/payroll. Money decimal(12,2); use App\Support\Money. */
class SalaryAdjustment extends Model {
    protected $fillable = ['payslip_id','user_id','type','amount','reason','created_by'];
    protected function casts(): array { return ['amount'=>'decimal:2']; }
    public function payslip(): BelongsTo { return $this->belongsTo(Payslip::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
