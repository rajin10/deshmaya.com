<?php

namespace App\Http\Controllers;

use App\Services\PresenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Authenticated presence endpoints (dashboard Step 3).
 * Web routes + auth middleware + throttle; CSRF via web middleware.
 */
class PresenceController extends Controller
{
    public function heartbeat(Request $request, PresenceService $presence): JsonResponse
    {
        $validated = $request->validate([
            'activity_recent' => ['nullable', 'boolean'],
            'path' => ['nullable', 'string', 'max:2048'],
        ]);

        $user = $request->user();
        $record = $presence->touch(
            $user,
            (bool) ($validated['activity_recent'] ?? false),
            $validated['path'] ?? null,
            $request->ip(),
            $request->userAgent(),
        );

        return response()->json([
            'ok' => true,
            'status' => $record ? $presence->statusFor($user) : PresenceService::STARTING,
            'server_time' => now()->toIso8601String(),
            'next_heartbeat_seconds' => (int) config('dashboard.heartbeat_minutes', 5) * 60,
        ]);
    }

    public function status(Request $request, PresenceService $presence): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:away,online'],
        ]);

        $user = $request->user();
        $record = $presence->setManualStatus($user, $validated['status']);
        $status = $record ? $presence->statusFor($user) : PresenceService::STARTING;

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'status' => $status]);
        }

        return back()->with('presence_status', $status);
    }
}
