<?php

namespace App\View\Components;

use Illuminate\View\Component;

/**
 * <x-picture src="hero/mango.jpg" alt="Mango" sizes="(min-width:1024px) 50vw, 100vw" :eager="true" class="..." />
 * src is relative to resources/images; variants come from `npm run images` (public/images/manifest.json).
 */
class Picture extends Component
{
    public ?array $meta;

    public bool $available;

    /** V203 CWV: sibling .webp thakle seta serve hobe (png fallback shoho). */
    public ?string $webpSrc = null;

    /** V203 CWV: local image er asol size, CLS bondho korte. */
    public ?int $width = null;

    public ?int $height = null;

    private string $query;

    public function __construct(
        public string $src,
        public string $alt = '',
        public string $sizes = '100vw',
        public bool $eager = false,
    ) {
        $path = parse_url($src, PHP_URL_PATH);
        $path = is_string($path) ? $path : $src;
        $this->query = parse_url($src, PHP_URL_QUERY) ?: '';
        $this->meta = self::manifest()[ltrim($path, '/')] ?? null;
        $this->available = $this->meta !== null
            || str_starts_with($src, 'http')
            || is_file(public_path(ltrim($path, '/')));

        if (! str_starts_with($src, 'http') && is_file(public_path(ltrim($path, '/')))) {
            $size = @getimagesize(public_path(ltrim($path, '/')));
            if ($size !== false) {
                [$this->width, $this->height] = $size;
            }
            $webpPath = preg_replace('/\.(png|jpe?g)$/i', '.webp', $path);
            if ($webpPath !== $path && is_file(public_path(ltrim($webpPath, '/')))) {
                $this->webpSrc = $this->versionedUrl($webpPath);
            }
        }
    }

    public static function manifest(): array
    {
        static $manifest = null;

        return $manifest ??= is_file($p = public_path('images/manifest.json'))
            ? (json_decode(file_get_contents($p), true) ?: [])
            : [];
    }

    public function srcset(string $format): string
    {
        return collect($this->meta['widths'])
            ->map(fn ($w) => $this->versionedUrl("/images/{$this->meta['base']}-{$w}.{$format}")." {$w}w")
            ->implode(', ');
    }

    public function fallback(): string
    {
        $widths = collect($this->meta['widths']);
        $w = $widths->first(fn ($w) => $w >= 1024) ?? $widths->last();

        return $this->versionedUrl("/images/{$this->meta['base']}-{$w}.webp");
    }

    public function plainSrc(): string
    {
        return (str_starts_with($this->src, 'http') || str_starts_with($this->src, '/')) ? $this->src : asset($this->src);
    }

    private function versionedUrl(string $url): string
    {
        return $this->query === '' ? $url : "{$url}?{$this->query}";
    }

    public function render()
    {
        return view('components.picture');
    }
}
