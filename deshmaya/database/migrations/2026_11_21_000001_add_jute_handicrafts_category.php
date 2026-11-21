<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $parentId = DB::table('categories')
            ->where('slug', 'other-products')
            ->whereNull('deleted_at')
            ->value('id');

        if ($parentId === null) {
            $parentId = DB::table('categories')->insertGetId([
                'name' => 'Other Products',
                'slug' => 'other-products',
                'description' => 'Jute and handicraft products for global markets.',
                'sort_order' => 2,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $categoryExists = DB::table('categories')
            ->where('slug', 'jute-handicrafts')
            ->whereNull('deleted_at')
            ->exists();

        if (! $categoryExists) {
            DB::table('categories')->insert([
                'parent_id' => $parentId,
                'name' => 'Jute & Handicrafts',
                'slug' => 'jute-handicrafts',
                'description' => 'Jute goods and handicrafts sourced in Bangladesh.',
                'sort_order' => 3,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Categories may have products assigned after this migration.
    }
};
