<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V119: concurrent intake sync (Overview + WorkIntake ekshathe)
 * duplicate work_intake_items banato — (linked_type, linked_id)
 * unique kore dao (manual item e linked null, segulo badha na).
 * Ar quality_checks.product 160, kintu Sales shipment product
 * 180 — 161-180 char product theke QC derive hole crash hoto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('work_intake_items')) {
            // Age purono duplicate saf koro (prothom row thakbe),
            // na hole unique index bosbe na.
            $duplicates = DB::table('work_intake_items')
                ->whereNotNull('linked_type')
                ->whereNotNull('linked_id')
                ->select('linked_type', 'linked_id')
                ->groupBy('linked_type', 'linked_id')
                ->havingRaw('COUNT(*) > 1')
                ->get();
            foreach ($duplicates as $dup) {
                $keep = DB::table('work_intake_items')
                    ->where('linked_type', $dup->linked_type)
                    ->where('linked_id', $dup->linked_id)
                    ->min('id');
                DB::table('work_intake_items')
                    ->where('linked_type', $dup->linked_type)
                    ->where('linked_id', $dup->linked_id)
                    ->where('id', '!=', $keep)
                    ->delete();
            }

            try {
                Schema::table('work_intake_items', function (Blueprint $t) {
                    $t->unique(['linked_type', 'linked_id'], 'intake_linked_unique');
                });
            } catch (Throwable $e) {
                // Index age thekei thakle migration atke jabe na.
                report($e);
            }
        }

        if (Schema::hasTable('quality_checks')
            && Schema::hasColumn('quality_checks', 'product')) {
            Schema::table('quality_checks', function (Blueprint $t) {
                $t->string('product', 180)->change();
            });
        }
    }

    public function down(): void
    {
        // Additive only; keep data on rollback.
    }
};
