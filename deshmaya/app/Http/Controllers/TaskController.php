<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\WorkIntakeItem;
use App\Services\TaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Task endpoints (dashboard Step 5). Authorization and status rules
 * live in TaskService; JSON for fetch, redirect-back for Blade forms.
 */
class TaskController extends Controller
{
    /** OM assigns an intake item with its source-asset bundle. */
    public function assignIntake(Request $request, WorkIntakeItem $item, TaskService $tasks): JsonResponse|RedirectResponse
    {
        if (! $tasks->isManager($request->user())) {
            return $this->fail($request, 'Only the Operation Manager can assign work.', 403);
        }

        $validated = $request->validate([
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
            'title' => ['nullable', 'string', 'max:255'],
            'brief' => ['nullable', 'string', 'max:5000'],
            'priority' => ['nullable', 'string', 'in:low,normal,high,urgent'],
            'due_at' => ['nullable', 'date'],
            'asset_title' => ['nullable', 'string', 'max:255'],
            'asset_url' => ['nullable', 'string', 'max:1000'],
            'asset_type' => ['nullable', 'string', 'max:30'],
            'asset_note' => ['nullable', 'string', 'max:2000'],
            'proof_requirement' => ['nullable', 'string', 'max:500'],
            'checklist' => ['nullable', 'string', 'max:5000'],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $assets = [];
        if (filled($validated['asset_title'] ?? null) || filled($validated['asset_url'] ?? null)) {
            $assets[] = [
                'type' => $validated['asset_type'] ?? 'source_link',
                'title' => $validated['asset_title'] ?: 'Source asset',
                'url' => $validated['asset_url'] ?? null,
                'note' => $validated['asset_note'] ?? null,
                'is_required' => true,
            ];
        }
        if (filled($validated['proof_requirement'] ?? null)) {
            $assets[] = [
                'type' => 'proof_requirement',
                'title' => 'Proof required',
                'note' => $validated['proof_requirement'],
                'is_required' => true,
            ];
        }

        if ($assets === []) { $assets[] = ['type'=>'brief','title'=>$item->title,'note'=>$item->description,'is_required'=>true]; }
        try {
            $task = $tasks->assign($request->user(), [
                'title' => $validated['title'] ?: $item->title,
                'brief' => $validated['brief'] ?? $item->description,
                'assigned_to' => $validated['assigned_to'],
                'intake_item_id' => $item->id,
                'priority' => $validated['priority'] ?? $item->priority,
                'due_at' => $validated['due_at'] ?? $item->due_at,
            ], $assets, $this->checklistLines($validated['checklist'] ?? null),
                $validated['override_reason'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Task assigned with source assets.', ['task_id' => $task->id]);
    }

    /** OM creates a direct task (no intake item). */
    public function store(Request $request, TaskService $tasks): JsonResponse|RedirectResponse
    {
        if (! $tasks->isManager($request->user())) {
            return $this->fail($request, 'Only the Operation Manager can assign work.', 403);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
            'brief' => ['nullable', 'string', 'max:5000'],
            'priority' => ['nullable', 'string', 'in:low,normal,high,urgent'],
            'due_at' => ['nullable', 'date'],
            'asset_title' => ['nullable', 'string', 'max:255'],
            'asset_url' => ['nullable', 'string', 'max:1000'],
            'asset_type' => ['nullable', 'string', 'max:30'],
            'asset_note' => ['nullable', 'string', 'max:2000'],
            'proof_requirement' => ['nullable', 'string', 'max:500'],
            'checklist' => ['nullable', 'string', 'max:5000'],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $assets = [];
        if (filled($validated['asset_title'] ?? null) || filled($validated['asset_url'] ?? null)) {
            $assets[] = [
                'type' => $validated['asset_type'] ?? 'source_link',
                'title' => $validated['asset_title'] ?: 'Source asset',
                'url' => $validated['asset_url'] ?? null,
                'note' => $validated['asset_note'] ?? null,
                'is_required' => true,
            ];
        }
        if (filled($validated['proof_requirement'] ?? null)) {
            $assets[] = [
                'type' => 'proof_requirement', 'title' => 'Proof required',
                'note' => $validated['proof_requirement'], 'is_required' => true,
            ];
        }

        if ($assets === []) { $assets[] = ['type'=>'brief','title'=>$validated['title'],'note'=>$validated['brief'] ?? null,'is_required'=>true]; }
        try {
            $task = $tasks->assign($request->user(), $validated, $assets,
                $this->checklistLines($validated['checklist'] ?? null),
                $validated['override_reason'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Task assigned with source assets.', ['task_id' => $task->id]);
    }

    public function transition(Request $request, Task $task, TaskService $tasks): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'max:20'],
            'reason' => ['nullable', 'string', 'max:500'],
            'proof_url' => ['nullable', 'string', 'max:1000'],
            'proof_note' => ['nullable', 'string', 'max:2000'],
            'proof_type' => ['nullable', 'string', 'max:30'],
            'progress' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        try {
            $task = $tasks->transition($request->user(), $task, $validated['status'], $validated);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Task moved to '.$task->statusLabel().'.',
            ['task_id' => $task->id, 'status' => $task->status]);
    }

    public function reassign(Request $request, Task $task, TaskService $tasks): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'due_at' => ['nullable', 'date'],
            'priority' => ['nullable', 'string', 'in:low,normal,high,urgent'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $tasks->reassign($request->user(), $task, $validated, $validated['reason'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Task updated.', ['task_id' => $task->id]);
    }

    /** OM adds a manual intake item (where work is needed). */
    public function storeIntake(Request $request, TaskService $tasks): JsonResponse|RedirectResponse
    {
        if (! $tasks->isManager($request->user())) {
            return $this->fail($request, 'Only the Operation Manager can add intake.', 403);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:30'],
            'description' => ['nullable', 'string', 'max:5000'],
            'priority' => ['nullable', 'string', 'in:low,normal,high,urgent'],
            'due_at' => ['nullable', 'date'],
        ]);

        $item = WorkIntakeItem::create([
            'title' => $validated['title'],
            'source' => in_array($validated['source'] ?? null, WorkIntakeItem::SOURCES, true)
                ? $validated['source'] : 'manual',
            'description' => $validated['description'] ?? null,
            'priority' => $validated['priority'] ?? 'normal',
            'status' => 'new',
            'due_at' => $validated['due_at'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return $this->ok($request, 'Added to work intake.', ['intake_id' => $item->id]);
    }

    protected function checklistLines(?string $text): array
    {
        if (! filled($text)) {
            return [];
        }

        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $text))));
    }

    protected function ok(Request $request, string $message, array $data = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(array_merge(['ok' => true, 'message' => $message], $data));
        }

        return back()->with('task_status', $message);
    }

    protected function fail(Request $request, string $message, int $code): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $code !== 422) {
            return response()->json(['ok' => false, 'message' => $message], $code);
        }

        return back()->withInput()->with('task_error', $message);
    }
}
