<?php

namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Models\Task;
use App\Models\TaskChecklist;
use App\Models\TaskTemplate;
use App\Models\WorkIntakeItem;
use App\Services\TaskService;
use App\Support\ContactGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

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
            // V138: user:pass URL chupchap drop hoye required
            // asset faka thakto — clear error diye reject.
            'asset_url' => ['nullable', 'url', 'regex:/\Ahttps?:\/\//i', 'max:1000',
                function ($attribute, $value, $fail) {
                    if (parse_url((string) $value, PHP_URL_USER)
                        || parse_url((string) $value, PHP_URL_PASS)) {
                        $fail('Remove the username/password from the asset link.');
                    }
                }],
            'asset_type' => ['nullable', 'string', 'max:30'],
            'asset_note' => ['nullable', 'string', 'max:2000'],
            'proof_requirement' => ['nullable', 'string', 'max:1000'],
            'checklist' => ['nullable', 'string', 'max:5000'],
            'template_id' => ['nullable', 'integer', 'exists:task_templates,id'],
            'override_reason' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()], // V127: ZWSP reason audit e faka
        ]);

        // V122/V123: buyer phone/email intake description e
        // thake — Sales/OM chara onno assignee er kache raw
        // contact jabe na. V122 sudhu description mask korto;
        // OM er pathano brief/asset_note/proof_requirement o
        // raw save hoto, ekhon seguloo mask.
        $assigneeRole = \App\Models\User::query()->whereKey($validated['assigned_to'])->first()?->role;
        $canSeeContact = in_array($assigneeRole, [\App\Enums\StaffRole::OperationManager, \App\Enums\StaffRole::SalesManager], true);
        if (! $canSeeContact) {
            // V125: title/asset_title/checklist eo buyer
            // contact raw jeto (brief mask holeo).
            foreach (['title', 'brief', 'asset_title', 'asset_note', 'proof_requirement', 'checklist'] as $field) {
                if (filled($validated[$field] ?? null)) {
                    $validated[$field] = ContactGuard::maskText($validated[$field]);
                }
            }
            // V126: wa.me/8801... asset link e number raw beroto.
            if (ContactGuard::contains($validated['asset_url'] ?? null)) {
                $validated['asset_url'] = null;
            }
        }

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
        if (! $canSeeContact && filled($templateBrief)) {
            $templateBrief = ContactGuard::maskText($templateBrief);
        }
        if (! $canSeeContact) {
            // V125: template asset title/note + checklist line
            // eo contact thakte pare.
            foreach ($assets as $ai => $asset) {
                foreach (['title', 'note'] as $ak) {
                    if (filled($asset[$ak] ?? null)) {
                        $assets[$ai][$ak] = ContactGuard::maskText($asset[$ak]);
                    }
                }
            }
            $templateChecklist = array_map(
                fn ($line) => ContactGuard::maskText($line), $templateChecklist);
        }
        $intakeText = $canSeeContact
            ? $item->description
            : ContactGuard::maskText($item->description);
        $intakeTitle = $canSeeContact ? $item->title
            : ContactGuard::maskText($item->title);
        if ($assets === []) { $assets[] = ['type'=>'brief','title'=>$intakeTitle,'note'=>$intakeText ?: $intakeTitle,'is_required'=>true]; }
        try {
            $task = $tasks->assign($request->user(), [
                'title' => ($validated['title'] ?? null) ?: $intakeTitle,
                'brief' => ($validated['brief'] ?? null) ?: $templateBrief ?: $intakeText,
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
            'title' => ['required', 'string', 'max:255', \App\Support\TextGuard::visible()],
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
            'brief' => ['nullable', 'string', 'max:5000'],
            'priority' => ['nullable', 'string', 'in:low,normal,high,urgent'],
            'due_at' => ['nullable', DateInput::moment()],
            'asset_title' => ['nullable', 'string', 'max:255'],
            // V138: user:pass URL chupchap drop hoye required
            // asset faka thakto — clear error diye reject.
            'asset_url' => ['nullable', 'url', 'regex:/\Ahttps?:\/\//i', 'max:1000',
                function ($attribute, $value, $fail) {
                    if (parse_url((string) $value, PHP_URL_USER)
                        || parse_url((string) $value, PHP_URL_PASS)) {
                        $fail('Remove the username/password from the asset link.');
                    }
                }],
            'asset_type' => ['nullable', 'string', 'max:30'],
            'asset_note' => ['nullable', 'string', 'max:2000'],
            'proof_requirement' => ['nullable', 'string', 'max:1000'],
            'checklist' => ['nullable', 'string', 'max:5000'],
            'template_id' => ['nullable', 'integer', 'exists:task_templates,id'],
            'override_reason' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()], // V127: ZWSP reason audit e faka
        ]);

        // V123: direct task eo intake er moto — Sales/OM chara
        // onno assignee er brief/asset/proof note e buyer
        // phone/email raw jabe na.
        $assigneeRole = \App\Models\User::query()->whereKey($validated['assigned_to'])->first()?->role;
        $canSeeContact = in_array($assigneeRole, [\App\Enums\StaffRole::OperationManager, \App\Enums\StaffRole::SalesManager], true);
        if (! $canSeeContact) {
            // V125: title/asset_title/checklist eo buyer
            // contact raw jeto (brief mask holeo).
            foreach (['title', 'brief', 'asset_title', 'asset_note', 'proof_requirement', 'checklist'] as $field) {
                if (filled($validated[$field] ?? null)) {
                    $validated[$field] = ContactGuard::maskText($validated[$field]);
                }
            }
            // V126: wa.me/8801... asset link e number raw beroto.
            if (ContactGuard::contains($validated['asset_url'] ?? null)) {
                $validated['asset_url'] = null;
            }
        }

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
        if (! $canSeeContact && filled($templateBrief)) {
            $templateBrief = ContactGuard::maskText($templateBrief);
        }
        if (! $canSeeContact) {
            // V125: template asset title/note + checklist line
            // eo contact thakte pare.
            foreach ($assets as $ai => $asset) {
                foreach (['title', 'note'] as $ak) {
                    if (filled($asset[$ak] ?? null)) {
                        $assets[$ai][$ak] = ContactGuard::maskText($asset[$ak]);
                    }
                }
            }
            $templateChecklist = array_map(
                fn ($line) => ContactGuard::maskText($line), $templateChecklist);
        }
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
            // V125: ZWSP-only reason/proof blank record hoto.
            'reason' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()],
            // V138: user:pass proof URL drop hoye purono proof
            // photo delete hoye jeto — reject (SalesTools moto).
            'proof_url' => ['nullable', 'url', 'regex:/\Ahttps?:\/\//i', 'max:1000',
                function ($attribute, $value, $fail) {
                    if (parse_url((string) $value, PHP_URL_USER)
                        || parse_url((string) $value, PHP_URL_PASS)) {
                        $fail('Remove the username/password from the proof link.');
                    }
                }],
            'proof_note' => ['nullable', 'string', 'max:2000', \App\Support\TextGuard::visible()],
            'proof_type' => ['nullable', 'string', 'max:30'],
            'progress' => ['nullable', 'integer', 'min:0', 'max:100'],
            'proof_attachment' => ['nullable', 'file', 'max:10240'],
        ]);

        // V109: proof note / blocked-rework reason review ar
        // team dekhe — buyer phone/email save hole leak
        // (price note V108 er motoi guard). fail() withInput
        // dey, _form shoho fire jay.
        if (ContactGuard::contains($validated['proof_note'] ?? null)) {
            return $this->fail($request,
                'Do not put a phone number or email in a proof note.', 422);
        }
        if (ContactGuard::contains($validated['reason'] ?? null)) {
            return $this->fail($request,
                'Do not put a phone number or email in the reason.', 422);
        }

        if ($request->hasFile('proof_attachment') && $validated['status'] !== 'submitted') {
            return $this->fail($request,
                'Attachments can only be added when submitting a task for review.', 422);
        }

        $proofPath = null;
        if ($request->hasFile('proof_attachment')) {
            $existingProofUrl = $validated['proof_url'] ?? null;
            $proofPath = $request->file('proof_attachment')
                ->store('task-proofs/'.$task->id, 'local');
            if (! is_string($proofPath) || $proofPath === '') {
                return $this->fail($request, 'Attachment could not be saved. Try again.', 500);
            }

            $validated['proof_url'] = route('tasks.proof-photo', $task);
            $validated['proof_path'] = $proofPath;
            $validated['proof_type'] = 'attachment';
            if (filled($existingProofUrl)) {
                $validated['proof_note'] = trim(
                    (($validated['proof_note'] ?? '') ? $validated['proof_note']."\n" : '')
                    .'Link: '.$existingProofUrl);
            }
        }

        try {
            $task = $tasks->transition($request->user(), $task, $validated['status'], $validated);
        } catch (\DomainException $e) {
            if ($proofPath) {
                Storage::disk('local')->delete($proofPath);
            }

            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Task moved to '.$task->statusLabel().'.',
            ['task_id' => $task->id, 'status' => $task->status]);
    }

    public function toggleChecklist(Request $request, TaskChecklist $item, TaskService $tasks): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'is_done' => ['nullable', 'boolean'],
        ]);
        try {
            $item = $tasks->toggleChecklist($request->user(), $item,
                array_key_exists('is_done', $validated) && $validated['is_done'] !== null
                    ? (bool) $validated['is_done'] : null);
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
            // V139: ZWSP-only reason audit e faka thakto.
            'reason' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()],
            'expected_state' => ['nullable', 'string', 'max:64'],
        ]);

        // V105: due_at field pathiye faka rakhle clear korte chay —
        // age array_filter null fele dito, purono date theke jeto.
        $validated['clear_due_at'] = array_key_exists('due_at', $validated)
            && ! filled($validated['due_at']);
        $validated['due_at'] = $this->dueAtUtc($validated['due_at'] ?? null);
        try {
            $tasks->reassign($request->user(), $task, $validated,
                $validated['reason'] ?? null, $validated['expected_state'] ?? null);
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
            'title' => ['required', 'string', 'max:255', \App\Support\TextGuard::visible()],
            'source' => ['nullable', 'string', 'max:30'],
            'description' => ['nullable', 'string', 'max:5000'],
            'priority' => ['nullable', 'string', 'in:low,normal,high,urgent'],
            'due_at' => ['nullable', DateInput::moment()],
        ]);

        // V114: manual intake double submit duplicate hoto.
        $source = in_array($validated['source'] ?? null, WorkIntakeItem::SOURCES, true)
            ? ($validated['source'] ?? 'manual') : 'manual';
        $dueAt = $this->dueAtUtc($validated['due_at'] ?? null);
        $existing = WorkIntakeItem::query()
            ->where('created_by', $request->user()->id)
            ->where('title', $validated['title'])
            ->where('source', $source)
            ->where('priority', $validated['priority'] ?? 'normal')
            ->where('status', 'new')
            ->where('created_at', '>=', now()->subMinutes(2))
            ->latest('id')->limit(5)->get()
            ->first(fn ($i) => ($i->description ?? null) === ($validated['description'] ?? null)
                && ($i->due_at?->format('Y-m-d H:i:s')) === ($dueAt
                    ? \Carbon\Carbon::parse($dueAt)->format('Y-m-d H:i:s') : null));
        if ($existing) {
            return $this->ok($request, 'Added to intake.', ['intake_id' => $existing->id]);
        }

        $item = WorkIntakeItem::create([
            'title' => $validated['title'],
            'source' => $source,
            'description' => $validated['description'] ?? null,
            'priority' => $validated['priority'] ?? 'normal',
            'status' => 'new',
            'due_at' => $dueAt,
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
        // Legacy template JSON e nested array thakle (string)
        // cast e "Array to string" 500 hoto — sudhu scalar
        // line nao, baki bad.
        foreach ((array) ($template->assets ?? []) as $line) {
            if (! is_scalar($line)) {
                continue;
            }
            $line = trim((string) $line);
            if ($line !== '') {
                $assets[] = ['type' => 'sop', 'title' => mb_substr($line, 0, 255),
                    'note' => $line, 'is_required' => false];
            }
        }
        $checklist = array_values(array_filter(array_map(
            fn ($line) => trim((string) $line),
            array_filter((array) ($template->checklist ?? []),
                fn ($line) => is_scalar($line)))));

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

        return DateInput::dueAtUtc($value);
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
