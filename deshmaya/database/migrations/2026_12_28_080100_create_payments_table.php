<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Payments (Step 8): OM approves/releases/refunds; Accounts prepares. */
return new class extends Migration {
    public function up(): void {
        Schema::create('payments', function (Blueprint $t) {
            $t->id(); $t->string('type'); // buyer|supplier|expense|salary|other
            $t->string('direction'); // in|out
            $t->string('party_name'); $t->decimal('amount',12,2);
            $t->string('currency',3)->default('BDT');
            $t->string('method')->default('cash'); // cash|bank|bkash|nagad|other
            $t->string('reference')->nullable();
            $t->string('status')->default('pending'); // pending|approved|released|held|refunded|cancelled
            $t->timestamp('due_at')->nullable(); $t->timestamp('paid_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $t->text('note')->nullable(); $t->softDeletes(); $t->timestamps();
            $t->index(['status','due_at']);
        });
    }
    public function down(): void { Schema::dropIfExists('payments'); }
};
