<?php

use App\Services\SettingService;
use Illuminate\Support\Facades\Storage;

if (! function_exists('setting')) {
    /** setting('contact.phone_primary', 'fallback') */
    function setting(string $path, mixed $default = null): mixed
    {
        $value = app(SettingService::class)->get($path);

        return ($value === null || $value === '') ? $default : $value;
    }
}

if (! function_exists('setting_group')) {
    function setting_group(string $group): array
    {
        return app(SettingService::class)->group($group);
    }
}

if (! function_exists('safe_web_url')) {
    /**
     * Return a user-supplied link only when it is an absolute http/https
     * URL with a host. javascript:, data:, file: and scheme-relative
     * values return null, so old stored values cannot become clickable.
     */
    function safe_web_url(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || preg_match('/[\x00-\x20\x7F]/', $value)) {
            return null;
        }

        $parts = parse_url($value);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        // V129: user:pass@host link save/render hole secret
        // leak hoto (Sales proof V122, task asset/proof baki chilo).
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return in_array($scheme, ['http', 'https'], true) && filled($parts['host'] ?? null)
            ? $value
            : null;
    }
}

if (! function_exists('setting_url')) {
    /** Public URL for an uploaded file stored in settings (logo, favicon, loader image). */
    function setting_url(string $path, ?string $default = null): ?string
    {
        $value = setting($path);

        if (! $value) {
            return $default;
        }

        if (str_starts_with($value, 'http') || str_starts_with($value, '/')) {
            return $value;
        }

        return Storage::disk('public')->url($value);
    }
}

if (! function_exists('versioned_setting_image_url')) {
    /** Admin upload instant + cache-bust version hash shoho URL. */
    function versioned_setting_image_url(string $path, string $default): string
    {
        $custom = setting_url($path);
        if (! $custom) {
            return $default;
        }
        $version = substr(md5((string) setting($path)), 0, 10);
        $urlPath = parse_url($custom, PHP_URL_PATH);
        if (is_string($urlPath)) {
            $decoded = urldecode($urlPath);
            $candidates = [
                public_path(ltrim($decoded, '/')),
                storage_path('app/public/'.ltrim(str_replace('/storage/', '', $decoded), '/')),
            ];
            foreach ($candidates as $file) {
                if (is_file($file)) {
                    $version = substr(md5_file($file) ?: $version, 0, 10);
                    break;
                }
            }
        }
        return $custom.(str_contains($custom, '?') ? '&' : '?').'v='.$version;
    }
}

if (! function_exists('site_dark_logo_url')) {
    /** Admin Logo (dark) footer e instant; na thakle default footer logo. */
    function site_dark_logo_url(): string
    {
        return versioned_setting_image_url('general.logo_dark', asset('images/deshmaya-footer-logo.jpeg'));
    }
}

if (! function_exists('site_favicon_url')) {
    /**
     * Admin dashboard theke set kora favicon instant shob jaygay:
     * website head, Filament panels, sync login. Upload na thakle
     * default green-leaf favicon. Version query file/value hash theke
     * auto — notun upload manei notun URL, browser cache atke na.
     */
    function site_favicon_url(): string
    {
        return versioned_setting_image_url('general.favicon', asset('favicon.ico').'?v=20270102b');
    }
}
