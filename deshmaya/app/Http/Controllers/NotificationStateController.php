<?php

namespace App\Http\Controllers;

use App\Models\NotificationState;
use App\Services\ActionCentreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Notification read/working state (OM95, Sales73, BD62).
 * Own state only: the row always belongs to the signed-in user.
 * Mark-all marks every current Action Centre item for this user,
 * so the badge clears on all devices and new items still show.
 */
class NotificationStateController extends Controller
{
    public function store(Request $request, ActionCentreService $actions): JsonResponse
    {
        $v = $request->validate([
            'key' => ['nullable', 'string', 'max:191'],
            'state' => ['required', 'in:read,working'],
            'all' => ['nullable', 'boolean'],
        ]);
        $user = $request->user();

        try {
            if (! empty($v['all'])) {
                $keys = $actions->forUser($user)['items']
                    ->pluck('key')->filter()->unique()->values();
                foreach ($keys as $key) {
                    NotificationState::updateOrCreate(
                        ['user_id' => $user->id, 'notification_key' => $key],
                        ['state' => NotificationState::READ]);
                }

                return response()->json(['ok' => true, 'marked' => $keys->count()]);
            }

            if (empty($v['key'])) {
                return response()->json(['ok' => false, 'message' => 'Notification key needed.'], 422);
            }

            NotificationState::updateOrCreate(
                ['user_id' => $user->id, 'notification_key' => $v['key']],
                ['state' => $v['state']]);

            return response()->json(['ok' => true, 'state' => $v['state']]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => 'Notification state is starting.'], 503);
        }
    }
}
