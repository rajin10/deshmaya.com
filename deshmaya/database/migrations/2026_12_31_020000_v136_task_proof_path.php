<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V136: proof photo public disk e chilo — URL janlei login
 * chara file pawa jeto, rework eo file theke jeto. Ekhon
 * private local disk + auth route; path alada column e.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tasks')
            && ! Schema::hasColumn('tasks', 'proof_path')) {
            Schema::table('tasks', function (Blueprint $t) {
                $t->string('proof_path')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tasks')
            && Schema::hasColumn('tasks', 'proof_path')) {
            Schema::table('tasks', function (Blueprint $t) {
                $t->dropColumn('proof_path');
            });
        }
    }
};
