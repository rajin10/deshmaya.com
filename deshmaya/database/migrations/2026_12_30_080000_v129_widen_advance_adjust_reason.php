<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V129: salary_advance_adjustments.reason varchar(255) kintu
 * validation 500 — lomba reason e MySQL strict e 500 crash
 * hoto (V106 widen er pore banano table e miss chilo).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('salary_advance_adjustments')
            && Schema::hasColumn('salary_advance_adjustments', 'reason')) {
            Schema::table('salary_advance_adjustments', function (Blueprint $t) {
                $t->text('reason')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Narrowing back could truncate live data — keep text.
    }
};
