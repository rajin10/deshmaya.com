<?php

namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Models\DailyUpdate;
use App\Services\DailyUpdateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Daily update endpoints (Step 7). Rules live in DailyUpdateService. */
class DailyUpdateController extends Controller
{
    public function store(Request $request, DailyUpdateService $updates): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'plan' => ['nullable', 'string', 'max:5000', \App\Support\TextGuard::visible()],
            'done' => ['nullable', 'string', 'max:5000', \App\Support\TextGuard::visible()],
            'blockers' => ['nullable', 'string', 'max:5000', \App\Support\TextGuard::visible()],
            'tomorrow' => ['nullable', 'string', 'max:5000', \App\Support\TextGuard::visible()],
            'status' => ['nullable', 'string', 'in:draft,submitted'],
            'work_date' => ['nullable', DateInput::day()],
        ]);
        // V143: TrimStrings skipped for this route
        // (bootstrap/app.php) so visible() sees invisible-only
        // text; trim now (bd/notes pattern).
        $validated = \App\Support\TextGuard::trimValidated($validated);

        try {
            $update = $updates->submit($request->user(), $validated,
                $validated['status'] ?? 'submitted', $validated['work_date'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request,
            $update->status === 'submitted' ? 'Daily update submitted.' : 'Daily update draft saved.',
            ['daily_update_id' => $update->id, 'status' => $update->status]);
    }

    public function review(Request $request, DailyUpdate $dailyUpdate, DailyUpdateService $updates): JsonResponse|RedirectResponse
    {
        if (! $updates->isManager($request->user())) {
            return $this->fail($request, 'Only the Operation Manager can review daily updates.', 403);
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approved,needs_correction'],
            'review_note' => ['nullable', 'string', 'max:2000', \App\Support\TextGuard::visible()],
            // V173: stale page er approve bondho.
            'expected_stamp' => ['nullable', 'string', 'max:64'],
        ]);
        // V143: review route o TrimStrings-except, trim ekhane.
        $validated = \App\Support\TextGuard::trimValidated($validated);

        try {
            $update = $updates->review($request->user(), $dailyUpdate,
                $validated['decision'], $validated['review_note'] ?? null,
                $validated['expected_stamp'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        // V126: review flash alada key — na hole OM er nijer
        // unsaved draft localStorage theke muche jeto.
        if (! $request->expectsJson()) {
            return back()->with('daily_update_review_status',
                'Daily update '.$update->statusLabel().'.');
        }

        return $this->ok($request, 'Daily update '.$update->statusLabel().'.',
            ['daily_update_id' => $update->id, 'status' => $update->status]);
    }

    protected function ok(Request $request, string $message, array $data = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(array_merge(['ok' => true, 'message' => $message], $data));
        }

        return back()->with('daily_update_status', $message);
    }

    protected function fail(Request $request, string $message, int $code): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->isMethod('GET')) {
            return response()->json(['ok' => false, 'message' => $message], $code);
        }

        return back()->withInput()->with('daily_update_error', $message);
    }
}
