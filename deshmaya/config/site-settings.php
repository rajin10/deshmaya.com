<?php

return [
    'groups' => [
        'brand' => [
            'type' => 'color',
            'values' => [
                'primary' => '#145a32',
                'primary_dark' => '#043f29',
                'secondary' => '#0d4252',
                'accent' => '#6fae44',
                'background' => '#ffffff',
                'surface' => '#f4f8f4',
                'text' => '#1f2a24',
                'text_muted' => '#5f6b64',
                'border' => '#e3e8e4',
                'success' => '#2e7d32',
                'danger' => '#c62828',
            ],
        ],
        'general' => [
            'type' => 'text',
            'values' => [
                'site_name' => 'Desh Maya',
                'tagline' => 'Fresh Produce Exporter from Bangladesh',
                'logo' => '/images/logo.png',
                'logo_dark' => '',
                'favicon' => '',
                'footer_text' => 'Fresh vegetables and fruits, sourced in Bangladesh and prepared for buyers in the UK and Europe, Malaysia, Saudi Arabia and other diaspora markets. দেশের মাটি, বিশ্বের টেবিলে।',
                'copyright_text' => '',
            ],
        ],
        'contact' => [
            'type' => 'text',
            'values' => [
                'phone_primary' => '+880 1577-775921',
                'phone_secondary' => '+880 1577-775921',
                'whatsapp' => '+8801577775921',
                'email_primary' => 'info@deshmaya.com',
                'email_secondary' => 'info@deshmaya.com',
                'address' => 'Titash Road, Rampura, Dhaka - 1219',
                'map_embed' => '',
                'working_hours' => 'Always open',
            ],
        ],
        'social' => [
            'type' => 'text',
            'values' => [
                'facebook' => 'https://www.facebook.com/profile.php?id=61596596679695',
                'instagram' => '',
                'linkedin' => '',
                'youtube' => '',
                'x' => '',
                'tiktok' => '',
            ],
        ],
        'loader' => [
            'type' => 'text',
            'values' => [
                'enabled' => '1',
                'mode' => 'session',
                'image' => '',
                'background_color' => '#ffffff',
                'min_ms' => '600',
                'max_ms' => '3000',
            ],
        ],
        'seo' => [
            'type' => 'text',
            'values' => [
                'default_title' => 'Fresh Vegetable & Fruit Exporter from Bangladesh | Desh Maya',
                'default_description' => 'Fresh Bangladeshi vegetables and fruits for buyers focused on the UK and Europe, Malaysia and Saudi Arabia. Inquiries welcome from other markets.',
                'og_image' => '',
                'google_analytics_id' => '',
                'meta_pixel_id' => '',
            ],
        ],
        // Operation Manager identity branding (dashboard Step 1).
        // Source for the fixed round medallion in the dashboard header;
        // set from Settings -> Identity Branding, OM/Owner only.
        'identity' => [
            'type' => 'text',
            'values' => [
                'om_name' => '',
                'om_designation' => 'Operation Manager',
                'om_media_type' => 'photo',
                'om_media_path' => '',
                'om_fallback_photo' => '',
                'om_ring_color' => '#145a32',
                'om_glass_opacity' => '0.46',
            ],
        ],
        'mail' => [
            'type' => 'text',
            'values' => [
                'notification_email' => 'info@deshmaya.com',
                'from_name' => 'Desh Maya',
            ],
        ],
    ],
];
