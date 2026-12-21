<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DiscardHoneypotSubmission
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('contact.submit', 'request-quote.submit', 'blog.submit.store') && filled($request->input('website'))) {
            if ($request->routeIs('request-quote.submit')) {
                return back()->with('status', 'Thank you. Your submission has been received.');
            }

            if ($request->routeIs('blog.submit.store')) {
                return to_route('blog.submit')->with('status', 'Thank you for sharing your story. Our editorial team will review it before anything is published.');
            }

            return to_route('contact')->with('status', 'Thank you. Your submission has been received.');
        }

        return $next($request);
    }
}
