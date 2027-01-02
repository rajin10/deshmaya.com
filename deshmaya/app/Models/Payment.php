<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
/** Step 8 payment. OM approves/releases/refunds (re-auth); soft-delete. */
class Payment extends Model {
    use SoftDeletes;
    public const TYPES = ['buyer','supplier','expense','salary','other'];
    public const METHODS = ['cash','bank','bkash','nagad','other'];
    public const STATUSES = ['pending','approved','released','held','refunded','cancelled'];
    protected $fillable = ['type','direction','party_name','amount','currency','method','reference','status','due_at','paid_at','created_by','approved_by','released_by','note'];
    protected function casts(): array { return ['amount'=>'decimal:2','due_at'=>'datetime','paid_at'=>'datetime']; }
    public function creator(): BelongsTo { return $this->belongsTo(User::class,'created_by')->withTrashed(); } // V172 fix brace
}
