<?php

namespace App\Http\Middleware;

use App\Models\PageView;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Light website visit counter for the BD dashboard.
 * Counts successful public HTML GET pages only — never dashboards,
 * admin, auth or assets. Stores path + day + count, no visitor data.
 * Any failure is swallowed so counting can never break a page.
 */
class CountPageView
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            if ($request->isMethod('GET')
                && $response->getStatusCode() === 200
                && str_contains((string) $response->headers->get('Content-Type'), 'text/html')
                && ! $request->is(
                    'operations*', 'sales*', 'business-development*', 'quality-export*', 'admin*',
                    'login*', 'livewire*', 'up', 'robots.txt', 'sitemap.xml'
                )
                && ! preg_match('/bot|crawl|spider|slurp|preview/i', (string) $request->userAgent())
                && Schema::hasTable('page_views')) {
                $path = '/'.trim($request->path(), '/');
                // V102: Dhaka din — UTC te sokal 6 ghontar visit
                // ager dine count hoto, BD 7/30d window bhul hoto.
                $key = ['path' => mb_substr($path, 0, 255), 'viewed_on' => now('Asia/Dhaka')->toDateString()];
                PageView::query()->insertOrIgnore($key + ['views' => 0]);
                PageView::query()->where($key)->increment('views');
            }
        } catch (\Throwable) {
            // Counting must never break the public site.
        }

        return $response;
    }
}
