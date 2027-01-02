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
                // V115: cap er baire item o mark hobe (age 50
                // cap e badge kokhono clear hoto na).
                $keys = $actions->forUser($user, 1000)['items']
                    ->pluck('key')->filter()->unique()->values();
                // V123: age thekei read row dirty hoy na bole
                // updated_at purono thakto; porer mark-all e
                // watermark egiye gele cap er baire read gula
                // badge e abar fire asto. Sob marked key ek-i
                // somoy e touch, watermark o sei somoy-i.
                // V158: updateOrCreate race e ekshathe duita
                // mark-read unique(user,key) te 500 dito. Ek
                // upsert ei sob key + watermark, state/updated_at
                // update hobe, created_at ager tai thakbe.
                $now = now();
                $rows = $keys->map(fn ($key) => [
                    'user_id' => $user->id,
                    'notification_key' => $key,
                    'state' => NotificationState::READ,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                // Watermark: badge cap er baire read count bujhbe.
                $rows[] = [
                    'user_id' => $user->id,
                    'notification_key' => '__all_read__',
                    'state' => NotificationState::READ,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                NotificationState::upsert($rows,
                    ['user_id', 'notification_key'],
                    ['state', 'updated_at']);

                return response()->json(['ok' => true, 'marked' => $keys->count()]);
            }

            if (empty($v['key']) || $v['key'] === '__all_read__') {
                return response()->json(['ok' => false, 'message' => 'Notification key needed.'], 422);
            }

            // V128: jekono banano key save hoto — row bare,
            // fake read badge komiye dito. Sudhu ekhonkar
            // Action Centre item er key cholbe.
            $knownKeys = $actions->forUser($user, 1000)['items']
                ->pluck('key')->filter()->unique();
            if (! $knownKeys->contains($v['key'])) {
                return response()->json(['ok' => false,
                    'message' => 'Notification not found. Refresh the page.'], 422);
            }

            // V158: single mark eo upsert — concurrent double
            // tap e unique violation 500 na, sesh state-i thakbe.
            $now = now();
            NotificationState::upsert([[
                'user_id' => $user->id,
                'notification_key' => $v['key'],
                'state' => $v['state'],
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['user_id', 'notification_key'], ['state', 'updated_at']);

            return response()->json(['ok' => true, 'state' => $v['state']]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => 'Notification state is starting.'], 503);
        }
    }
}
