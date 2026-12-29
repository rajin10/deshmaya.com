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
            'checklist' => ['nullable', 'array', 'max:100'],
            'checklist.*' => ['nullable', 'string', 'max:255'],
            'defect_reason' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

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
