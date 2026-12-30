<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Services\QualityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Quality review endpoint (Step 7). OM only; rules in QualityService. */
class QualityReviewController extends Controller
{
    public function store(Request $request, Task $task, QualityService $quality): JsonResponse|RedirectResponse
    {
        if (! $quality->isManager($request->user())) {
            return $this->fail($request, 'Only the Operation Manager can review quality.', 403);
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approved,rework'],
            'score' => ['nullable', 'integer', 'min:1', 'max:5'],
            // V126: cap task er asol checklist count — 101+ item
            // task review e atke jeto (422) chirodin.
            'checklist' => ['nullable', 'array', 'max:'.max(100, $task->checklist()->count())],
            // V121: tick sudhu 0/1 — age jekono string value
            // label-key diye stored checklist e dhuke jeto.
            'checklist.*' => ['in:0,1'],
            // V120: invisible-only defect/note blank review hoto.
            'defect_reason' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()],
            'note' => ['nullable', 'string', 'max:2000', \App\Support\TextGuard::visible()],
        ]);
        // TrimStrings skipped for this route (bootstrap/app.php)
        // so visible() sees invisible-only defect reason; trim now.
        $validated = \App\Support\TextGuard::trimValidated($validated);

        // V121: checklist key/defect/note e phone-email rakha
        // jeto — key label hishebe save hoye sob page e beroto.
        foreach (array_keys($validated['checklist'] ?? []) as $key) {
            if (\App\Support\ContactGuard::contains((string) $key)) {
                return $this->fail($request,
                    'Do not put a phone number or email in the review.', 422);
            }
        }
        if (\App\Support\ContactGuard::contains($validated['defect_reason'] ?? null)
            || \App\Support\ContactGuard::contains($validated['note'] ?? null)) {
            return $this->fail($request,
                'Do not put a phone number or email in the review.', 422);
        }
        // V139: defect+note e bhag kora phone/email alada alada
        // pass korto, eksathe dekhaito. Jora o check.
        $parts = array_values(array_filter([
            $validated['defect_reason'] ?? null,
            $validated['note'] ?? null,
        ], fn ($t) => $t !== null && trim($t) !== ''));
        if (count($parts) > 1
            && (\App\Support\ContactGuard::contains(implode('', $parts))
                || \App\Support\ContactGuard::contains(implode(' ', $parts)))) {
            return $this->fail($request,
                'Do not put a phone number or email in the review.', 422);
        }
        // V121: key sudhu ei task er checklist item id hobe;
        // label/onno id ele review hobe na (service o atkay,
        // kintu label-key age service porjonto pouchato).
        $validIds = $task->checklist()->pluck('id')
            ->map(fn ($id) => (int) $id)->flip();
        foreach (array_keys($validated['checklist'] ?? []) as $key) {
            if (! $validIds->has((int) $key)
                || (string) (int) $key !== (string) $key) {
                return $this->fail($request,
                    'Checklist changed. Refresh the page, then review again.', 422);
            }
        }

        try {
            $review = $quality->review($request->user(), $task,
                $validated['decision'],
                isset($validated['score']) ? (int) $validated['score'] : null,
                $validated['checklist'] ?? [],
                $validated['defect_reason'] ?? null,
                $validated['note'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request,
            $review->decision === 'approved' ? 'Quality approved.' : 'Sent back for rework.',
            ['qa_review_id' => $review->id, 'task_id' => $task->id,
                'decision' => $review->decision, 'score' => $review->score]);
    }

    protected function ok(Request $request, string $message, array $data = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(array_merge(['ok' => true, 'message' => $message], $data));
        }

        return back()->with('quality_status', $message);
    }

    protected function fail(Request $request, string $message, int $code): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->isMethod('GET')) {
            return response()->json(['ok' => false, 'message' => $message], $code);
        }

        return back()->withInput()->with('quality_error', $message);
    }
}
