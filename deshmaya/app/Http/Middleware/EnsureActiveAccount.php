<?php

namespace App\Http\Middleware;

use App\Enums\StaffRole;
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

        // V142: Viewer read-only holeo direct POST e
        // attendance/daily/message bodlato. Nijer profile,
        // password, presence ar notification state khola thakbe.
        if ($user && ! $user->is_admin) {
            $role = method_exists($user, 'staffRole') ? $user->staffRole() : null;
            // V152: checked-in obosthay Viewer hole nijer
            // session bondho-i korte parto na — check-out/
            // end-break khola thakbe (notun check-in na).
            $allowed = ['profile.update', 'profile.password',
                'presence.heartbeat', 'presence.status',
                'notifications.state', 'attendance.check-out',
                'attendance.break.end'];
            if ($role === StaffRole::Viewer && ! $request->isMethodSafe()
                && ! in_array($request->route()?->getName(), $allowed, true)) {
                $message = 'Viewer account is read-only.';
                if ($request->expectsJson()) {
                    return response()->json(['ok' => false, 'message' => $message], 403);
                }
                // Page flash key alada alada; short message sob
                // dashboard ei dekhabe, raw 403 page na.
                return redirect()->back(302, [], $user->dashboardPath())
                    ->withErrors(['viewer' => $message])
                    ->with('task_error', $message)
                    ->with('sales_error', $message)
                    ->with('conversation_error', $message)
                    ->with('attendance_error', $message)
                    ->with('daily_error', $message)
                    ->with('approval_error', $message)
                    ->with('money_error', $message)
                    ->with('control_error', $message)
                    ->with('bd_error', $message)
                    ->with('quote_error', $message)
                    ->with('quality_error', $message);
            }
        }

        return $next($request);
    }
}
