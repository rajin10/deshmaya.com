<?php

namespace App\Services;

use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\TaskChecklist;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work intake + assign-with-source-assets + task flow (Step 5).
 *
 * Rules locked with Fahad: task + brief + source assets + template/SOP
 * + proof requirement travel together; a missing required asset blocks
 * assignment unless the Operation Manager overrides with a reason
 * (audit-logged). Blocked needs a reason, submitted needs proof,
 * approved/rework are OM decisions.
 */
class TaskService
{
    public function available(): bool
    {
        try {
            return Schema::hasTable('tasks') && Schema::hasTable('work_intake_items');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function isManager(?User $user): bool
    {
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    /** V136: legacy public proof URL theke storage path. */
    public static function legacyProofPath(?string $proofUrl): ?string
    {
        if (! $proofUrl) {
            return null;
        }
        $path = parse_url($proofUrl, PHP_URL_PATH) ?: '';
        $pos = strpos($path, '/storage/task-proofs/');
        if ($pos === false) {
            return null;
        }
        // V137: %2e%2e%2f diye task-proofs er baire berono
        // jeto (traversal). Decode er pore sudhu asol
        // task-proofs/<id>/<file> shape-i cholbe.
        $decoded = urldecode(substr($path, $pos + strlen('/storage/')));

        return preg_match('#^task-proofs/\d+/[^/]+$#', $decoded)
            ? $decoded : null;
    }

    /**
     * Assign a task (optionally from an intake item) with its asset
     * bundle. $assets: list of [type,title,url,path,note,is_required].
     * $checklist: list of labels.
     *
     * @throws \DomainException when a required asset is missing and no
     *                          OM override reason is given.
     */
    public function assign(User $actor, array $data, array $assets = [], array $checklist = [], ?string $overrideReason = null): Task
    {
        // V131: storage 100 line cap, dedupe full list milato —
        // 101+ line e double-submit duplicate task banato.
        $checklist = array_slice(array_values($checklist), 0, 100);
        // V90: inactive / non-staff ke task dile kaj hariye jay
        // (login korte pare na). Picker e na thakleo stale page
        // theke submit hote pare, tai server ei badha.
        $this->assertAssignable(isset($data['assigned_to']) ? (int) $data['assigned_to'] : null);

        $missing = $this->missingRequiredAssets($assets);

        if ($missing !== [] && ! filled($overrideReason)) {
            throw new \DomainException(
                'Missing required source asset(s): '.implode(', ', $missing)
                .'. Add the asset bundle or give an override reason.');
        }

        if ($missing !== [] && ! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can override a missing required asset.');
        }

        return DB::transaction(function () use ($actor, $data, $assets, $checklist, $missing, $overrideReason) {
            // V94: assigned/done intake theke abar task banano jeto
            // (stale page / double submit) — kaj duplicate hoto.
            // Transaction er vitore lock diye check, race o badha.
            if (! empty($data['intake_item_id'])) {
                $intake = WorkIntakeItem::whereKey($data['intake_item_id'])
                    ->lockForUpdate()->first();
                if (! $intake
                    || ! in_array($intake->status, ['new', 'organised'], true)) {
                    throw new \DomainException(
                        'This intake item is no longer open.');
                }
            } else {
                // V112: direct task double click / retry te ek-i
                // kaj duibar assign hoto. Actor lock kore 2 minute
                // er moddhe hubohu ek task thakle setai ferot.
                User::whereKey($actor->id)->lockForUpdate()->first();
                $priority = in_array($data['priority'] ?? null, Task::PRIORITIES, true)
                    ? $data['priority'] : 'normal';
                $dueAt = filled($data['due_at'] ?? null)
                    ? Carbon::parse($data['due_at'])
                        ->setTimezone(config('app.timezone', 'UTC'))
                        ->format('Y-m-d H:i:s') : null;
                $duplicate = Task::query()
                    ->where('assigned_by', $actor->id)
                    ->where('assigned_to', $data['assigned_to'])
                    ->where('title', $data['title'])
                    ->where('priority', $priority)
                    // V118: approved (done) task dedupe e thakle
                    // ek-i kaj abar assign kora jeto na, purono
                    // tai ferot asto. Sudhu open/waiting dedupe.
                    ->whereNotIn('status', ['cancelled', 'approved'])
                    ->where('created_at', '>=', now()->subMinutes(2))
                    ->when(filled($data['brief'] ?? null),
                        fn ($q) => $q->where('brief', $data['brief']),
                        fn ($q) => $q->where(fn ($w) => $w->whereNull('brief')->orWhere('brief', '')))
                    ->when($dueAt,
                        fn ($q) => $q->where('due_at', $dueAt),
                        fn ($q) => $q->whereNull('due_at'))
                    ->with(['assets', 'checklist'])
                    ->latest('id')->limit(5)->get();
                // V114: asset/checklist alada hole notun task —
                // corrected asset URL purono task e hariye jeto.
                $assetKey = fn (array $rows) => collect($rows)
                    ->filter(fn ($a) => filled($a['title'] ?? null))
                    ->map(fn ($a) => [
                        in_array($a['type'] ?? null, \App\Models\TaskAsset::TYPES, true)
                            ? $a['type'] : 'source_link',
                        (string) $a['title'],
                        (string) (safe_web_url($a['url'] ?? null) ?? ''),
                        (string) ($a['note'] ?? ''),
                    ])->values()->all();
                $checkKey = fn (array $rows) => collect($rows)
                    ->filter(fn ($label) => filled($label))
                    ->map(fn ($label) => mb_substr(trim((string) $label), 0, 255))
                    ->values()->all();
                foreach ($duplicate as $candidate) {
                    $oldAssets = $candidate->assets->sortBy('sort')
                        ->map(fn ($a) => ['type' => $a->type, 'title' => $a->title,
                            'url' => $a->url, 'note' => $a->note])->all();
                    $oldChecklist = $candidate->checklist->sortBy('sort')
                        ->pluck('label')->all();
                    if ($assetKey($oldAssets) === $assetKey($assets)
                        && $checkKey($oldChecklist) === $checkKey($checklist)) {
                        return $candidate->fresh(['assets', 'checklist', 'assignee']);
                    }
                }
            }

            $task = Task::create([
                'title' => $data['title'],
                'brief' => $data['brief'] ?? null,
                'assigned_to' => $data['assigned_to'],
                'assigned_by' => $actor->id,
                'intake_item_id' => $data['intake_item_id'] ?? null,
                'status' => 'new',
                'priority' => in_array($data['priority'] ?? null, Task::PRIORITIES, true)
                    ? $data['priority'] : 'normal',
                'planned_start_at' => $data['planned_start_at'] ?? null,
                'due_at' => $data['due_at'] ?? null,
            ]);

            foreach (array_values($assets) as $i => $asset) {
                if (! filled($asset['title'] ?? null)) {
                    continue;
                }
                $task->assets()->create([
                    'type' => in_array($asset['type'] ?? null, \App\Models\TaskAsset::TYPES, true)
                        ? $asset['type'] : 'source_link',
                    'title' => $asset['title'],
                    'url' => safe_web_url($asset['url'] ?? null),
                    'path' => $asset['path'] ?? null,
                    'note' => $asset['note'] ?? null,
                    'is_required' => (bool) ($asset['is_required'] ?? false),
                    'sort' => $i,
                ]);
            }

            // V88: max 100 item, label 255 char (DB column) — lomba
            // line age DB error / hajar item slow page korto.
            foreach (array_slice(array_values($checklist), 0, 100) as $i => $label) {
                if (filled($label)) {
                    $task->checklist()->create([
                        'label' => mb_substr(trim((string) $label), 0, 255),
                        'sort' => $i,
                    ]);
                }
            }

            if ($task->intake_item_id) {
                WorkIntakeItem::whereKey($task->intake_item_id)
                    ->update(['status' => 'assigned']);
            }

            // Step 6: task thread travels with the task (guarded).
            try {
                app(ConversationService::class)->systemMessage($task, $actor,
                    'Task assigned to '.($task->assignee?->name ?? 'team member')
                    .' by '.$actor->name.'. Source assets are attached to this task.');
            } catch (\Throwable $e) {
                report($e);
            }

            Audit::log('task.assigned', $task, after: [
                'assigned_to' => $task->assigned_to,
                'due_at' => $task->due_at?->toIso8601String(),
                'assets' => $task->assets()->count(),
                'missing_required' => $missing,
            ], reason: $overrideReason, actor: $actor);

            return $task->fresh(['assets', 'checklist', 'assignee']);
        });
    }

    /** Assignee must be active staff (role or admin). */
    private function assertAssignable(?int $userId): void
    {
        $assignee = $userId ? User::find($userId) : null;
        if (! $assignee || $assignee->is_active === false
            || ($assignee->role === null && ! $assignee->is_admin)) {
            throw new \DomainException('Choose an active staff member.');
        }
    }

    /** @return array<int, string> titles of required-but-absent assets */
    public function missingRequiredAssets(array $assets): array
    {
        $present = collect($assets)->filter(
            fn ($a) => filled($a['url'] ?? null) || filled($a['path'] ?? null) || filled($a['note'] ?? null));

        $missing = collect($assets)
            ->filter(fn ($a) => ! empty($a['is_required']))
            ->reject(fn ($a) => filled($a['url'] ?? null) || filled($a['path'] ?? null) || filled($a['note'] ?? null))
            ->map(fn ($a) => $a['title'] ?? 'Untitled asset')
            ->values()->all();

        // A task with no source asset at all is not ready to assign.
        if ($present->isEmpty() && $missing === []) {
            $missing[] = 'Source asset bundle (at least one link/file/photo/SOP)';
        }

        return $missing;
    }

    /**
     * Move a task through the locked status flow with rule checks.
     * $data may carry reason, proof_url, proof_note, proof_type, proof_path, progress.
     */
    public function transition(User $actor, Task $task, string $to, array $data = []): Task
    {
        if (! in_array($to, Task::STATUSES, true)) {
            throw new \DomainException('Unknown task status: '.$to);
        }

        // V111: stale tab diye approve/cancel race + submitted
        // -> submitted proof overwrite hoto. Lock + fresh row,
        // same-status move bondho. Baki kaj ei transaction ei.
        return DB::transaction(function () use ($actor, $task, $to, $data) {
            $task = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if ($to === $task->status) {
                // V116: My Tasks "Save progress" in_progress task ei
                // status=in_progress + progress pathay — same-status
                // guard e protibar fail hoto. Sudhu progress update
                // allow; onno same-status (submitted proof overwrite
                // shoho) ager motoi bondho.
                if ($to === 'in_progress' && isset($data['progress'])) {
                    if ($task->assigned_to !== $actor->id && ! $this->isManager($actor)) {
                        throw new \DomainException('You can only update your own tasks.');
                    }
                    $progress = max(0, min(100, (int) $data['progress']));
                    if ($progress !== (int) $task->progress_percent) {
                        $before = ['progress_percent' => (int) $task->progress_percent];
                        $task->update(['progress_percent' => $progress]);
                        Audit::log('task.progress', $task, before: $before,
                            after: ['progress_percent' => $progress], actor: $actor);
                    }

                    return $task->fresh();
                }
                throw new \DomainException('Task is already '.$to.'. Refresh the page.');
            }

            return $this->transitionLocked($actor, $task, $to, $data);
        });
    }

    private function transitionLocked(User $actor, Task $task, string $to, array $data = []): Task
    {

        $isAssignee = $task->assigned_to === $actor->id;
        $isManager = $this->isManager($actor);
        // V138: role sorano assignee direct POST e task write
        // korte parto (daily update V137 er motoi guard).
        if ($actor->role === null && ! $actor->is_admin) {
            throw new \DomainException('Your role was removed. Ask Operation Manager.');
        }

        if (! $isAssignee && ! $isManager) {
            throw new \DomainException('You can only update your own tasks.');
        }

        if (in_array($to, ['approved', 'rework', 'cancelled', 'qa_review'], true) && ! $isManager) {
            throw new \DomainException('Only the Operation Manager can move a task to '.$to.'.');
        }

        // V92: closed (approved/cancelled) task assignee nije abar
        // in_progress/submitted kore khulte parto — quality score,
        // completed date ar intake done sob ulta-palta hoto.
        // V131: legacy 'Accepted'/'Submitted' status exact match
        // e atke jeto — known status norm korei state machine.
        $from = strtolower(trim((string) $task->status));
        if (in_array($from, ['approved', 'cancelled'], true)) {
            throw new \DomainException('This task is closed.');
        }

        // V96: QA review cholakale assignee nije task in_progress /
        // submitted kore review bypass korte parto. Review sesh na
        // hole sudhu OM move korte parbe.
        if ($from === 'qa_review' && ! $isManager) {
            throw new \DomainException('This task is in QA review; wait for OM.');
        }

        // V99: submitted task assignee nije in_progress kore
        // review queue theke tule proof/checklist bodle abar
        // submit korte parto. Submitted mane OM er haate.
        if ($from === 'submitted' && ! $isManager) {
            throw new \DomainException('This task is submitted; wait for OM review.');
        }

        // V100: state machine. Before, OM could approve a new
        // task with no proof/QA and assignee could jump
        // new/blocked/rework straight to submitted, or reset
        // in_progress to new, by direct POST.
        $allowed = [
            'new' => ['accepted', 'cancelled'],
            'accepted' => ['in_progress', 'blocked', 'submitted', 'cancelled'],
            'in_progress' => ['blocked', 'submitted', 'cancelled'],
            'blocked' => ['accepted', 'in_progress', 'cancelled'],
            'submitted' => ['qa_review', 'approved', 'rework', 'cancelled'],
            'qa_review' => ['approved', 'rework', 'cancelled'],
            'rework' => ['accepted', 'in_progress', 'cancelled'],
        ];
        // V123: legacy (unknown) status home e open count
        // hoto, kintu map e key na thakay OM cancel o korte
        // parto na — chirodin atke thakto. Sudhu manager
        // legacy -> cancelled parbe, onno move na.
        $legacyStatus = ! in_array($from, Task::STATUSES, true);
        if ($to !== $from
            && ! in_array($to, $allowed[$from] ?? [], true)
            && ! ($legacyStatus && $isManager && $to === 'cancelled')) {
            throw new \DomainException(
                'Task cannot move from '.$task->status.' to '.$to.'.');
        }

        $before = ['status' => $task->status];
        $changes = ['status' => $to];
        // V136: purono proof photo path (legacy public URL
        // thekeo) — bodol/rework hole file muche jabe.
        $oldProofPath = $task->proof_path ?: self::legacyProofPath($task->proof_url);

        if ($to === 'blocked') {
            if (! filled($data['reason'] ?? null)) {
                throw new \DomainException('Blocked needs a reason.');
            }
            $changes['blocked_reason'] = $data['reason'];
        }

        if ($to === 'submitted') {
            $proofUrl = safe_web_url($data['proof_url'] ?? $task->proof_url);
            $proofNote = $data['proof_note'] ?? $task->proof_note;
            if (! filled($proofUrl) && ! filled($proofNote)) {
                throw new \DomainException('Submitted needs proof (link, note or attachment).');
            }
            $changes['proof_url'] = $proofUrl;
            $changes['proof_note'] = $proofNote;
            // V136: proof photo private path. Notun proof dile
            // purono photo file muche jabe (orphan public file
            // thakto); proof na bodlale path thakbe.
            $keptExisting = ! filled($data['proof_url'] ?? null)
                && ! filled($data['proof_note'] ?? null)
                && ! array_key_exists('proof_path', $data);
            $changes['proof_path'] = $keptExisting
                ? $task->proof_path
                : ($data['proof_path'] ?? null);
            // V120: proof_type sotyi kotha bolbe — caller
            // explicit photo/link/note dile tai, na hole link
            // thakle 'link', sudhu note hole 'note'. Purono
            // (rejected) type fire asbe na.
            $changes['proof_type'] = in_array($data['proof_type'] ?? null,
                ['photo', 'attachment', 'link', 'note'], true)
                ? $data['proof_type']
                : (filled($proofUrl) ? 'link' : 'note');
            $changes['submitted_at'] = now();
            $changes['progress_percent'] = 100;
        }

        if ($to === 'rework' && ! filled($data['reason'] ?? null)) {
            throw new \DomainException('Rework needs a reason.');
        }
        // V115: rework e rejected proof muche dao — na hole
        // blank proof e resubmit korle purono rejected proof-i
        // notun submitted_at niye fire asto.
        if ($to === 'rework') {
            // V117: submit e progress 100, rework eo 100
            // theke jeto — board e sesh kaj mone hoto.
            $changes['progress_percent'] = min(90, (int) $task->progress_percent);
            $changes['proof_url'] = null;
            $changes['proof_note'] = null;
            $changes['proof_type'] = null;
            $changes['proof_path'] = null;
            $changes['submitted_at'] = null;
        }
        // V115: blocked -> accepted e purono blocked reason
        // board e theke jeto ("Blocked: ..." dekhaito).
        if ($to === 'accepted') {
            $changes['blocked_reason'] = null;
        }

        if ($to === 'in_progress') {
            $changes['started_at'] = $task->started_at ?? now();
            $changes['blocked_reason'] = null;
        }

        if ($to === 'approved') {
            $changes['completed_at'] = now();
            $changes['progress_percent'] = 100;
        }

        // V99: submitted/approved e progress 100 lock; payload
        // er progress diye 0% dekhano jeto.
        if (isset($data['progress'])
            && ! in_array($to, ['submitted', 'approved'], true)) {
            $changes['progress_percent'] = max(0, min(100, (int) $data['progress']));
        }

        $task->update($changes);

        // V137: crafted proof_path/proof_url diye onno file
        // delete na — sudhu nijer task-proofs shape delete hobe.
        // V138: onno task er proof path bosale delete hoto —
        // path er task id ei task er-i hote hobe.
        if ($oldProofPath
            && preg_match('#^task-proofs/'.(int) $task->id.'/[^/]+$#', $oldProofPath)
            && array_key_exists('proof_path', $changes)
            && $changes['proof_path'] !== $oldProofPath) {
            foreach (['local', 'public'] as $disk) {
                try {
                    \Illuminate\Support\Facades\Storage::disk($disk)
                        ->delete($oldProofPath);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        if ($to === 'approved' && $task->intake_item_id) {
            WorkIntakeItem::whereKey($task->intake_item_id)->update(['status' => 'done']);
        }

        // V101: task cancel hole intake 'assigned' ei atke
        // thakto — list e nai, abar assign o hoto na, kaj hariye
        // jeto. Onno open task na thakle intake abar open.
        if ($to === 'cancelled' && $task->intake_item_id
            && ! Task::where('intake_item_id', $task->intake_item_id)
                ->where('id', '!=', $task->id)
                ->whereNotIn('status', ['approved', 'cancelled'])->exists()) {
            WorkIntakeItem::whereKey($task->intake_item_id)
                ->where('status', 'assigned')
                ->update(['status' => 'organised']);
        }

        // Step 6: status changes auto-post into the task thread.
        try {
            app(ConversationService::class)->systemMessage($task, $actor,
                $actor->name.' moved this task: '
                .ucwords(str_replace('_', ' ', $before['status'])).' -> '.$task->statusLabel().'.'
                .(filled($data['reason'] ?? null) ? ' Reason: '.$data['reason'] : ''));
        } catch (\Throwable $e) {
            report($e);
        }

        Audit::log('task.transition', $task, before: $before,
            after: ['status' => $to], reason: $data['reason'] ?? null, actor: $actor);

        return $task->fresh();
    }

    /** Tick / untick one checklist item. Assignee or OM only. */
    public function toggleChecklist(User $actor, TaskChecklist $item, ?bool $desired = null): TaskChecklist
    {
        // V112: stale tab er status diye review/closed lock
        // bypass hoto. Task lock kore fresh status ei check.
        return DB::transaction(function () use ($actor, $item, $desired) {
            $task = Task::whereKey($item->task_id)->lockForUpdate()->first();
            $item = TaskChecklist::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! $task || ($task->assigned_to !== $actor->id && ! $this->isManager($actor))) {
                throw new \DomainException('You can only update your own checklist.');
            }
            // V138: role sorano user checklist o tick korte parbe na.
            if ($actor->role === null && ! $actor->is_admin) {
                throw new \DomainException('Your role was removed. Ask Operation Manager.');
            }
            // V133: legacy 'Submitted'/'Approved' casing lock bypass korto.
            $status = strtolower(trim((string) $task->status));
            if (in_array($status, ['approved', 'cancelled'], true)) {
                throw new \DomainException('This task is closed.');
            }
            // V98: submitted/QA review cholakale assignee checklist
            // tick/untick kore reviewer er evidence bodle dite parto
            // (V96 sudhu status move atkato). Review e sudhu OM.
            if (in_array($status, ['submitted', 'qa_review'], true)
                && ! $this->isManager($actor)) {
                throw new \DomainException('Checklist is locked during review. Ask OM.');
            }
            // V110: desired state pathale double-click e tick
            // ulta hoye fire jeto na; same state e done_by thake.
            $done = $desired ?? ! $item->is_done;
            // V115: same state abar pathale false audit na.
            if ($desired !== null && (bool) $item->is_done === $done) {
                return $item->fresh();
            }
            if ((bool) $item->is_done !== $done) {
                $item->update([
                    'is_done' => $done,
                    'done_by' => $done ? $actor->id : null,
                    'done_at' => $done ? now() : null,
                ]);
            }
            $total = $task->checklist()->count();
            if ($total > 0 && ! in_array($status, ['submitted', 'qa_review'], true)) {
                $task->update(['progress_percent' => (int) round(
                    $task->checklist()->where('is_done', true)->count() * 100 / $total)]);
            }
            Audit::log('task.checklist', $task, after: ['item' => $item->label, 'done' => $done], actor: $actor);

            return $item->fresh();
        });
    }

    /**
     * V120: edit form kholar somoy er state hash. Blade due
     * Dhaka 'Y-m-d\\TH:i' pathay, service o ek-i format e milay.
     */
    public static function expectedStateHash(mixed $assignedTo, ?string $dueDhaka, ?string $priority): string
    {
        return hash('sha256', implode('|', [
            (string) ($assignedTo ?? ''), (string) ($dueDhaka ?? ''),
            (string) ($priority ?? ''),
        ]));
    }

    /** OM reassign / deadline / priority change, always audited. */
    public function reassign(User $actor, Task $task, array $data, ?string $reason = null, ?string $expectedState = null): Task
    {
        if (! $this->isManager($actor)) {
            throw new \DomainException('Only the Operation Manager can reassign tasks.');
        }

        // V112: stale tab er purono status diye closed/submitted
        // check bypass hoto. Lock kore fresh row tei sob check.
        return DB::transaction(function () use ($actor, $task, $data, $reason, $expectedState) {
            $task = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            // V120: stale tab er form assignee+due+priority
            // sob pathay — onno tab er bodol chupchap ulta
            // dito. Hash pathale milte hobe; na pathale ager moto.
            if (filled($expectedState)) {
                $current = self::expectedStateHash($task->assigned_to,
                    $task->due_at?->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d\\TH:i'),
                    $task->priority);
                if (! hash_equals($current, trim($expectedState))) {
                    throw new \DomainException(
                        'Task changed in another tab. Refresh the page, then save again.');
                }
            }

            // V96: closed task reassign kore assignee/due/priority bodlano
            // jeto — approved kaj onno jon er name e chole jeto, quality
            // history ulta-palta hoto.
            $status = strtolower(trim((string) $task->status)); // V133
            if (in_array($status, ['approved', 'cancelled'], true)) {
                throw new \DomainException('This task is closed.');
            }

            // V102: submitted/qa_review obosthay reassign hole quality
            // credit onno jon er name e chole jeto.
            if (in_array($status, ['submitted', 'qa_review'], true)) {
                throw new \DomainException('Finish quality review first, then reassign.');
            }

            // Same assignee rekhe due/priority edit hole inactive
            // current assignee teo save hobe; notun assignee holei
            // active-staff check.
            if (! empty($data['assigned_to'])
                && (int) $data['assigned_to'] !== (int) $task->assigned_to) {
                $this->assertAssignable((int) $data['assigned_to']);
                // V126: buyer contact thaka task Sales theke
                // non-Sales e reassign hole raw contact beroto.
                $newRole = User::query()->whereKey($data['assigned_to'])->first()?->role;
                // V127: sudhu title/brief na — asset, checklist,
                // blocked/proof note, thread message eo buyer
                // contact thakte pare, notun assignee sob dekhe.
                $hasContact = \App\Support\ContactGuard::contains($task->title)
                    || \App\Support\ContactGuard::contains($task->brief)
                    || \App\Support\ContactGuard::contains($task->blocked_reason)
                    || \App\Support\ContactGuard::contains($task->proof_note)
                    || $task->assets->contains(fn ($a) =>
                        \App\Support\ContactGuard::contains($a->title)
                        || \App\Support\ContactGuard::contains($a->note)
                        || \App\Support\ContactGuard::contains($a->url))
                    || $task->checklist->contains(fn ($c) =>
                        \App\Support\ContactGuard::contains($c->label))
                    // V131: attachment filename / proof_url eo
                    // buyer contact thakte pare, check e chilo na.
                    || \App\Support\ContactGuard::contains($task->proof_url)
                    || (\Illuminate\Support\Facades\Schema::hasTable('conversations')
                        && \App\Models\Conversation::query()
                            ->where('task_id', $task->id)->with('messages.attachments')
                            ->get()->flatMap->messages->contains(fn ($m) =>
                                \App\Support\ContactGuard::contains($m->body ?? null)
                                || $m->attachments->contains(fn ($a) =>
                                    \App\Support\ContactGuard::contains($a->original_name ?? null))));
                if (! in_array($newRole, [\App\Enums\StaffRole::OperationManager,
                    \App\Enums\StaffRole::SalesManager], true)
                    && $hasContact) {
                    throw new \DomainException(
                        'This task has buyer contact details. Keep it with Sales/OM, or create a clean task for this person.');
                }
            }

            $before = $task->only(['assigned_to', 'due_at', 'priority']);
            $changes = array_filter([
                'assigned_to' => $data['assigned_to'] ?? null,
                'due_at' => $data['due_at'] ?? null,
                'priority' => isset($data['priority']) && in_array($data['priority'], Task::PRIORITIES, true)
                    ? $data['priority'] : null,
            ], fn ($v) => $v !== null);
            if (! empty($data['clear_due_at'])) {
                $changes['due_at'] = null;
            }

            $oldAssignee = $before['assigned_to'];
            // V115: hubohu same reassign e false audit na.
            $isNoop = true;
            foreach ($changes as $field => $value) {
                $current = $field === 'due_at'
                    ? $task->due_at?->toDateTimeString() : $task->{$field};
                $next = $value instanceof \DateTimeInterface
                    ? $value->format('Y-m-d H:i:s') : $value;
                if ((string) ($current ?? '') !== (string) ($next ?? '')) {
                    $isNoop = false;
                    break;
                }
            }
            if ($isNoop) {
                return $task->fresh();
            }
            $task->update($changes);
            // V100: thread participants never synced on reassign —
            // old assignee kept reading/writing, new assignee had
            // no thread until a status change. Sync now; assigner
            // and managers keep access via ensureTaskThread rules.
            if (! empty($changes['assigned_to'])
                && (int) $changes['assigned_to'] !== (int) $oldAssignee) {
                try {
                    $thread = app(ConversationService::class)
                        ->ensureTaskThread($task->fresh());
                    if ($thread && $oldAssignee
                        && (int) $oldAssignee !== (int) $task->assigned_by
                        && ! $this->isManager(User::find($oldAssignee))) {
                        $thread->participantRows()
                            ->where('user_id', $oldAssignee)->delete();
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            Audit::log('task.reassigned', $task, before: $before,
                after: $task->only(['assigned_to', 'due_at', 'priority']),
                reason: $reason, actor: $actor);

            return $task->fresh();
        });
    }

    public function myTasks(User $user): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return Task::query()->where('assigned_to', $user->id)
                ->whereNotIn('status', ['approved', 'cancelled'])
                ->with(['assets', 'checklist'])
                ->orderByRaw('due_at IS NULL, due_at ASC')
                ->limit(100)->get();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /** V115: My Tasks cap er baire koyta, page e bolbe. */
    public function myTasksCount(User $user): int
    {
        if (! $this->available()) {
            return 0;
        }
        try {
            return Task::query()->where('assigned_to', $user->id)
                ->whereNotIn('status', ['approved', 'cancelled'])->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** Current task per person for the live team constellation. */
    public function currentTaskByUser(): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            // V113: sudhu card e lage emon column; unassigned bad.
            return Task::query()
                ->select(['id', 'assigned_to', 'title', 'status', 'progress_percent', 'due_at'])
                ->whereNotNull('assigned_to')
                ->whereIn('status', ['in_progress', 'accepted', 'blocked', 'rework', 'new'])
                ->orderByRaw("CASE status WHEN 'in_progress' THEN 0 WHEN 'blocked' THEN 1 WHEN 'accepted' THEN 2 WHEN 'rework' THEN 3 ELSE 4 END")
                ->orderByRaw('due_at IS NULL, due_at ASC')
                ->get()
                ->groupBy('assigned_to')
                ->map(fn (Collection $tasks) => $tasks->first());
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    public function openLoadByUser(): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            return Task::query()->whereIn('status', Task::OPEN_STATUSES)
                ->selectRaw('assigned_to, COUNT(*) as total')
                ->groupBy('assigned_to')->pluck('total', 'assigned_to');
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /**
     * Today monitor: overdue, blocked 4h+, due soon, not started.
     * V118: $viewer non-manager hole SQL ei nijer task scope —
     * age global 200 cap er pore filter hoto, nijer overdue
     * 201 number hole Action Centre/badge/mark-all e asto na.
     * Manager/Overview (viewer nai) global view ager motoi.
     */
    public function todayMonitor(?User $viewer = null): array
    {
        $empty = ['overdue' => collect(), 'blocked_long' => collect(),
            'due_soon' => collect(), 'not_started' => collect(), 'timeline' => collect()];

        if (! $this->available()) {
            return $empty;
        }

        try {
            // V114: age ek 200 cap (due order) — due-na-thaka
            // blocked task 201 number hole severity-1 item-i
            // lukiye jeto, staff er nijer overdue o onner
            // task er pichone hariye jeto. Proti type alada
            // query, nijer cap.
            $ownOnly = $viewer && ! $this->isManager($viewer);
            $base = fn () => Task::query()
                ->whereIn('status', Task::OPEN_STATUSES)->with('assignee')
                ->when($ownOnly, fn ($q) => $q->where('assigned_to', $viewer->id));
            $dhakaDay = now('Asia/Dhaka')->startOfDay();

            return [
                'overdue' => $base()->whereNotNull('due_at')
                    ->where('due_at', '<', now())
                    ->orderBy('due_at')->limit(200)->get(),
                'blocked_long' => $base()->where('status', 'blocked')
                    ->where('updated_at', '<', now()->subHours(4))
                    ->orderBy('updated_at')->limit(200)->get(),
                'due_soon' => $base()
                    ->whereBetween('due_at', [now(), now()->addHours(6)])
                    ->orderBy('due_at')->limit(200)->get(),
                'not_started' => $base()->where('status', 'new')
                    ->whereNotNull('planned_start_at')
                    ->where('planned_start_at', '<', now())
                    ->orderBy('planned_start_at')->limit(200)->get(),
                // V110: Dhaka diner due task-i timeline e.
                'timeline' => $base()->whereBetween('due_at', [
                        $dhakaDay->copy()->utc(),
                        $dhakaDay->copy()->addDay()->utc()->subSecond(),
                    ])->orderBy('due_at')->limit(200)->get(),
            ];
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }

    public function counts(): array
    {
        $zero = ['intake_open' => 0, 'overdue' => 0, 'blocked' => 0,
            'qa' => 0, 'submitted' => 0, 'moving' => 0];

        if (! $this->available()) {
            return $zero;
        }

        try {
            // V113: 6 count query -> 2 (30s poll, 100 user e lag kom).
            $open = "'".implode("','", Task::OPEN_STATUSES)."'";
            $row = Task::query()->selectRaw(
                "SUM(CASE WHEN status IN ($open) AND due_at IS NOT NULL AND due_at < ? THEN 1 ELSE 0 END) AS overdue, "
                ."SUM(CASE WHEN status = 'blocked' THEN 1 ELSE 0 END) AS blocked, "
                ."SUM(CASE WHEN status IN ('submitted','qa_review') THEN 1 ELSE 0 END) AS qa, "
                ."SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END) AS submitted, "
                ."SUM(CASE WHEN status IN ('accepted','in_progress') THEN 1 ELSE 0 END) AS moving",
                [now()]
            )->first();

            return [
                'intake_open' => WorkIntakeItem::whereIn('status', ['new', 'organised'])->count(),
                'overdue' => (int) ($row->overdue ?? 0),
                'blocked' => (int) ($row->blocked ?? 0),
                'qa' => (int) ($row->qa ?? 0),
                'submitted' => (int) ($row->submitted ?? 0),
                'moving' => (int) ($row->moving ?? 0),
            ];
        } catch (\Throwable $e) {
            report($e);

            return $zero;
        }
    }

    /** Intake river: open items grouped by source with oldest age. */
    public function intakeBySource(): Collection
    {
        if (! $this->available()) {
            return collect();
        }

        try {
            // V116: age limit(300) fetch er upor count hoto — boro
            // source count kom dekhaito, chhoto source hariye jeto.
            // Exact count groupBy query te; items proti source 50.
            $counts = WorkIntakeItem::query()
                ->whereIn('status', ['new', 'organised'])
                ->selectRaw('source, COUNT(*) AS total, MIN(created_at) AS oldest_at')
                ->groupBy('source')
                ->orderBy('oldest_at')
                ->get();

            return $counts->map(function ($row) {
                $items = WorkIntakeItem::query()
                    ->whereIn('status', ['new', 'organised'])
                    ->where('source', $row->source)
                    ->orderBy('created_at')->orderBy('id')
                    ->limit(50)->get();

                return [
                    'source' => $row->source,
                    'label' => ucwords(str_replace('_', ' ', $row->source)),
                    'count' => (int) $row->total,
                    'shown' => $items->count(),
                    'oldest' => $items->first()?->created_at,
                    'items' => $items,
                ];
            })->values();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }

    /**
     * Idempotently pull new website quote/contact submissions into
     * intake. Safe to call on every intake/overview load; guarded
     * pre-migration. Returns number created.
     */
    public function syncWebsiteIntake(): int
    {
        if (! $this->available()) {
            return 0;
        }

        $created = 0;

        try {
            // Batch the already-in-intake check: one query per source
            // instead of one exists() per submission on every load.
            // Already-linked gula SQL ei baad, na hole oldest 100
            // linked quote/contact limit kheye notun gula kokhono
            // intake e asto na.
            $quotes = QuoteRequest::where('status', QuoteRequest::STATUS_NEW)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                    ->from('work_intake_items')
                    ->whereColumn('work_intake_items.linked_id', 'quote_requests.id')
                    ->where('work_intake_items.linked_type', QuoteRequest::class))
                ->orderBy('created_at')->orderBy('id')->limit(100)
                ->get(['id', 'product_name', 'company', 'name', 'country', 'quantity', 'unit', 'message']);
            $knownQuotes = WorkIntakeItem::where('linked_type', QuoteRequest::class)
                ->whereIn('linked_id', $quotes->pluck('id'))->pluck('linked_id')->flip();
            foreach ($quotes as $quote) {
                if ($knownQuotes->has($quote->id)) {
                    continue;
                }
                $created += $this->intakeOnce('quote', QuoteRequest::class, $quote->id, [
                    'title' => 'Quote request: '.($quote->product_name ?: 'Product')
                        .' — '.($quote->company ?: $quote->name),
                    'description' => trim(($quote->country ? $quote->country.' · ' : '')
                        .($quote->quantity ? $quote->quantity.' '.($quote->unit ?? '') : '')
                        .($quote->message ? "\n".$quote->message : '')),
                    'priority' => 'high',
                ]);
            }

            $messages = ContactMessage::where('status', ContactMessage::STATUS_NEW)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                    ->from('work_intake_items')
                    ->whereColumn('work_intake_items.linked_id', 'contact_messages.id')
                    ->where('work_intake_items.linked_type', ContactMessage::class))
                ->orderBy('created_at')->orderBy('id')->limit(100)
                ->get(['id', 'subject', 'name', 'message']);
            $knownMessages = WorkIntakeItem::where('linked_type', ContactMessage::class)
                ->whereIn('linked_id', $messages->pluck('id'))->pluck('linked_id')->flip();
            foreach ($messages as $message) {
                if ($knownMessages->has($message->id)) {
                    continue;
                }
                $created += $this->intakeOnce('contact', ContactMessage::class, $message->id, [
                    'title' => 'Contact: '.($message->subject ?: $message->name),
                    'description' => $message->message,
                    'priority' => 'normal',
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $created;
    }

    protected function intakeOnce(string $source, string $type, int $id, array $data): int
    {
        $exists = WorkIntakeItem::where('linked_type', $type)
            ->where('linked_id', $id)->exists();

        if ($exists) {
            return 0;
        }

        // V106: lomba product+company title 255 char par hole
        // insert crash kore puro intake sync atke jeto (proti
        // load e ek-i quote age eshe baki sob block korto).
        if (isset($data['title'])) {
            $data['title'] = mb_substr((string) $data['title'], 0, 255);
        }

        try {
            WorkIntakeItem::create(array_merge($data, [
                'source' => $source, 'status' => 'new',
                'linked_type' => $type, 'linked_id' => $id,
            ]));
        } catch (\Illuminate\Database\QueryException $e) {
            // V119: concurrent sync (Overview + WorkIntake) duitai
            // exists-check pass kore duplicate intake banato.
            // Unique (linked_type, linked_id) ekhon badha dey;
            // onno DB error lukano na.
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($sqlState !== '23000'
                && ! in_array($driverCode, [1062, 19, 2067, 1555], true)) {
                throw $e;
            }

            return 0;
        }

        return 1;
    }
}
