<?php

namespace Database\Seeders;

use App\Models\BlogPost;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BlogPostMetricsSeeder extends Seeder
{
    private const TOTALS = [
        'guide-to-exporting-agricultural-products' => [
            'views_count' => 8452,
            'likes_count' => 3184,
            'shares_count' => 428,
        ],
        'cold-chain-planning-for-fresh-produce-exports' => [
            'views_count' => 4826,
            'likes_count' => 1763,
            'shares_count' => 216,
        ],
        'air-or-sea-freight-for-fresh-produce' => [
            'views_count' => 6731,
            'likes_count' => 2452,
            'shares_count' => 347,
        ],
        'write-a-clear-produce-product-specification' => [
            'views_count' => 3584,
            'likes_count' => 1429,
            'shares_count' => 183,
        ],
        'choose-fresh-produce-that-travels-well' => [
            'views_count' => 5926,
            'likes_count' => 2138,
            'shares_count' => 291,
        ],
        'origin-certificates-and-export-paperwork' => [
            'views_count' => 2875,
            'likes_count' => 1286,
            'shares_count' => 147,
        ],
        'bangladesh-seasonal-produce-sourcing-guide' => [
            'views_count' => 9218,
            'likes_count' => 4125,
            'shares_count' => 563,
        ],
        'packaging-that-protects-produce-in-transit' => [
            'views_count' => 4193,
            'likes_count' => 1587,
            'shares_count' => 194,
        ],
        'traceability-from-farm-to-final-shipment' => [
            'views_count' => 7364,
            'likes_count' => 2846,
            'shares_count' => 382,
        ],
        'first-international-produce-shipment-checklist' => [
            'views_count' => 6182,
            'likes_count' => 2319,
            'shares_count' => 305,
        ],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $posts = BlogPost::query()
                ->published()
                ->whereIn('slug', array_keys(self::TOTALS))
                ->get()
                ->keyBy('slug');

            $missingSlugs = array_diff(array_keys(self::TOTALS), $posts->keys()->all());

            if ($missingSlugs !== []) {
                throw new RuntimeException(
                    'Cannot import blog metrics because these published posts are missing: '.implode(', ', $missingSlugs),
                );
            }

            foreach (self::TOTALS as $slug => $totals) {
                $post = $posts->get($slug);

                if ($post->views_count !== 0 || $post->likes_count !== 0 || $post->shares_count !== 0) {
                    $this->command?->warn("Skipped {$slug}; existing engagement totals were preserved.");

                    continue;
                }

                $post->update($totals);
                $this->command?->info("Imported historical engagement totals for {$slug}.");
            }
        });
    }
}
