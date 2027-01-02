<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Website A-Z content fixes (Fahad decisions 2 Jan 2027):
 * Desh Maya two-word everywhere, certifications all held,
 * jute stays, cold chain true, WhatsApp +880 1577-775921,
 * address Rampura Dhaka-1219, hours Always open.
 * Local improvement batch — deploy only on Fahad approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settings')) {
            $settings = [
                ['general', 'site_name', 'Desh Maya'],
                ['general', 'tagline', 'Fresh Produce Exporter from Bangladesh'],
                ['general', 'footer_text', 'Fresh vegetables and fruits, sourced in Bangladesh and prepared for buyers in the UK and Europe, Malaysia, Saudi Arabia and other diaspora markets. দেশের মাটি, বিশ্বের টেবিলে।'],
                ['contact', 'phone_primary', '+880 1577-775921'],
                ['contact', 'whatsapp', '+8801577775921'],
                ['contact', 'email_primary', 'info@deshmaya.com'],
                ['contact', 'address', 'Rampura, Dhaka-1219'],
                ['contact', 'working_hours', 'Always open'],
                ['seo', 'default_title', 'Fresh Vegetable & Fruit Exporter from Bangladesh | Desh Maya'],
                ['seo', 'default_description', 'Desh Maya exports fresh Bangladeshi vegetables and fruits for importers, wholesalers, ethnic groceries and South Asian restaurants in the UK and Europe, Malaysia and Saudi Arabia.'],
                ['mail', 'from_name', 'Desh Maya'],
            ];
            foreach ($settings as [$group, $key, $value]) {
                DB::table('settings')->updateOrInsert(
                    ['group' => $group, 'key' => $key],
                    ['value' => $value, 'type' => 'text', 'updated_at' => now()],
                );
            }
        }

        if (Schema::hasTable('products')) {
            // Naming clean-up (slugs unchanged so URLs never break).
            $renames = [
                'green-chili' => 'Green Chilli',
                'eggplant' => 'Brinjal',
                'yardlong-beans' => 'Long Bean',
                'pine-apple' => 'Pineapple',
                'pineapple' => 'Pineapple',
                'teasle-gourd' => 'Teasel Gourd',
                'papaya' => 'Papaya',
                'pomelo' => 'Pomelo',
                'kohlrabi' => 'Kohlrabi',
            ];
            foreach ($renames as $slug => $name) {
                DB::table('products')->where('slug', $slug)->update(['name' => $name]);
            }
            DB::table('products')->where('name', 'Pine apple')->update(['name' => 'Pineapple']);
            DB::table('products')->where('name', 'Teasle Gourd')->update(['name' => 'Teasel Gourd']);
            DB::table('products')->where('name', 'PAPAYA')->update(['name' => 'Papaya']);
            DB::table('products')->where('name', 'POMELO')->update(['name' => 'Pomelo']);
            DB::table('products')->where('name', 'kohlrabi')->update(['name' => 'Kohlrabi']);

            // Confirmed range first (Fahad 30 Dec): featured flag.
            $confirmed = [
                'pointed-gourd', 'bitter-gourd', 'eggplant', 'green-chili',
                'okra', 'ladies-finger', 'yardlong-beans', 'taro',
                'bottle-gourd', 'fresh-mangoes', 'mango',
            ];
            DB::table('products')->whereIn('slug', $confirmed)
                ->update(['is_featured' => true]);

            // Jute stays in scope: proper product copy, no
            // marketplace error text, no invented size/material.
            DB::table('products')->where('slug', 'jute-gift-bag')->update([
                'name' => 'Jute Gift Bag',
                'short_description' => 'Natural jute gift bag from Bangladesh.',
                'description' => 'Natural jute gift bag from Bangladesh. Size, finish and packing are confirmed per order — send us your quantity and destination for a quotation.',
            ]);
        }

        if (Schema::hasTable('blog_posts')) {
            // Saudi packaging article spelling fix (WEB-09).
            DB::table('blog_posts')
                ->where(function ($query): void {
                    $query->where('excerpt', 'like', '%big cheese%')
                        ->orWhere('excerpt', 'like', '%Reyad%')
                        ->orWhere('title', 'like', '%Saudi%packaging%');
                })
                ->update([
                    'title' => 'Export packaging standards for fresh produce shipments to Saudi Arabia',
                    'excerpt' => 'Packaging and labelling for Saudi Arabia must protect the produce in transit and meet destination requirements. Here is what importers in Riyadh, Jeddah and Dammam should agree with their supplier before dispatch.',
                ]);
            DB::table('blog_posts')
                ->where('author_name', 'like', 'Deshmaya%')
                ->update(['author_name' => 'Desh Maya Export Team']);
        }
    }

    public function down(): void
    {
        // Content fixes are intentionally not reverted.
    }
};
