<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
/** Step 8 salary/payroll. Money decimal(12,2); use App\Support\Money. */
class SalaryAdvance extends Model {
    protected $fillable = ['user_id','amount','given_at','reason','status','adjusted_amount','created_by'];
    protected function casts(): array { return ['amount'=>'decimal:2','adjusted_amount'=>'decimal:2','given_at'=>'datetime']; }
    public function user(): BelongsTo { return $this->belongsTo(User::class)->withTrashed(); } // V172 fix brace
    public function outstanding(): string { return \App\Support\Money::sub($this->amount,$this->adjusted_amount); }
}
