<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\BlogPost;
use App\Models\Product;
use Illuminate\Http\Response;

class SeoController extends Controller
{
    public function robots(): Response
    {
        return response(
            "User-agent: *\nDisallow: /admin\nDisallow: /operations\nDisallow: /sales\nDisallow: /business-development\nDisallow: /quality-export\nDisallow: /sync\nDisallow: /up\nSitemap: ".route('sitemap')."\n",
            200,
            [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'public, max-age=3600',
            ],
        );
    }

    public function sitemap(): Response
    {
        $staticUrls = collect([
            'home',
            'about',
            'products.index',
            'certifications',
            'journal',
            'privacy',
            'terms',
            'quality-packaging',
            'sustainability',
            'how-we-export',
            'export-markets',
            'contact',
            'request-quote',
        ])->map(fn (string $name): array => [
            'url' => route($name),
            'last_modified' => null,
        ]);

        $categoryUrls = Category::query()
            ->active()
            ->whereNotNull('parent_id')
            ->orderBy('updated_at')
            ->get(['slug', 'updated_at'])
            ->map(fn (Category $category): array => [
                'url' => route('products.category', $category->slug),
                'last_modified' => $category->updated_at,
            ]);

        $productUrls = Product::query()
            ->active()
            ->orderBy('updated_at')
            ->get(['slug', 'updated_at'])
            ->map(fn (Product $product): array => [
                'url' => route('products.show', $product->slug),
                'last_modified' => $product->updated_at,
            ]);

        $blogPostUrls = BlogPost::query()
            ->published()
            ->whereHas('category', fn ($query) => $query->active())
            ->orderBy('updated_at')
            ->get(['slug', 'updated_at'])
            ->map(fn (BlogPost $post): array => [
                'url' => route('blog.show', $post->slug),
                'last_modified' => $post->updated_at,
            ]);

        return response()
            ->view('seo.sitemap', ['urls' => $staticUrls->concat($categoryUrls)->concat($productUrls)->concat($blogPostUrls)])
            ->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=3600');
    }
}
