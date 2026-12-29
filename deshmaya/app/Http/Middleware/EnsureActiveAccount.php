<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * V95: deactivated account panel e dhukte pare na, kintu purono
 * session theke direct POST/GET e OM/Sales write ar export hoto
 * (V94 e sudhu BD guard chilo). Ekhon puro dashboard auth group
 * ei badha. Null-safe: is_active null (purono row) hole badha na.
 */
class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->is_active === false) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Your account is inactive. Ask OM.',
                ], 403);
            }

            abort(403, 'Your account is inactive. Ask OM.');
        }

        return $next($request);
    }
}
