<?php

namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Models\Task;
use App\Models\TaskChecklist;
use App\Models\TaskTemplate;
use App\Models\WorkIntakeItem;
use App\Services\TaskService;
use Carbon\Carbon;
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
            'due_at' => ['nullable', DateInput::moment()],
            'asset_title' => ['nullable', 'string', 'max:255'],
            'asset_url' => ['nullable', 'url', 'regex:/\Ahttps?:\/\//i', 'max:1000'],
            'asset_type' => ['nullable', 'string', 'max:30'],
            'asset_note' => ['nullable', 'string', 'max:2000'],
            'proof_requirement' => ['nullable', 'string', 'max:500'],
            'checklist' => ['nullable', 'string', 'max:5000'],
            'template_id' => ['nullable', 'integer', 'exists:task_templates,id'],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $assets = [];
        if (filled($validated['asset_title'] ?? null) || filled($validated['asset_url'] ?? null)) {
            $assets[] = [
                'type' => $validated['asset_type'] ?? 'source_link',
                'title' => ($validated['asset_title'] ?? null) ?: 'Source asset',
                'url' => $validated['asset_url'] ?? null,
                'note' => $validated['asset_note'] ?? null,
                'is_required' => true,
            ];
        }
        if (filled($validated['proof_requirement'] ?? null)) {
            $assets[] = [
                'type' => 'proof_requirement',
                'title' => 'Proof required',
                'note' => $validated['proof_requirement'] ?? null,
                'is_required' => true,
            ];
        }

        [$templateBrief, $assets, $templateChecklist] = $this->applyTemplate($validated['template_id'] ?? null, $assets);
        if ($assets === []) { $assets[] = ['type'=>'brief','title'=>$item->title,'note'=>$item->description ?: $item->title,'is_required'=>true]; }
        try {
            $task = $tasks->assign($request->user(), [
                'title' => ($validated['title'] ?? null) ?: $item->title,
                'brief' => ($validated['brief'] ?? null) ?: $templateBrief ?: $item->description,
                'assigned_to' => $validated['assigned_to'],
                'intake_item_id' => $item->id,
                'priority' => $validated['priority'] ?? $item->priority,
                'due_at' => ! empty($validated['due_at'])
                    ? $this->dueAtUtc($validated['due_at']) : $item->due_at,
            ], $assets, array_merge($templateChecklist, $this->checklistLines($validated['checklist'] ?? null)),
                $validated['override_reason'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Task assigned.', ['task_id' => $task->id]);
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
            'due_at' => ['nullable', DateInput::moment()],
            'asset_title' => ['nullable', 'string', 'max:255'],
            'asset_url' => ['nullable', 'url', 'regex:/\Ahttps?:\/\//i', 'max:1000'],
            'asset_type' => ['nullable', 'string', 'max:30'],
            'asset_note' => ['nullable', 'string', 'max:2000'],
            'proof_requirement' => ['nullable', 'string', 'max:500'],
            'checklist' => ['nullable', 'string', 'max:5000'],
            'template_id' => ['nullable', 'integer', 'exists:task_templates,id'],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $assets = [];
        if (filled($validated['asset_title'] ?? null) || filled($validated['asset_url'] ?? null)) {
            $assets[] = [
                'type' => $validated['asset_type'] ?? 'source_link',
                'title' => ($validated['asset_title'] ?? null) ?: 'Source asset',
                'url' => $validated['asset_url'] ?? null,
                'note' => $validated['asset_note'] ?? null,
                'is_required' => true,
            ];
        }
        if (filled($validated['proof_requirement'] ?? null)) {
            $assets[] = [
                'type' => 'proof_requirement', 'title' => 'Proof required',
                'note' => $validated['proof_requirement'] ?? null, 'is_required' => true,
            ];
        }

        [$templateBrief, $assets, $templateChecklist] = $this->applyTemplate($validated['template_id'] ?? null, $assets);
        $validated['due_at'] = $this->dueAtUtc($validated['due_at'] ?? null);
        if (empty($validated['brief']) && $templateBrief) { $validated['brief'] = $templateBrief; }
        if ($assets === []) { $assets[] = ['type'=>'brief','title'=>$validated['title'],'note'=>($validated['brief'] ?? null) ?: $validated['title'],'is_required'=>true]; }
        try {
            $task = $tasks->assign($request->user(), $validated, $assets,
                array_merge($templateChecklist, $this->checklistLines($validated['checklist'] ?? null)),
                $validated['override_reason'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Task assigned.', ['task_id' => $task->id]);
    }

    public function transition(Request $request, Task $task, TaskService $tasks): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'max:20'],
            'reason' => ['nullable', 'string', 'max:500'],
            'proof_url' => ['nullable', 'url', 'regex:/\Ahttps?:\/\//i', 'max:1000'],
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

    public function toggleChecklist(Request $request, TaskChecklist $item, TaskService $tasks): JsonResponse|RedirectResponse
    {
        try {
            $item = $tasks->toggleChecklist($request->user(), $item);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 403);
        }

        return $this->ok($request, $item->is_done ? 'Done: '.$item->label : 'Reopened: '.$item->label,
            ['item_id' => $item->id, 'is_done' => (bool) $item->is_done]);
    }

    public function reassign(Request $request, Task $task, TaskService $tasks): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'due_at' => ['nullable', DateInput::moment()],
            'priority' => ['nullable', 'string', 'in:low,normal,high,urgent'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $validated['due_at'] = $this->dueAtUtc($validated['due_at'] ?? null);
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
            'due_at' => ['nullable', DateInput::moment()],
        ]);

        $item = WorkIntakeItem::create([
            'title' => $validated['title'],
            'source' => in_array($validated['source'] ?? null, WorkIntakeItem::SOURCES, true)
                ? ($validated['source'] ?? 'manual') : 'manual',
            'description' => $validated['description'] ?? null,
            'priority' => $validated['priority'] ?? 'normal',
            'status' => 'new',
            'due_at' => $this->dueAtUtc($validated['due_at'] ?? null),
            'created_by' => $request->user()->id,
        ]);

        return $this->ok($request, 'Added to intake.', ['intake_id' => $item->id]);
    }

    /**
     * OM80: SOP template fills brief (if empty), checklist and SOP
     * asset lines in the assign form. Submitted text always wins.
     *
     * @return array{0: ?string, 1: array, 2: array}
     */
    protected function applyTemplate(?int $templateId, array $assets): array
    {
        if (! $templateId) {
            return [null, $assets, []];
        }
        $template = TaskTemplate::query()->where('is_active', true)->find($templateId);
        if (! $template) {
            return [null, $assets, []];
        }
        foreach ((array) ($template->assets ?? []) as $line) {
            $line = trim((string) $line);
            if ($line !== '') {
                $assets[] = ['type' => 'sop', 'title' => mb_substr($line, 0, 255),
                    'note' => $line, 'is_required' => false];
            }
        }
        $checklist = array_values(array_filter(array_map(
            fn ($line) => trim((string) $line), (array) ($template->checklist ?? []))));

        return [$template->brief, $assets, $checklist];
    }

    /**
     * V102: form er due_at Dhaka wall-clock; app timezone UTC, tai
     * Dhaka hishebe parse kore UTC te store. Khali hole null.
     */
    protected function dueAtUtc(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        return Carbon::parse($value, 'Asia/Dhaka')
            ->setTimezone('UTC')->format('Y-m-d H:i:s');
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
        if ($request->expectsJson() || $request->isMethod('GET')) {
            return response()->json(['ok' => false, 'message' => $message], $code);
        }

        return back()->withInput()->with('task_error', $message);
    }
}
