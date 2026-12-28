<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business Development market workspace: notes (market, competitor,
 * fair, price, packaging, embassy, import rule, visit, sample,
 * meeting), partners/leads and country targets. No buyer contact
 * details are stored here — Sales owns buyer contact.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bd_notes')) {
            Schema::create('bd_notes', function (Blueprint $table) {
                $table->id();
                $table->string('type', 30)->index();
                $table->string('title', 180);
                $table->text('body')->nullable();
                $table->string('country', 100)->nullable()->index();
                $table->date('event_date')->nullable()->index();
                $table->string('status', 20)->default('open');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('bd_partners')) {
            Schema::create('bd_partners', function (Blueprint $table) {
                $table->id();
                $table->string('name', 180);
                $table->string('country', 100)->nullable()->index();
                $table->string('type', 40)->nullable();
                $table->string('status', 20)->default('lead')->index();
                // Short working note only — never phone/email (Sales owns contact).
                $table->string('contact_note', 500)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('bd_targets')) {
            Schema::create('bd_targets', function (Blueprint $table) {
                $table->id();
                $table->string('country', 100)->index();
                $table->string('month', 7)->index(); // YYYY-MM
                $table->unsignedInteger('target_enquiries')->default(0);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['country', 'month']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bd_targets');
        Schema::dropIfExists('bd_partners');
        Schema::dropIfExists('bd_notes');
    }
};
