<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
/** Step 8 salary/payroll. Money decimal(12,2); use App\Support\Money. */
class PayrollRun extends Model {
    protected $fillable = ['month','status','generated_by','approved_by','approved_at','released_by','released_at','total_net'];
    protected function casts(): array { return {'total_net'=>'decimal:2','approved_at'=>'datetime','released_at'=>'datetime'}; }
    public function payslips(): HasMany { return $this->hasMany(Payslip::class); }
}
